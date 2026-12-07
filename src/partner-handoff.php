<?php
declare(strict_types=1);
require_once __DIR__.'/alma-search-hint.php';

function partner_handoff_storage_ready(): bool {
    static $ready;
    return $ready??=(bool)db()->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='claim_partner_handoffs'")->fetchColumn();
}

function partner_handoff_available(): bool {
    return strlen(envv('APP_KEY'))>=32&&preg_match('~^https://~i',app_url())&&partner_handoff_storage_ready();
}

function partner_handoff_can_manage(array $case): bool {
    return can_edit()&&(can_manage_all_submissions()||(int)$case['institution_id']===tenant_id());
}

function partner_handoff_mailboxes(array $case): array {
    if(!in_array($case['loan_type']??'',['local','CLS','P2P','ILL'],true)||(int)($case['partner_notify_email']??0)!==1)return [];
    $addresses=[];
    foreach(email_addresses((string)($case['partner_email']??'')) as $mail)if(filter_var($mail,FILTER_VALIDATE_EMAIL))$addresses[strtolower($mail)]=strtolower($mail);
    return array_values($addresses);
}

function partner_handoff_hash_code(int $id,string $binding,string $code,string $key): string {
    return hash_hmac('sha256','partner-handoff-code:'.$id.':'.$binding.':'.$code,$key);
}

function partner_handoff_mailbox_label(string $address): string {
    [$name,$domain]=array_pad(explode('@',$address,2),2,'');
    return $name!==''&&$domain!==''?mb_substr($name,0,1).'•••@'.$domain:'the partner mailbox';
}

function partner_handoff_choices(): array {
    return ['in_progress'=>'Searching','complete'=>'Found','not_found'=>'Not found'];
}

/** Reply is due one week after a request; non-found partner updates add another week. */
function partner_handoff_reply_due_at(int $caseId,string $currentStatus): ?int {
    if($currentStatus==='complete')return null;
    $timeline=[];
    $q=db()->prepare("SELECT event_type,detail_json,created_at FROM case_events WHERE case_id=? AND event_type IN ('partner_handoff_sent','partner_handoff_result') ORDER BY id ASC");
    $q->execute([$caseId]);
    foreach($q->fetchAll() as $entry){$details=json_decode((string)($entry['detail_json']??''),true);$timeline[]=['type'=>$entry['event_type']==='partner_handoff_sent'?'sent':'result','status'=>(string)(is_array($details)?($details['status']??''):''),'time'=>(string)$entry['created_at']];}
    $q=db()->prepare("SELECT created_at FROM notification_log WHERE case_id=? AND channel='email' AND template_key='partner_search_by_reply' AND status='sent' ORDER BY id ASC");
    $q->execute([$caseId]);
    foreach($q->fetchAll() as $entry)$timeline[]=['type'=>'sent','status'=>'','time'=>(string)$entry['created_at']];
    usort($timeline,static function(array $a,array $b):int{$time=strcmp($a['time'],$b['time']);if($time!==0)return $time;return ($a['type']==='sent'?0:1)<=>($b['type']==='sent'?0:1);});
    $due=null;
    foreach($timeline as $entry){$time=strtotime($entry['time']);if(!$time)continue;if($entry['type']==='sent')$due=$time+7*86400;elseif($entry['status']!=='complete'&&$due!==null)$due+=7*86400;}
    return $due;
}

function partner_handoff_locked_case(PDO $pdo,int $id): ?array {
    $q=$pdo->prepare('SELECT c.*,i.name AS institution_name,COALESCE(u.display_name,creator.display_name) AS assignee_name,COALESCE(u.email,creator.email) AS assignee_email,u.email AS assigned_owner_email FROM claims_cases c JOIN institutions i ON i.id=c.institution_id LEFT JOIN users u ON u.id=c.assigned_to AND u.active=1 LEFT JOIN users creator ON creator.id=c.created_by AND creator.active=1 WHERE c.id=? FOR UPDATE');
    $q->execute([$id]);return $q->fetch()?:null;
}

