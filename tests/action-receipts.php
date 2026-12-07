<?php
declare(strict_types=1);

require __DIR__.'/../src/action-receipts.php';

final class TestReceiptDb {
    public array $rows=[];
    public function query(string $sql): TestReceiptStatement { return $this->prepare($sql); }
    public function prepare(string $sql): TestReceiptStatement { return new TestReceiptStatement($this,$sql); }
    public function lastInsertId(): string { return (string)count($this->rows); }
}
final class TestReceiptStatement {
    private mixed $value=false;
    public int $affected=0;
    public function __construct(private TestReceiptDb $db, private string $sql) {}
    public function fetchColumn(): mixed { return 1; }
    public function fetch(): mixed { return $this->value; }
    public function fetchAll(): array { return array_values($this->db->rows); }
    public function rowCount(): int { return $this->affected; }
    public function execute(array $p): void {
        if (str_starts_with($this->sql,'INSERT')) {
            [$caseId,$kind,$template,$recipient,$hash,$payload,$status,$count]=$p;
            $id=count($this->db->rows)+1;
            $this->db->rows[$id]=['id'=>$id,'case_id'=>$caseId,'kind'=>$kind,'template_key'=>$template,
                'recipient'=>$recipient,'context_hash'=>$hash,'payload'=>$payload,'status'=>$status,'attempt_count'=>$count];
        } elseif (str_starts_with($this->sql,'SELECT *')) {
            [$caseId,$id]=$p;
            $row=$this->db->rows[$id]??null;
            if ($row && $row['case_id']===$caseId && $row['status']==='failed') $this->value=$row;
        } elseif (str_contains($this->sql,'attempt_count=attempt_count+1')) {
            [$caseId,$id]=$p;
            $row=$this->db->rows[$id]??null;
            if ($row && $row['case_id']===$caseId && $row['status']==='failed') {
                $this->db->rows[$id]['status']='processing';
                $this->db->rows[$id]['attempt_count']++;
                $this->affected=1;
            }
        } elseif (str_contains($this->sql,'payload=IF')) {
            [$status,,$id]=$p;
            if (($this->db->rows[$id]['status']??null)==='processing') {
                $this->db->rows[$id]['status']=$status;
                if ($status!=='failed') $this->db->rows[$id]['payload']=null;
            }
        } elseif (!str_starts_with($this->sql,'SELECT id,kind')) {
            throw new LogicException('Unexpected SQL: '.$this->sql);
        }
    }
}
function db(): TestReceiptDb { static $db; return $db??=new TestReceiptDb; }
function can_edit(): bool { return true; }
function can_manage_all_submissions(): bool { return false; }
function tenant_id(): int { return $GLOBALS['tenant']; }
function case_by_id(int $id): ?array { return $id===17?$GLOBALS['case']:null; }
function email_only_preference(array $case): string { return $case['patron_notice_channel']; }
function email_addresses(string $list): array { return array_map('trim',explode(',',$list)); }
function app_mail(string $recipient,string $subject,string $body): bool {
    $GLOBALS['mail'][]=[$recipient,$subject,$body];
    if (($GLOBALS['mailOutcomes'][$recipient]??true)==='unknown') throw new RuntimeException('Connection lost');
    return $GLOBALS['mailOutcomes'][$recipient]??true;
}
function alma_append_claim_note_untracked(array $case,string $note): array {
    $GLOBALS['almaCalls'][]=$note;
    return ['ok'=>$GLOBALS['almaAccepted']];
}
function partner_share_url(int $id): string { return "https://example.test/case.php?share=$id.generated"; }
function save_notification(int $cid,string $channel,string $recipient,string $template,bool $ok,string $error): array { return ['ok'=>$ok,'error'=>$error]; }
function event(int $cid,string $type,string $summary,array $details): void {}
function h(mixed $s): string { return htmlspecialchars((string)$s, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function csrf_token(): string { return 'fixture-csrf'; }
function check(bool $condition,string $message): void { if (!$condition) throw new RuntimeException($message); }

$tenant=5;
$case=['id'=>17,'institution_id'=>5,'institution_slug'=>'test','patron_primary_id'=>'test-patron',
    'patron_email'=>'patron@example.test','patron_notice_channel'=>'email',
    'stage'=>'search_1','resolution'=>'','closed_at'=>null,'updated_at'=>'2026-12-07 15:00:00',
    'partner_notify_email'=>1,'partner_email'=>'lender@example.test, backup@example.test','partner_name'=>'Test partner'];
$mail=[];
$mailOutcomes=['backup@example.test'=>false,'patron@example.test'=>'unknown'];
case_receipt_email($case,'partner_update','lender@example.test','Partner subject','Exact partner message');
case_receipt_email($case,'partner_update','backup@example.test','Partner subject','Exact partner message');
case_receipt_email($case,'milestone','patron@example.test','Patron subject','Patron message');
check(db()->rows[1]['status']==='succeeded' && db()->rows[1]['payload']===null,'Succeeded mail leaves a receipt but no replay payload.');
check(db()->rows[2]['status']==='failed' && !str_contains(db()->rows[2]['payload'],'?share='),'Known failure retains its body without a bearer token.');
check(db()->rows[3]['status']==='unknown' && db()->rows[3]['payload']===null,'Uncertain mail result is never replayable.');
check(!case_receipt_retry($case,1)[0] && !case_receipt_retry($case,3)[0] && count($mail)===3, 'Success and unknown do not trigger a second send.');
$tenant=6;
check(!case_receipt_retry($case,2)[0] && render_case_receipts($case)==='', 'A different institution cannot retry or view the receipt.');
$tenant=5;
$original=$case;
$case['partner_email']='different@example.test';
check(!case_receipt_retry($case,2)[0] && count($mail)===3,'Recipient change prevents replay.');
$case=$original;
$case['stage']='search_2';
check(!case_receipt_retry($case,2)[0] && count($mail)===3,'A later milestone prevents stale mail replay.');
$case=$original;
check(str_contains(render_case_receipts($case),'Retry partner email') && str_contains(render_case_receipts($case),'Handed to the mail server'),'Staff can see the actionable failure and handoff wording.');
$mailOutcomes['backup@example.test']=true;
check(case_receipt_retry($case,2)[0] && count($mail)===4 && $mail[3][0]==='backup@example.test', 'Retry sends only to the originally failed recipient.');
check($mail[3][2]===$mail[1][2], 'Retry reconstructs the exact authorized message.');
check(!case_receipt_retry($case,2)[0] && count($mail)===4,'Repeated retry cannot send a second successful mail.');
$almaAccepted=false;
$almaCalls=[];
case_receipt_alma_note($case,'Original note from Search 1');
$almaAccepted=true;
check(case_receipt_retry($case,4)[0] && $almaCalls===['Original note from Search 1','Original note from Search 1'] && count($mail)===4,
    'Alma retry uses only the original note and sends no email.');
check(db()->rows[4]['attempt_count']===2 && db()->rows[4]['payload']===null,'Retry claims are counted and payload is cleared on success.');

echo "Case receipt tests passed.\n";
