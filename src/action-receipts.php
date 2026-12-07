<?php
declare(strict_types=1);

/** Receipt data is staff-only. A lending-side CLS view is not authorization to resend notices. */
function case_receipt_can_manage(array $case): bool {
    return can_edit() && (can_manage_all_submissions() || (int)$case['institution_id'] === tenant_id());
}

function case_receipts_available(): bool {
    static $available;
    if ($available !== null) return $available;
    $q = db()->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'case_action_receipts'");
    return $available = (bool)$q->fetchColumn();
}

function case_receipt_kind_label(string $kind): string {
    return match ($kind) {
        'alma' => 'Alma note',
        'partner' => 'Partner email',
        'assignee' => 'Case owner email',
        'patron' => 'Patron email',
        default => 'Email',
    };
}

/** Refuse to replay stale mail after a new milestone, contact edit, reassignment, or a case reopen. */
function case_receipt_context(array $case, string $kind, string $template = ''): string {
    $keys = match ($kind) {
        'alma' => ['institution_id','institution_slug','patron_primary_id'],
        'partner' => in_array($template,['partner_case_closed','partner_request_withdrawn'],true)
            ? ['institution_id','stage','resolution','closed_at','loan_type','partner_name','partner_email','assigned_to','next_action_at','updated_at']
            : ['institution_id','stage','resolution','closed_at','loan_type','partner_name','partner_email','partner_notify_email','assigned_to','next_action_at','updated_at'],
        'assignee' => ['institution_id','assigned_to','stage','resolution','updated_at'],
        default => ['institution_id','patron_primary_id','patron_email','patron_notice_channel','stage','resolution','closed_at','updated_at'],
    };
    $parts = array_map(static fn(string $key): string => (string)($case[$key] ?? ''), $keys);
    return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE));
}

function case_receipt_insert(array $case, string $kind, string $template, string $recipient, array $payload): int {
    $status = $kind !== 'alma' && !filter_var($recipient, FILTER_VALIDATE_EMAIL) ? 'skipped' : 'processing';
    $q = db()->prepare('INSERT INTO case_action_receipts (case_id,kind,template_key,recipient,context_hash,payload,status,attempt_count) VALUES (?,?,?,?,?,?,?,?)');
    $q->execute([(int)$case['id'], $kind, $template, $recipient ?: null, case_receipt_context($case,$kind,$template),
        $status === 'processing' ? json_encode($payload, JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE) : null,
        $status, $status === 'processing' ? 1 : 0]);
    return (int)db()->lastInsertId();
}

function case_receipt_finish(int $receiptId, string $status): void {
    $q = db()->prepare("UPDATE case_action_receipts SET status=?,payload=IF(?='failed',payload,NULL),updated_at=UTC_TIMESTAMP() WHERE id=? AND status='processing'");
    $q->execute([$status, $status, $receiptId]);
}

/** After an unexpected error the external outcome is unknown. Do not automatically resend. */
function case_receipt_attempt(int $receiptId, callable $operation): array {
    try {
        $result = $operation();
    } catch (Throwable $e) {
        case_receipt_finish($receiptId,'unknown');
        return ['ok'=>false,'unknown'=>true,'error'=>'External outcome could not be confirmed. Check before sending again.'];
    }
    $status = !empty($result['ok']) ? 'succeeded' : (!empty($result['skipped']) ? 'skipped' : 'failed');
    case_receipt_finish($receiptId,$status);
    return $result;
}

function case_receipt_alma_note(array $case, string $note): array {
    if (!case_receipts_available()) return alma_append_claim_note_untracked($case,$note);
    $note = mb_substr($note, 0, 2000);
    $id = case_receipt_insert($case,'alma','alma_note','',['note'=>$note]);
    return case_receipt_attempt($id, static fn(): array => alma_append_claim_note_untracked($case,$note));
}

function case_receipt_send_mail(string $recipient, string $subject, string $body): array {
    if (!filter_var($recipient,FILTER_VALIDATE_EMAIL)) return ['ok'=>false,'skipped'=>true,'error'=>'No valid email address.'];
    $ok = app_mail($recipient, $subject, $body);
    return ['ok'=>$ok,'error'=>$ok?'':'The mail server did not accept this email.'];
}