function partner_handoff_revoke(int $caseId): void {
    if(!partner_handoff_storage_ready())return;
    $q=db()->prepare('UPDATE claim_partner_handoffs SET revoked_at=UTC_TIMESTAMP(),code_hash=NULL,code_binding=NULL,code_expires_at=NULL WHERE case_id=? AND revoked_at IS NULL');
    $q->execute([$caseId]);
}

function partner_handoff_staff(array $case,string $action,string $mailbox,?string $reviewedPlan=null): array {
    if(!partner_handoff_can_manage($case)||!partner_handoff_available())return [false,'Search handoff is not available for this case.'];
    $id=(int)$case['id'];$pdo=db();$issued=null;
    try{
        $pdo->beginTransaction();
        $fresh=partner_handoff_locked_case($pdo,$id);
        if(!$fresh||!partner_handoff_can_manage($fresh)){ $pdo->rollBack();return [false,'Search handoff is not available for this case.']; }
        if($action==='revoke'){
            partner_handoff_revoke($id);
            event($id,'partner_handoff_revoked','Partner response link revoked.');
            $pdo->commit();return [true,'Partner response link revoked.'];
        }
        $mailbox=strtolower(trim($mailbox));
        if($fresh['stage']==='closed'||!in_array($mailbox,partner_handoff_mailboxes($fresh),true)){
            $pdo->rollBack();return [false,'Save a valid search team mailbox and enable search emails before sending the request.'];
        }
        if($reviewedPlan!==null){
            [$subject,$body]=partner_handoff_request_message($fresh,'[Secure response link added when you send]');
            if(!hash_equals($reviewedPlan,claim_preview_fingerprint(['mailbox'=>$mailbox,'subject'=>$subject,'body'=>$body]))){
                $pdo->rollBack();return [false,'The item information changed. Review the search request again before sending.'];
            }
        }
        $q=$pdo->prepare('SELECT COUNT(*) FROM claim_partner_handoffs WHERE case_id=? AND mailbox=? AND revoked_at IS NULL AND created_at>DATE_SUB(UTC_TIMESTAMP(),INTERVAL 2 MINUTE)');
        $q->execute([$id,$mailbox]);
        if((int)$q->fetchColumn()>0){$pdo->rollBack();return [false,'A link was just created. Wait two minutes before sending another.'];}
        $token=bin2hex(random_bytes(32));
        $q=$pdo->prepare('INSERT INTO claim_partner_handoffs (case_id,token_hash,mailbox,expires_at) VALUES (?,?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 DAY))');
        $q->execute([$id,hash('sha256',$token),$mailbox]);
        $issued=(int)$pdo->lastInsertId();
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    $url=app_url().'/partner-handoff.php?t='.$token;
    [$subject,$body]=partner_handoff_request_message($fresh,$url);
    $reply=trim((string)($fresh['assignee_email']??''));
    $sent=app_mail($mailbox,$subject,$body,filter_var($reply,FILTER_VALIDATE_EMAIL)?['Reply-To: '.$reply]:[]);
    try{
        $pdo->beginTransaction();
        $current=partner_handoff_locked_case($pdo,$id);
        if(!$sent||!$current||$current['stage']==='closed'||!in_array($mailbox,partner_handoff_mailboxes($current),true)){
            $disable=$pdo->prepare('UPDATE claim_partner_handoffs SET revoked_at=UTC_TIMESTAMP() WHERE id=? AND activated_at IS NULL');$disable->execute([$issued]);
            if($current)event($id,'partner_handoff_delivery',$sent?'Partner handoff was not activated because case details changed.':'The mail server did not accept the partner handoff email.');
            $pdo->commit();
            return [false,$sent?'The case changed while sending. The new link is not active.':'The mail server did not accept the new link. Any previous link is unchanged.'];
        }
        $q=$pdo->prepare('UPDATE claim_partner_handoffs SET activated_at=UTC_TIMESTAMP() WHERE id=? AND revoked_at IS NULL AND activated_at IS NULL');
        $q->execute([$issued]);
        if($q->rowCount()!==1){$pdo->rollBack();return [false,'The handoff was revoked before the new link could become active.'];}
        $q=$pdo->prepare('UPDATE claim_partner_handoffs SET revoked_at=UTC_TIMESTAMP(),code_hash=NULL,code_binding=NULL,code_expires_at=NULL WHERE case_id=? AND mailbox=? AND id<>? AND revoked_at IS NULL');
        $q->execute([$id,$mailbox,$issued]);
        $q=$pdo->prepare("UPDATE claims_cases SET partner_status='requested',partner_requested_at=UTC_TIMESTAMP(),partner_completed_at=NULL WHERE id=?");
        $q->execute([$id]);
        event($id,'partner_handoff_sent','Search request handed to the mail server.',['mailbox'=>$mailbox]);
        $pdo->commit();
        return [true,'Search request handed to the mail server.'];
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function partner_handoff_find(string $rawToken,bool $lock=false): ?array {
    if(!preg_match('/^[a-f0-9]{64}$/D',$rawToken)||!partner_handoff_available())return null;
    $q=db()->prepare('SELECT h.*, (h.code_expires_at>UTC_TIMESTAMP()) AS code_valid FROM claim_partner_handoffs h WHERE token_hash=? AND activated_at IS NOT NULL AND revoked_at IS NULL AND expires_at>UTC_TIMESTAMP()'.($lock?' FOR UPDATE':''));
    $q->execute([hash('sha256',$rawToken)]);return $q->fetch()?:null;
}

function partner_handoff_binding(string $tokenHash): string {
    $all=$_SESSION['partner_handoff_bindings']??[];
    if(!isset($all[$tokenHash])){
        $all=array_slice($all,-7,null,true);
        $all[$tokenHash]=bin2hex(random_bytes(24));
        $_SESSION['partner_handoff_bindings']=$all;
    }
    return $all[$tokenHash];
}

/** Public pages can read only the narrow handoff output; all writes recheck case and link under locks. */
function partner_handoff_public_action(string $token,array $link,string $action,array $post): array {
    $id=(int)$link['case_id'];$pdo=db();$mailJob=null;
    try{
        $pdo->beginTransaction();
        $case=partner_handoff_locked_case($pdo,$id);
        $fresh=partner_handoff_find($token,true);
        if(!$case||!$fresh||$case['stage']==='closed'||!in_array($fresh['mailbox'],partner_handoff_mailboxes($case),true)){
            $pdo->rollBack();return [false,'This handoff is no longer available. Contact the library that sent it.'];
        }
        $hid=(int)$fresh['id'];$hash=(string)$fresh['token_hash'];
        $binding=partner_handoff_binding($hash);
        if($action==='code'){
            $code=sprintf('%06d',random_int(0,999999));
            // Enforce limits across sessions: 1 per minute, 5 per hour for this link.
            $q=$pdo->prepare("UPDATE claim_partner_handoffs SET code_hash=?,code_binding=?,code_expires_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 10 MINUTE),code_attempts=0,
              code_sends=IF(code_window_at IS NULL OR code_window_at<=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR),1,code_sends+1),
              code_window_at=IF(code_window_at IS NULL OR code_window_at<=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR),UTC_TIMESTAMP(),code_window_at),last_code_at=UTC_TIMESTAMP()
              WHERE id=? AND (last_code_at IS NULL OR last_code_at<=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 MINUTE))
                AND (code_window_at IS NULL OR code_window_at<=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR) OR code_sends<5)");
            $q->execute([partner_handoff_hash_code($hid,$binding,$code,envv('APP_KEY')),$binding,$hid]);
            if($q->rowCount()!==1){$pdo->rollBack();return [false,'Please wait before requesting another verification code.'];}
            $mailJob=[$fresh['mailbox'],$code];
        }elseif($action==='verify'){
            $input=$post['code']??'';
            if(!(int)$fresh['code_valid']||!is_string($fresh['code_binding'])||!hash_equals($fresh['code_binding'],$binding)||empty($fresh['code_hash'])||(int)$fresh['code_attempts']>=5){
                $pdo->rollBack();return [false,'This code can’t be verified. Request another code in this browser.'];
            }
            $valid=is_string($input)&&preg_match('/^[0-9]{6}$/D',trim($input))
                &&hash_equals($fresh['code_hash'],partner_handoff_hash_code($hid,$binding,trim($input),envv('APP_KEY')));
            $q=$pdo->prepare($valid?'UPDATE claim_partner_handoffs SET code_hash=NULL,code_binding=NULL,code_expires_at=NULL WHERE id=?'
                :'UPDATE claim_partner_handoffs SET code_attempts=code_attempts+1 WHERE id=?');
            $q->execute([$hid]);
            if(!$valid){$pdo->commit();return [false,'That code did not match. Check the email or request a new code.'];}
            session_regenerate_id(true);
            $verified=array_slice($_SESSION['partner_handoff_verified']??[],-7,null,true);
            $verified[$hash]=time()+1800;
            $_SESSION['partner_handoff_verified']=$verified;
        }elseif($action==='submit'){
            if((int)($_SESSION['partner_handoff_verified'][$hash]??0)<=time()){
                $pdo->rollBack();return [false,'Verify the partner mailbox before sending an update.'];
            }
            $choice=$post['status']??'';
            $note=$post['note']??'';
            if(!is_string($choice)||!isset(partner_handoff_choices()[$choice])||!is_string($note)||mb_strlen($note)>1000){
                $pdo->rollBack();return [false,'Choose a result and limit the optional note to 1,000 characters.'];
            }
            $q=$pdo->prepare("UPDATE claims_cases SET partner_status=?,partner_completed_at=IF(?='in_progress',NULL,UTC_TIMESTAMP()) WHERE id=?");
            $q->execute([$choice,$choice,$id]);
            // Visitors never inherit any simultaneously signed-in staff identity in the audit log.
            $q=$pdo->prepare('INSERT INTO case_events (case_id,actor_user_id,event_type,summary,detail_json) VALUES (?,NULL,?,?,?)');
            $q->execute([$id,'partner_handoff_result','Partner reported: '.partner_handoff_choices()[$choice],
                json_encode(['mailbox'=>$fresh['mailbox'],'status'=>$choice,'note'=>trim($note)],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE)]);
            $case=partner_handoff_locked_case($pdo,$id);
        }else{$pdo->rollBack();return [false,'Unknown handoff action.'];}
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    if($mailJob!==null){
        [$recipient,$code]=$mailJob;
        $sent=app_mail($recipient,'WRLC partner search verification code',"Your code is {$code}. It expires in 10 minutes. Enter it only on the partner case page where you requested it. If you didn’t request it, ignore this email.");
        return $sent?[true,'Verification code handed to the mail server.']: [false,'The mail server did not accept the verification email. Wait a minute and try again, or contact the case owner.'];
    }
    if($action==='submit'){
        $ownerEmail=trim((string)($case['assigned_owner_email']??''));
        if(filter_var($ownerEmail,FILTER_VALIDATE_EMAIL)){
            $ownerName=trim((string)($case['assignee_name']??''))?:'Case owner';
            $note=trim((string)($post['note']??''));
            $body="Hello {$ownerName},\n\nThe partner search team sent an update for a case you own.\n\n";
            $body.="Case: {$case['public_id']}\nItem: {$case['item_title']}\nBarcode: ".($case['item_barcode']?:'Not provided')."\n";
            $body.="Partner mailbox: {$link['mailbox']}\nLatest result: ".partner_handoff_choices()[(string)$post['status']]."\n";
            $body.="Partner note: ".($note!==''?$note:'No note provided.')."\n\nView the case: ".app_url().'/case.php?id='.$id;
            $mail=case_receipt_email($case,'assignee_partner_handoff_update',$ownerEmail,
                'Partner search update: '.$case['item_title'].' · '.$case['public_id'],$body,false);
            if(empty($mail['ok']))return [true,'Update recorded, but the case owner email could not be sent. Please contact the case owner directly.'];
            return [true,'Update recorded and the case owner was notified by email. You can send another update with a new note.'];
        }
        case_receipt_missing_recipient($case,'assignee_partner_handoff_update');
        return [true,'Update recorded. No active case owner email is available, so no notification was sent.'];
    }
    return [true,$action==='verify'?'Mailbox verified. You can send updates from this page.':'Update recorded. You can send another update with a new note; the owning library can see each update in the tracker.'];
}

function partner_handoff_staff_result(array $case,array $post): array {
    if(!partner_handoff_can_manage($case)||!partner_handoff_available())return [false,'Partner handoff is unavailable for this case.'];
    $status=$post['status']??null;$note=$post['note']??'';
    if(!is_string($status)||!isset(partner_handoff_choices()[$status])||!is_string($note)||mb_strlen($note)>1000)return [false,'Choose a result and limit the note to 1,000 characters.'];
    $id=(int)$case['id'];$pdo=db();
    try{
        $pdo->beginTransaction();
        $fresh=partner_handoff_locked_case($pdo,$id);
        if(!$fresh||!partner_handoff_can_manage($fresh)||$fresh['stage']==='closed'){
            $pdo->rollBack();return [false,'That case can’t accept a partner result.'];
        }
        // Staff may correct a received result. The audit trail distinguishes this from mailbox verification.
        $q=$pdo->prepare("UPDATE claims_cases SET partner_status=?,partner_completed_at=IF(?='in_progress',NULL,UTC_TIMESTAMP()) WHERE id=?");
        $q->execute([$status,$status,$id]);
        event($id,'partner_handoff_result','Staff recorded partner result: '.partner_handoff_choices()[$status],[
            'status'=>$status,'note'=>trim($note),'source'=>'staff'
        ]);
        $pdo->commit();return [true,'Partner result recorded by staff. No patron notice was sent.'];
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function render_partner_handoff_staff(array $case,string $returnPath,string $settingsFields=''): string {
    if(!partner_handoff_can_manage($case))return '';
    $title=$case['loan_type']==='local'?'Local search request':'Partner search request';
    $collapsed=trim((string)($case['partner_name']??''))===''&&trim((string)($case['partner_email']??''))==='';
    $heading=$collapsed?'<details class="partner-handoff-collapsed"><summary><span id="partner-handoff-heading">'.h($title).'</span></summary><div class="partner-handoff-collapsed-content">':'<h2 id="partner-handoff-heading">'.h($title).'</h2>';
    $closeCollapsed=$collapsed?'</div></details>':'';
    if(!partner_handoff_available())return '<section class="card" id="partner-handoff" aria-labelledby="partner-handoff-heading">'.$heading.($settingsFields!==''?'<div class="partner-settings">'.$settingsFields.'<div class="partner-settings-actions"><button class="secondary" type="submit" form="partner-settings-form">Update Contact information</button></div><p class="muted partner-settings-help">Updating contact information saves these settings only. It does not send a search request.</p></div>':'').'<p>Verified response links are unavailable on this installation. Ask the site administrator to check the partner handoff migration and HTTPS configuration.</p>'.$closeCollapsed.'</section>';
    $id=(int)$case['id'];
    $q=db()->prepare('SELECT mailbox, expires_at FROM claim_partner_handoffs WHERE case_id=? AND activated_at IS NOT NULL AND revoked_at IS NULL AND expires_at>UTC_TIMESTAMP() ORDER BY id DESC');
    $q->execute([$id]);$active=$q->fetchAll();
    $q=db()->prepare("SELECT e.event_type,e.summary,e.detail_json,e.created_at,u.display_name FROM case_events e LEFT JOIN users u ON u.id=e.actor_user_id WHERE e.case_id=? AND e.event_type IN ('partner_handoff_sent','partner_handoff_result','partner_handoff_delivery') ORDER BY e.id DESC");
    $q->execute([$id]);$correspondence=$q->fetchAll();
    $opts=partner_handoff_mailboxes($case);
    $form='<form class="partner-handoff-form" method="post" action="'.h(claims_case_path($id,$returnPath)).'"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'">';
    $html='<section class="card" id="partner-handoff" aria-labelledby="partner-handoff-heading">'.$heading;
    $html.='<p>Email a request to search for this exact item. Recipients can respond without an account after verifying their work mailbox. Their result appears here and in <a href="index.php?view=partner-results">Search team results</a>.</p>';
    if($settingsFields!==''){
        $html.='<div class="partner-settings">'.$settingsFields.'<div class="partner-settings-actions"><button class="secondary" type="submit" form="partner-settings-form">Update Contact information</button>';
        if($opts&&$case['stage']!=='closed')$html.=$form.'<input type="hidden" name="action" value="partner_handoff_send"><button>Send Search Request</button></form>';
        $html.='</div><p class="muted partner-settings-help">Updating contact information saves these settings only. It does not send a search request.</p></div>';
    }
    if($case['stage']==='closed'){$requestState='closed';$requestLabel='Closed';$requestMessage='Response links are no longer active.';}
    elseif($case['partner_status']==='complete'){$requestState='found';$requestLabel='Found · Ready to verify';$requestMessage='Verify the item and its Alma status, then record the outcome in the case. The case is still open.';}
    elseif($case['partner_status']==='not_found'){$requestState='not-found';$requestLabel='Not found';$requestMessage='Review where the team looked, then continue the case’s remaining search steps.';}
    elseif($case['partner_status']==='in_progress'){$requestState='searching';$requestLabel='Searching';$requestMessage='The team acknowledged the request. Check back for its final result.';}
    elseif($active){$requestState='waiting';$requestLabel='Awaiting response';$requestMessage='The request was handed to the mail server; a result has not been recorded.';}
    else{$requestState='none';$requestLabel='No active link';$requestMessage='Review and send a request below when you want the team to search.';}
    if($case['stage']!=='closed')$html.='<details><summary>What responses to expect</summary><ul><li><strong>Searching:</strong> The team is checking their locations.</li><li><strong>Found:</strong> Verify the item and check-in in Alma before closing.</li><li><strong>Not found:</strong> Review their note, then decide the next search step.</li></ul></details>';
    $latest=$correspondence[0]??null;$details=$latest?json_decode((string)($latest['detail_json']??''),true):[];$details=is_array($details)?$details:[];
    $latestStatus=(string)($details['status']??'');$hasResult=$latest&&$latest['event_type']==='partner_handoff_result'&&isset(partner_handoff_choices()[$latestStatus]);
    $latestTime=$latest?trim((string)$latest['created_at']):'';$latestTime=$latestTime!==''?date('M j, Y g:i a',strtotime($latestTime)):'';
    $latestSource=trim((string)($details['mailbox']??''));if($latestSource==='')$latestSource=trim((string)($latest['display_name']??''))?:'Recorded by staff';
    if($latest){
        $prefix=match($latest['event_type']){'partner_handoff_result'=>($details['source']??'')==='staff'?'Result recorded':'Response received','partner_handoff_sent'=>'Request sent',default=>'Delivery update'};
        $latestMeta=$prefix.' '.($latestTime!==''?'· '.$latestTime.' · ':'').$latestSource;
    }else $latestMeta='No correspondence has been recorded yet.';
    $latestNote=trim((string)($details['note']??''));
    $resultTone=match($requestState){'found'=>'complete','not-found'=>'not-found','searching'=>'in-progress','waiting'=>'waiting','closed'=>'closed','none'=>'none',default=>'update'};
    $html.='<section class="handoff-latest-result handoff-result-'.h($resultTone).'" aria-label="Request status and latest correspondence"><p class="eyebrow">Request status · Latest handoff update</p><h3>'.h($requestLabel).'</h3><p class="handoff-result-meta">'.h($latestMeta).'</p><p class="handoff-status-message">'.h($requestMessage).'</p>';
    if($latestNote!=='')$html.='<p class="partner-handoff-note">'.nl2br(h($latestNote)).'</p>';
    $html.='</section>';
    if($correspondence){
        if(count($correspondence)>1){
            $html.='<details class="handoff-history"><summary>Earlier correspondence ('.(count($correspondence)-1).')</summary><div class="table-wrap handoff-history-table-wrap"><table class="handoff-correspondence-table"><thead><tr><th scope="col">Date and time</th><th scope="col">Update</th><th scope="col">From</th><th scope="col">Note</th></tr></thead><tbody>';
            foreach(array_slice($correspondence,1) as $entry){
                $entryDetails=json_decode((string)($entry['detail_json']??''),true);$entryDetails=is_array($entryDetails)?$entryDetails:[];$entryStatus=(string)($entryDetails['status']??'');
                $entryHasResult=$entry['event_type']==='partner_handoff_result'&&isset(partner_handoff_choices()[$entryStatus]);$entryTitle=$entryHasResult?partner_handoff_choices()[$entryStatus]:(string)$entry['summary'];
                $entryTime=trim((string)$entry['created_at']);$entryTime=$entryTime!==''?date('M j, Y g:i a',strtotime($entryTime)):'Time unavailable';$entrySource=trim((string)($entryDetails['mailbox']??''));if($entrySource==='')$entrySource=trim((string)($entry['display_name']??''))?:'Recorded by staff';
                $entryNote=trim((string)($entryDetails['note']??''));
                $html.='<tr><td><time>'.h($entryTime).'</time></td><td><strong>'.h($entryTitle).'</strong></td><td>'.h($entrySource).'</td><td>'.($entryNote!==''?nl2br(h($entryNote)):'<span class="muted">No note</span>').'</td></tr>';
            }
            $html.='</tbody></table></div></details>';
        }
    }
    if($case['stage']==='closed')return $html.$closeCollapsed.'</section>';
    $visibleLinks=0;
    foreach($active as $activeLink){
        if(!in_array($activeLink['mailbox'],$opts,true))continue;
        $visibleLinks++;
        $html.='<p class="handoff-active-link">Active response link for <strong>'.h($activeLink['mailbox']).'</strong>. Expires '.h(gmdate('M j, Y',strtotime($activeLink['expires_at'].' UTC'))).' or when the case closes.</p>';
    }
    if($visibleLinks)$html.=$form.'<button class="secondary" name="action" value="partner_handoff_revoke" onclick="return confirm(\'Revoke all active response links? Recipients will lose access to the response form. You will need to send a new request to restore access.\')">Revoke response links</button></form>';
    if($opts)$html.='<p class="muted">Reviewing the request sends it to every address in Search team email. Each mailbox gets its own response link.</p>';
    else $html.='<p>To send a request, add one or more valid addresses under Search team email and enable search emails above. For a Local case, use your library’s circulation or search team mailbox.</p>';
    $html.='<details class="handoff-record-result"><summary>Record a result received by email or phone</summary>'.$form.'<label>Outcome<select required name="status"><option value="">Choose a result</option>';
    foreach(partner_handoff_choices() as $key=>$value)$html.='<option value="'.h($key).'">'.h($value).'</option>';
    $html.='</select></label><label>Optional note<textarea name="note" rows="3" maxlength="1000"></textarea></label><p class="muted">This records the partner result only. It does not close the case, contact the patron, or update Alma.</p><button class="secondary" name="action" value="partner_handoff_staff_result">Record search team result</button></form></details>';
    return $html.$closeCollapsed.'</section>';
}

function partner_handoff_request_message(array $case,string $responseUrl=''): array {
    $ref=(string)$case['public_id'];
    $title=trim(preg_replace('/[\r\n]+/',' ',(string)$case['item_title']));
    $barcode=trim((string)($case['item_barcode']??''));
    $callNumber=partner_handoff_item_call_number($case);
    $subject='Action requested: search for '.$title.' · '.$ref;
    $body="Hello partner search team,\n\n";
    $body.="You are receiving this request because this mailbox is listed as a partner search contact for the library handling this Claims Returned case. Please search your library for the exact item below, then let us know whether your team is searching, found it, or could not find it. If you find it, please add where it was located. If you cannot find it, a brief note about where you searched is helpful.\n\n";
    $body.="Item to search for\nTitle: {$title}\nBarcode: ".($barcode!==''?$barcode:'Not provided')."\nCall number: ".($callNumber!==''?$callNumber:'Not available from Alma')."\nCase reference: {$ref}\n\n";
    if($responseUrl!==''){
        $body.="How to send an update (no account needed)\n";
        $body.="1. Save this email. Use its link whenever you need to return to this case record:\n{$responseUrl}\n";
        $body.="2. Open the link and select ‘Email a verification code.’ We will send a six-digit code to this mailbox.\n";
        $body.="3. Enter the code on the page in the same browser and select ‘Verify code’ to confirm access to this work email. The code expires after 10 minutes; request another if needed.\n";
        $body.="4. Choose Searching, Found, or Not found, add an optional note, and submit. You can return later using this saved email to send another update.\n\n";
        $body.="The response link expires in 30 days or when the case closes, whichever happens first. Please do not include patron information in your note.\n\n";
    }else{
        $body.="The online response form is unavailable for this request. Please reply to this email with Searching, Found, or Not found, the case reference, and any helpful search note. Please do not include patron information.\n\n";
    }
    $body.="If you need help, reply to this email.";
    return [$subject,$body];
}

/** Read the current call number from Alma for partner-facing case details. */
function partner_handoff_item_call_number(array $case): string {
    static $cache=[];
    $barcode=trim((string)($case['item_barcode']??''));
    if($barcode==='')return '';
    $key=strtolower(trim((string)($case['institution_slug']??'')).'|'.$barcode);
    if(array_key_exists($key,$cache))return $cache[$key];
    $lookup=alma_lookup_item((string)($case['institution_slug']??''),$barcode);
    if(empty($lookup['ok']))return $cache[$key]='';
    $hint=alma_search_hint($lookup,(string)($case['institution_name']??''),'',$barcode);
    return $cache[$key]=trim((string)($hint['call_number']??''));
}

/** Side effect only of explicitly enabled search requests; one actionable message per saved mailbox. */
function partner_handoff_notify_request(array $case): string {
    $mailboxes=partner_handoff_mailboxes($case);
    if(!$mailboxes||!partner_handoff_can_manage($case))return '';
    $failed=0;$fallback=!partner_handoff_available();
    foreach($mailboxes as $mailbox){
        if($fallback){
            [$subject,$body]=partner_handoff_request_message($case);
            $ok=case_receipt_email($case,'partner_search_by_reply',$mailbox,$subject,$body,false)['ok']??false;
        }else{
            [$ok]=partner_handoff_staff($case,'send',$mailbox);
        }
        if(!$ok)$failed++;
    }
    if($failed)return ' One or more search requests were not sent. Check Search handoff.';
    return $fallback?' Search requests ask recipients to reply by email because verified links are unavailable.':' Search requests were handed to the mail server.';
}
