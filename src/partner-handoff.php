<?php
declare(strict_types=1);
require_once __DIR__.'/alma-search-hint.php';
require_once __DIR__.'/case-search-timeline.php';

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
    foreach($timeline as $entry){$time=app_datetime($entry['time']);if(!$time)continue;if($entry['type']==='sent')$due=$time->modify('+7 days')->getTimestamp();elseif($entry['status']!=='complete'&&$due!==null)$due=(new DateTimeImmutable('@'.$due))->setTimezone(new DateTimeZone(date_default_timezone_get()))->modify('+7 days')->getTimestamp();}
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

function partner_handoff_staff(array $case,string $action,string $mailbox,?string $reviewedPlan=null,int $step=0,string $partnerNote=''): array {
    if(!partner_handoff_can_manage($case)||!partner_handoff_available())return [false,'Search handoff is not available for this case.'];
    $id=(int)$case['id'];$pdo=db();$issued=null;
    try{
        $pdo->beginTransaction();
        $fresh=partner_handoff_locked_case($pdo,$id);
        if(!$fresh||!partner_handoff_can_manage($fresh)){ $pdo->rollBack();return [false,'Search handoff is not available for this case.']; }
        if($step&&$step!==case_search_request_step($fresh)){ $pdo->rollBack();return [false,'The search step changed. Review the request again.']; }
        $step=$step?:case_search_request_step($fresh);
        if($action==='revoke'){
            partner_handoff_revoke($id);
            event($id,'partner_handoff_revoked','Partner response link revoked.',['search_step'=>$step]);
            $pdo->commit();return [true,'Partner response link revoked.'];
        }
        $mailbox=strtolower(trim($mailbox));
        if($fresh['stage']==='closed'||!in_array($mailbox,partner_handoff_mailboxes($fresh),true)){
            $pdo->rollBack();return [false,'Save a valid search team mailbox and enable search emails before sending the request.'];
        }
        if($reviewedPlan!==null){
            [$subject,$body]=partner_handoff_request_message($fresh,'[Secure response link added when you send]',$partnerNote);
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
    [$subject,$body]=partner_handoff_request_message($fresh,$url,$partnerNote);
    $reply=trim((string)($fresh['assignee_email']??''));
    $sent=app_mail($mailbox,$subject,$body,filter_var($reply,FILTER_VALIDATE_EMAIL)?['Reply-To: '.$reply]:[]);
    try{
        $pdo->beginTransaction();
        $current=partner_handoff_locked_case($pdo,$id);
        if(!$sent||!$current||$current['stage']==='closed'||($step&&$step!==case_search_request_step($current))||!in_array($mailbox,partner_handoff_mailboxes($current),true)){
            $disable=$pdo->prepare('UPDATE claim_partner_handoffs SET revoked_at=UTC_TIMESTAMP() WHERE id=? AND activated_at IS NULL');$disable->execute([$issued]);
            if($current)event($id,'partner_handoff_delivery',$sent?'Partner handoff was not activated because case details changed.':'The mail server did not accept the partner handoff email.',['search_step'=>$step]);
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
        event($id,'partner_handoff_sent','Search request sent to partner search team. Awaiting receipt confirmation.',['mailbox'=>$mailbox,'search_step'=>$step,'handoff_id'=>$issued]);
        $pdo->commit();
        return [true,'Search request sent to partner search team. Awaiting receipt confirmation.'];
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
            if((string)$case['partner_status']==='requested'){
                $q=$pdo->prepare("UPDATE claims_cases SET partner_status='under_review' WHERE id=? AND partner_status='requested'");
                $q->execute([$id]);
                if($q->rowCount()===1){
                    $q=$pdo->prepare('INSERT INTO case_events (case_id,actor_user_id,event_type,summary,detail_json) VALUES (?,NULL,?,?,?)');
                    $q->execute([$id,'partner_handoff_verified','Partner search mailbox verified.',json_encode(['mailbox'=>$fresh['mailbox'],'search_step'=>case_search_request_step($case),'handoff_id'=>$hid],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE)]);
                }
            }
        }elseif($action==='submit'){
            if((int)($_SESSION['partner_handoff_verified'][$hash]??0)<=time()){
                $pdo->rollBack();return [false,'Verify the partner mailbox before sending an update.'];
            }
            $choice=$post['status']??'';
            $note=$post['note']??'';
            if(!is_string($choice)||!isset(partner_handoff_choices()[$choice])||!is_string($note)||mb_strlen($note)>1000){
                $pdo->rollBack();return [false,'Choose a result and limit the optional note to 1,000 characters.'];
            }
            $step=0;
            foreach(case_search_events($pdo,$id) as $entry){
                if($entry['event_type']!=='partner_handoff_sent')continue;
                $detail=case_search_details($entry);
                if((int)($detail['handoff_id']??0)===(int)$fresh['id']){
                    $step=(int)($detail['search_step']??0);break;
                }
            }
            if($step&&$step!==case_search_request_step($case)){
                $pdo->rollBack();return [false,'This search step is no longer accepting responses. Contact the case owner.'];
            }
            $step=$step?:case_search_legacy_step($case);
            $q=$pdo->prepare("UPDATE claims_cases SET partner_status=?,partner_completed_at=IF(?='in_progress',NULL,UTC_TIMESTAMP()) WHERE id=?");
            $q->execute([$choice,$choice,$id]);
            // Visitors never inherit any simultaneously signed-in staff identity in the audit log.
            $q=$pdo->prepare('INSERT INTO case_events (case_id,actor_user_id,event_type,summary,detail_json) VALUES (?,NULL,?,?,?)');
            $q->execute([$id,'partner_handoff_result','Partner reported: '.partner_handoff_choices()[$choice],
                json_encode(['mailbox'=>$fresh['mailbox'],'status'=>$choice,'note'=>trim($note),'search_step'=>$step],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE)]);
            $case=partner_handoff_locked_case($pdo,$id);
        }else{$pdo->rollBack();return [false,'Unknown handoff action.'];}
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    if($mailJob!==null){
        [$recipient,$code]=$mailJob;
        $sent=app_mail($recipient,'WRLC partner search verification code',"Your code is {$code}. It expires in 10 minutes. Enter it only on the partner case page where you requested it. If you didn’t request it, ignore this email.");
        return $sent?[true,'Verification code has been sent via email.']: [false,'The mail server did not accept the verification email. Wait a minute and try again, or contact the case owner.'];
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
        $step=(int)($post['handoff_step']??0);
        if($step!==case_search_request_step($fresh)){
            $pdo->rollBack();return [false,'The search step changed. Reopen the current tracker before recording a result.'];
        }
        // Staff may correct a received result. The audit trail distinguishes this from mailbox verification.
        $q=$pdo->prepare("UPDATE claims_cases SET partner_status=?,partner_completed_at=IF(?='in_progress',NULL,UTC_TIMESTAMP()) WHERE id=?");
        $q->execute([$status,$status,$id]);
        event($id,'partner_handoff_result','Staff recorded partner result: '.partner_handoff_choices()[$status],[
            'status'=>$status,'note'=>trim($note),'source'=>'staff','search_step'=>$step
        ]);
        $pdo->commit();return [true,'Partner result recorded by staff. No patron notice was sent.'];
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function render_partner_handoff_staff(array $case,string $returnPath,string $settingsFields,int $step,array $state,array $active,bool $interactive): string {
    if(!partner_handoff_can_manage($case))return '';
    $ready=partner_handoff_available();
    $finalReport=$state['outcome_changed']??false;
    $title=$finalReport?'Partner Search Request - Final Report':($case['loan_type']==='local'?'Local search request':'Partner search request');
    $open=$interactive&&!$state['closed'];
    $opts=partner_handoff_mailboxes($case);
    $searchLibrary=trim((string)($case['partner_name']??''));
    if($searchLibrary==='')$searchLibrary=($case['loan_type']==='local'?trim((string)($case['institution_name']??'')):'Not specified');
    else $searchLibrary=institution_label($searchLibrary);
    $notSent=($state['label']??'')==='Request not yet sent';
    $form='<form class="partner-handoff-form" method="post" action="'.h(claims_case_path((int)$case['id'],$returnPath)).'"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'"><input type="hidden" name="handoff_step" value="'.$step.'">';
    $html='<div class="case-step-handoff" id="partner-handoff" aria-label="'.h($title).'">';
    $statusTone=case_search_status_tone((string)$state['key']);
    if($notSent)$statusTone='not-sent';
    $html.='<div class="case-step-status'.($statusTone!==''?' status-'.$statusTone:'').'"><div><p class="eyebrow">'.h($title).'</p><p class="case-step-partner-library"><strong>Search library:</strong> '.h($searchLibrary).'</p><h4'.($finalReport?' class="case-step-final-outcome"':'').'>'.h($state['label']).'</h4>';
    if(!$finalReport)$html.='<p>'.h($state['closed']&&!($state['withdrawn']??false)?'Case closed. Response links are no longer active.':$state['next']).'</p>';
    if($finalReport&&is_array($state['final_report']??null)){
        $report=$state['final_report'];
        $reportNote=trim((string)$report['note']);
        $reportNote=trim((string)preg_replace('/(?:^|\R)Request was sent as a test\.?\s*(?=$|\R)/i','',$reportNote));
        $html.='<div class="case-step-final-report"><div class="case-step-final-report-meta"><strong>Final report</strong><span>Recorded by '.h($report['name']).($report['created_at']!==''?' · '.h(case_date($report['created_at'])):'').'</span></div>';
        if($reportNote!=='')$html.='<p class="case-step-note">'.h($reportNote).'</p>';
        $partnerReply=$state['latest_result']??null;
        if(is_array($partnerReply)){
            $replyDetails=case_search_details($partnerReply);
            $replyText=trim((string)($replyDetails['note']??''));
            $replyEmail=trim((string)($replyDetails['mailbox']??''));
            if($replyText!==''&&($replyDetails['source']??'')!=='staff')$html.='<blockquote class="case-step-partner-quote"><p>“'.h($replyText).'”</p>'.($replyEmail!==''?'<cite>— '.h($replyEmail).'</cite>':'').'</blockquote>';
        }
        $html.='</div>';
    }
    if($finalReport)$html.='<p class="case-step-withdrawal-footnote">'.h($state['next']).'</p>';
    $html.='</div></div>';
    $latest=$finalReport?null:$state['latest_result'];
    if($latest){
        $detail=case_search_details($latest);
        $source=($detail['source']??'')==='staff'?'Staff: '.($latest['display_name']??'Unknown staff'):(($detail['mailbox']??'')?:'Verified search team mailbox');
        $latestTone=case_search_status_tone((string)($detail['status']??''));
        $latestFromPartner=($detail['source']??'')!=='staff';
        $latestAvatar=$latestFromPartner?'<path d="M3 21h18M5 21V6l7-4 7 4v15M9 10h.01M15 10h.01M9 14h.01M15 14h.01"/>':'<circle cx="12" cy="8" r="3.5"/><path d="M5 21v-1.5a7 7 0 0 1 14 0V21"/>';
        $latestSender=$latestFromPartner?'Partner search team':'Case team';
        $html.='<div class="case-step-latest'.($latestFromPartner?' is-partner':' is-case').($latestTone!==''?' status-'.$latestTone:'').'"><span class="case-step-avatar'.($latestFromPartner?' is-partner':' is-case').'" aria-hidden="true"><svg viewBox="0 0 24 24">'.$latestAvatar.'</svg></span><div class="case-step-latest-content"><p class="eyebrow">Latest response · '.h($latestSender).'</p><strong>'.h(partner_handoff_choices()[(string)($detail['status']??'')]??'Update').'</strong><p class="muted">'.h(case_date($latest['created_at']??null).' · '.$source).'</p>';
        if(!empty($detail['note']))$html.='<p class="case-step-note">'.h($detail['note']).'</p>';
        $html.='</div></div>';
    }
    if($state['latest_sent']){
        $html.='<p class="muted"><strong>Last request sent:</strong> '.h(case_date($state['latest_sent']['created_at']??null)).'</p>';
    }
    if($open||$active){
        $html.='<details class="case-step-disclosure"><summary>Request details</summary>';
        if(!$ready)$html.='<p>Verified response links are unavailable on this installation. Ask the site administrator to check the partner handoff migration and HTTPS configuration.</p>';
        foreach($active as $link)$html.='<p>Active response link for <strong>'.h($link['mailbox']).'</strong>. Expires '.h(case_date($link['expires_at'],'M j, Y')).' or when the case closes.</p>';
        if($open&&$active)$html.=$form.'<button class="secondary" name="action" value="partner_handoff_revoke" onclick="return confirm(&quot;Revoke active response links?&quot;)">Revoke response links</button></form>';
        if($open)$html.='<p>Recipients can report <strong>Searching</strong>, <strong>Found</strong> or <strong>Not found</strong> without an account after verifying their mailbox. Each saved address gets its own link.</p>';
        $html.='</details>';
    }
    if($open&&$ready&&!$notSent){
        $html.=$form.'<button name="action" value="partner_handoff_send">Review or resend request</button></form>';
    }
    if($open&&$ready){
        $html.='<details class="case-step-disclosure"><summary>Record a reply received by email or phone</summary>'.$form.'<label>Outcome<select required name="status"><option value="">Choose a result</option>';
        foreach(partner_handoff_choices() as $key=>$value)$html.='<option value="'.h($key).'">'.h($value).'</option>';
        $html.='</select></label><label>Optional note<textarea name="note" rows="3" maxlength="1000"></textarea></label><p class="muted">Records the response only. It does not close the case, notify the patron or change Alma.</p><button class="secondary" name="action" value="partner_handoff_staff_result">Record search team result</button></form></details>';
    }
    $history=array_filter($state['entries'],static fn(array $entry):bool=>$entry!==$latest);
    if($history){
        $html.='<details class="case-step-disclosure"><summary>Earlier correspondence ('.count($history).')</summary><ul class="case-step-correspondence">';
        foreach($history as $entry){
            $detail=case_search_details($entry);
            $isPartnerReply=($entry['event_type']??'')==='partner_handoff_result'&&($detail['source']??'')!=='staff';
            $sender=$isPartnerReply?'Partner search team':'Case team';
            $source=trim((string)($detail['mailbox']??''))?:trim((string)($entry['display_name']??''));
            $avatar=$isPartnerReply?'<path d="M3 21h18M5 21V6l7-4 7 4v15M9 10h.01M15 10h.01M9 14h.01M15 14h.01"/>':'<circle cx="12" cy="8" r="3.5"/><path d="M5 21v-1.5a7 7 0 0 1 14 0V21"/>';
            $tone=$isPartnerReply?case_search_status_tone((string)($detail['status']??'')):'';
            $html.='<li class="case-step-correspondence-message is-'.($isPartnerReply?'partner':'case').($tone!==''?' status-'.$tone:'').'"><span class="case-step-avatar'.($isPartnerReply?' is-partner':' is-case').'" aria-hidden="true"><svg viewBox="0 0 24 24">'.$avatar.'</svg></span><div class="case-step-message-bubble"><div class="case-step-message-meta"><strong>'.h($sender).'</strong><small>'.h(case_date($entry['created_at']??null)).($source!==''?' · '.h($source):'').'</small></div><p class="case-step-message-title">'.h($entry['summary']).'</p>';
            if(!empty($detail['note']))$html.='<p class="case-step-note">'.h($detail['note']).'</p>';
            $html.='</div></li>';
        }
        $html.='</ul></details>';
    }
    return $html.'</div>';
}

function partner_handoff_request_message(array $case,string $responseUrl='',string $partnerNote=''): array {
    $ref=(string)$case['public_id'];
    $partnerLibrary=trim(preg_replace('/[\r\n]+/',' ',(string)($case['partner_name']??'')));
    if($partnerLibrary==='')$partnerLibrary=trim(preg_replace('/[\r\n]+/',' ',institution_label((string)($case['institution_name']??''))));
    if($partnerLibrary==='')$partnerLibrary='partner';
    $caseType=case_type_label((string)($case['loan_type']??''));
    $title=trim(preg_replace('/[\r\n]+/',' ',(string)$case['item_title']));
    $barcode=trim((string)($case['item_barcode']??''));
    $callNumber=partner_handoff_item_call_number($case);
    $subject='Action requested: search for '.$title.' · '.$ref;
    $body="Hello {$partnerLibrary} {$caseType} search team,\n\n";
    $body.="You are receiving this request because this mailbox is listed as a partner search contact for the library handling this Claims Returned case. Please search your library for the exact item below, then let us know whether your team is searching, found it, or could not find it. If you find it, please add where it was located. If you cannot find it, a brief note about where you searched is helpful.\n\n";
    $body.="Item to search for:\n\nTitle: {$title}\nBarcode: ".($barcode!==''?$barcode:'Not provided')."\nCall number: ".($callNumber!==''?$callNumber:'Not available from Alma')."\nCase reference: {$ref}\n\n";
    if($partnerNote!=='')$body.="Note from the case owner\n{$partnerNote}\n\n";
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