function case_receipt_missing_recipient(array $case,string $template): void {
    if (!case_receipts_available()) return;
    $kind = str_starts_with($template,'partner_') ? 'partner' : (str_starts_with($template,'assignee_') || $template === 'staff_assignment' ? 'assignee' : 'patron');
    case_receipt_insert($case,$kind,$template,'',[]);
}

function case_receipt_email(array $case, string $template, string $recipient, string $subject, string $body, bool $addLink = true): array {
    $kind = str_starts_with($template,'partner_') ? 'partner' : (str_starts_with($template,'assignee_') || $template === 'staff_assignment' ? 'assignee' : 'patron');
    $dispatch = static function() use ($case,$recipient,$subject,$body,$addLink): array {
        return case_receipt_send_mail($recipient,$subject,case_receipt_email_body($case,$body,$addLink));
    };
    if (!case_receipts_available()) {
        $result = $dispatch();
    } else {
        // Keep the exact original subject/body on a failed attempt; do not store a bearer case URL.
        $id = case_receipt_insert($case,$kind,$template,$recipient,['subject'=>$subject,'body'=>$body,'addLink'=>$addLink]);
        $result = filter_var($recipient,FILTER_VALIDATE_EMAIL) ? case_receipt_attempt($id,$dispatch) : $dispatch();
    }
    return case_receipt_log_mail($case,$recipient,$template,$result);
}

function case_receipt_log_mail(array $case,string $recipient,string $template,array $result): array {
    if (!empty($result['unknown'])) {
        event((int)$case['id'],'notification_email','Email handoff could not be confirmed',['template'=>$template,'recipient'=>$recipient]);
        return ['channel'=>'email','ok'=>false,'error'=>$result['error']];
    }
    return save_notification((int)$case['id'],'email',$recipient?:'(missing email)',$template,(bool)$result['ok'],(string)($result['error']??''));
}

function case_receipt_email_body(array $case, string $body, bool $addLink): string {
    $link = $addLink ? partner_share_url((int)$case['id']) : '';
    return $body.($link!=='' ? "\n\nThis permalink is for tracking purposes. No account is needed to view the case:\n".$link : '');
}

function case_receipt_recipient_is_current(array $case, string $kind, string $recipient, string $template = ''): bool {
    if ($kind === 'alma') return true;
    if (!filter_var($recipient,FILTER_VALIDATE_EMAIL)) return false;
    if ($kind === 'partner') return (in_array($template,['partner_case_closed','partner_request_withdrawn'],true) || (int)($case['partner_notify_email']??0)===1)
        && in_array($recipient,email_addresses((string)($case['partner_email']??'')),true);
    if ($kind === 'assignee') {
        if (empty($case['assigned_to'])) return false;
        $q = db()->prepare('SELECT u.email FROM users u JOIN institutions i ON u.institution_id=i.id WHERE u.id=? AND u.active=1 AND i.active=1');
        $q->execute([(int)$case['assigned_to']]);
        return (string)$q->fetchColumn() === $recipient;
    }
    return $kind === 'patron' && email_only_preference($case)==='email' && (string)($case['patron_email']??'')===$recipient;
}

function case_receipt_retry_is_current(array $case, array $receipt): bool {
    $template=(string)$receipt['template_key'];
    return hash_equals((string)$receipt['context_hash'],case_receipt_context($case,(string)$receipt['kind'],$template))
        && case_receipt_recipient_is_current($case,(string)$receipt['kind'],(string)($receipt['recipient']??''),$template);
}

function case_receipt_retry(array $case, int $id): array {
    if ($id < 1 || !case_receipt_can_manage($case) || !case_receipts_available())
        return [false,'That receipt is not available for retry.'];
    $q = db()->prepare("SELECT * FROM case_action_receipts WHERE case_id=? AND id=? AND status='failed'");
    $q->execute([(int)$case['id'],$id]);
    $receipt = $q->fetch();
    if (!$receipt) return [false,'That step no longer needs a retry.'];
    if (!case_receipt_retry_is_current($case,$receipt))
        return [false,'The case or recipient changed. Review current details before sending a new message.'];
    $payload = json_decode((string)$receipt['payload'],true);
    $kind = (string)$receipt['kind'];
    if (!is_array($payload) || ($kind === 'alma' ? !is_string($payload['note']??null) :
        !is_string($payload['subject']??null) || !is_string($payload['body']??null)))
        return [false,'The original request is no longer available for retry.'];
    // Claim before network I/O, outside a transaction: a second click cannot resend an in-flight or successful operation.
    $claim = db()->prepare("UPDATE case_action_receipts SET status='processing',attempt_count=attempt_count+1,updated_at=UTC_TIMESTAMP() WHERE case_id=? AND id=? AND status='failed'");
    $claim->execute([(int)$case['id'],$id]);
    if ($claim->rowCount() !== 1) return [false,'That step is already being handled.'];
    $freshCase = case_by_id((int)$case['id']);
    if (!$freshCase || !case_receipt_can_manage($freshCase) || !case_receipt_retry_is_current($freshCase,$receipt)) {
        case_receipt_finish($id,'skipped');
        return [false,'The case or recipient changed. No message was sent.'];
    }
    if ($kind === 'alma') {
        $result = case_receipt_attempt($id,static fn(): array => alma_append_claim_note_untracked($freshCase,$payload['note']));
        event((int)$freshCase['id'],'alma_note',$result['ok']?'Retry verified the Alma note':'Alma note was not verified on retry',['receipt_id'=>$id]);
    } else {
        $recipient = (string)$receipt['recipient'];
        $result = case_receipt_attempt($id,static fn(): array => case_receipt_send_mail($recipient,$payload['subject'],
            case_receipt_email_body($freshCase,$payload['body'],!empty($payload['addLink']))));
        case_receipt_log_mail($freshCase,$recipient,(string)$receipt['template_key'],$result);
    }
    if (!empty($result['ok'])) return [true,$kind==='alma'?'Alma note verified.':'Email handed to the mail server.'];
    if (!empty($result['unknown'])) return [false,'Outcome could not be confirmed. Check before trying another send.'];
    return [false,$kind==='alma'?'Alma note was not verified. Check Alma before retrying.':'Email was not accepted. Check the recipient before retrying.'];
}

function render_case_receipts(array $case): string {
    if (!case_receipt_can_manage($case) || !case_receipts_available()) return '';
    $q=db()->prepare("SELECT id,kind,recipient,status,context_hash,updated_at FROM case_action_receipts WHERE case_id=? ORDER BY FIELD(status,'failed','unknown','processing','succeeded','skipped'), id DESC LIMIT 12");
    $q->execute([(int)$case['id']]); $rows=$q->fetchAll();
    $html='<section class="card case-receipts" id="case-receipts"><h2>Save and delivery</h2><p><strong>Case saved</strong> · Alma and email are tracked separately.</p>';
    if (!$rows) return $html.'<p class="muted">No new integration attempts recorded for this case.</p></section>';
    $html.='<ul class="receipt-list">';
    foreach ($rows as $row) {
        $kind=(string)$row['kind'];
        $status=(string)$row['status'];
        $label=match ($status) {
            'succeeded'=>$kind==='alma'?'Note verified in Alma':'Handed to the mail server',
            'failed'=>$kind==='alma'?'Note not verified':'Not accepted by the mail server',
            'processing'=>'In progress or interrupted. Check the destination before trying another send.',
            'unknown'=>'Outcome not confirmed. Check the destination before trying another send.',
            default=>$kind==='alma'?'Not attempted (Alma notes may be disabled)':'Not sent (no valid recipient or case details changed)',
        };
        $html.='<li class="receipt-'.h($status).'"><strong>'.h(case_receipt_kind_label($kind)).'</strong> · '.h($label);
        if (($row['recipient']??'')!=='') $html.='<br><small>'.h($row['recipient']).'</small>';
        if ($status === 'failed') {
            if (case_receipt_retry_is_current($case,$row)) {
                $html.='<form method="post"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="retry_case_receipt"><input type="hidden" name="receipt_id" value="'.(int)$row['id'].'"><button type="submit" class="button secondary">Retry '.h(strtolower(case_receipt_kind_label($kind))).'</button></form>';
            } else $html.='<br><small>Case details changed. Review the current case before sending a new update.</small>';
        }
        $html.='</li>';
    }
    return $html.'</ul></section>';
}
