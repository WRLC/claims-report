<?php
declare(strict_types=1);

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

function partner_handoff_locked_case(PDO $pdo,int $id): ?array {
    $q=$pdo->prepare('SELECT c.*,i.name AS institution_name,COALESCE(u.display_name,creator.display_name) AS assignee_name,COALESCE(u.email,creator.email) AS assignee_email FROM claims_cases c JOIN institutions i ON i.id=c.institution_id LEFT JOIN users u ON u.id=c.assigned_to AND u.active=1 LEFT JOIN users creator ON creator.id=c.created_by AND creator.active=1 WHERE c.id=? FOR UPDATE');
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
            if(in_array($case['partner_status'],['complete','not_found'],true)||($choice==='in_progress'&&$case['partner_status']==='in_progress')){
                $pdo->rollBack();return [false,'An update was already recorded. Contact the case owner to correct a final result.'];
            }
            $q=$pdo->prepare("UPDATE claims_cases SET partner_status=?,partner_completed_at=IF(?='in_progress',NULL,UTC_TIMESTAMP()) WHERE id=?");
            $q->execute([$choice,$choice,$id]);
            // Visitors never inherit any simultaneously signed-in staff identity in the audit log.
            $q=$pdo->prepare('INSERT INTO case_events (case_id,actor_user_id,event_type,summary,detail_json) VALUES (?,NULL,?,?,?)');
            $q->execute([$id,'partner_handoff_result','Partner reported: '.partner_handoff_choices()[$choice],
                json_encode(['mailbox'=>$fresh['mailbox'],'status'=>$choice,'note'=>trim($note)],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE)]);
        }else{$pdo->rollBack();return [false,'Unknown handoff action.'];}
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    if($mailJob!==null){
        [$recipient,$code]=$mailJob;
        $sent=app_mail($recipient,'WRLC partner search verification code',"Your code is {$code}. It expires in 10 minutes. Enter it only on the partner case page where you requested it. If you didn’t request it, ignore this email.");
        return $sent?[true,'Verification code handed to the mail server.']: [false,'The mail server did not accept the verification email. Wait a minute and try again, or contact the case owner.'];
    }
    return [true,$action==='verify'?'Mailbox verified. You can send an update.':'Update recorded. The owning library can see it in the tracker.'];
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

function render_partner_handoff_staff(array $case,string $returnPath): string {
    if(!partner_handoff_can_manage($case))return '';
    if(!partner_handoff_available())return '<section class="card" id="partner-handoff" aria-labelledby="partner-handoff-heading"><h2 id="partner-handoff-heading">Search handoff</h2><p>Verified response links are unavailable on this installation. Ask the site administrator to check the partner handoff migration and HTTPS configuration.</p></section>';
    $id=(int)$case['id'];
    $q=db()->prepare('SELECT mailbox, expires_at FROM claim_partner_handoffs WHERE case_id=? AND activated_at IS NOT NULL AND revoked_at IS NULL AND expires_at>UTC_TIMESTAMP() ORDER BY id DESC');
    $q->execute([$id]);$active=$q->fetchAll();
    $q=db()->prepare("SELECT detail_json,created_at FROM case_events WHERE case_id=? AND event_type='partner_handoff_result' ORDER BY id DESC LIMIT 1");
    $q->execute([$id]);$result=$q->fetch();
    $details=$result?json_decode((string)$result['detail_json'],true):[];
    $opts=partner_handoff_mailboxes($case);
    $form='<form method="post" action="'.h(claims_case_path($id,$returnPath)).'"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'">';
    $html='<section class="card" id="partner-handoff" aria-labelledby="partner-handoff-heading"><h2 id="partner-handoff-heading">'.($case['loan_type']==='local'?'Local search request':'Partner search request').'</h2>';
    $html.='<p>Email a request to search for this exact item. Recipients can respond without an account after verifying their work mailbox. Their result appears here and in <a href="index.php?view=partner-results">Search team results</a>.</p>';
    if($case['stage']==='closed')$html.='<p><strong>Request status: Closed.</strong> Response links are no longer active.</p>';
    elseif($case['partner_status']==='complete')$html.='<p><strong>Request status: Found · Ready to verify.</strong> Verify the item and its Alma status. Then record the outcome in the case; it is still open.</p>';
    elseif($case['partner_status']==='not_found')$html.='<p><strong>Request status: Not found.</strong> Review where the team looked, then continue the case’s remaining search steps.</p>';
    elseif($case['partner_status']==='in_progress')$html.='<p><strong>Request status: Searching.</strong> The team acknowledged the request. Check back for their final result.</p>';
    elseif($active)$html.='<p><strong>Request status: Awaiting response.</strong> The request was handed to the mail server. A result has not been recorded.</p>';
    else $html.='<p><strong>Request status: No active link.</strong> Review and send a request below when you want the team to search.</p>';
    if($case['stage']!=='closed')$html.='<details><summary>What responses to expect</summary><ul><li><strong>Searching:</strong> The team is checking their locations.</li><li><strong>Found:</strong> Verify the item and check-in in Alma before closing.</li><li><strong>Not found:</strong> Review their note, then decide the next search step.</li></ul></details>';
    if(is_array($details)&&$details&&isset(partner_handoff_choices()[$details['status']??''])){
        $html.='<p><strong>Latest search handoff result:</strong> '.h(partner_handoff_choices()[$details['status']]).' · '.h($details['mailbox']??'Recorded by staff').'</p>';
        if(trim((string)($details['note']??''))!=='')$html.='<p class="partner-handoff-note">'.nl2br(h($details['note'])).'</p>';
    }
    if($case['stage']==='closed')return $html.'</section>';
    $visibleLinks=0;
    foreach($active as $activeLink){
        if(!in_array($activeLink['mailbox'],$opts,true))continue;
        $visibleLinks++;
        $html.='<p>Active response link for <strong>'.h($activeLink['mailbox']).'</strong>. Expires '.h(gmdate('M j, Y',strtotime($activeLink['expires_at'].' UTC'))).' or when the case closes.</p>';
    }
    if($visibleLinks)$html.=$form.'<button class="secondary" name="action" value="partner_handoff_revoke">Revoke response links</button></form>';
    if($opts){
        $html.=$form.'<label>Search team mailbox<select name="handoff_mailbox" required>';
        foreach($opts as $addr)$html.='<option value="'.h($addr).'">'.h($addr).'</option>';
        $html.='</select></label><p class="muted">The email asks the team to search for this item. They don’t need an account, but must verify this mailbox to report a result. Resending replaces that mailbox’s previous link.</p><button name="action" value="partner_handoff_send">Review search request</button></form>';
    }else $html.='<p>To send a request, save a search team mailbox and enable search emails under <a href="#case-search-settings">Assigned staff and search settings</a>. For a Local case, use your library’s circulation or search team mailbox.</p>';
    $html.='<details><summary>Record a result received by email or phone</summary>'.$form.'<label>Outcome<select required name="status"><option value="">Choose a result</option>';
    foreach(partner_handoff_choices() as $key=>$value)$html.='<option value="'.h($key).'">'.h($value).'</option>';
    $html.='</select></label><label>Optional note<textarea name="note" rows="3" maxlength="1000"></textarea></label><p class="muted">This records the partner result only. It does not close the case, contact the patron, or update Alma.</p><button class="secondary" name="action" value="partner_handoff_staff_result">Record search team result</button></form></details>';
    return $html.'</section>';
}

function partner_handoff_request_message(array $case,string $responseUrl=''): array {
    $ref=(string)$case['public_id'];
    $title=trim(preg_replace('/[\r\n]+/',' ',(string)$case['item_title']));
    $barcode=trim((string)($case['item_barcode']??''));
    $subject='Action requested: search for '.$title.' · '.$ref;
    $body="Please search your library for this item and report whether you are searching, found it, or did not find it.\n\n";
    $body.="Title: {$title}\nBarcode: ".($barcode!==''?$barcode:'Not provided')."\nCase reference: {$ref}\n\n";
    if($responseUrl!==''){
        $body.="Report search progress or result (no account needed):\n{$responseUrl}\n\n";
        $body.="Open the link and request a verification code sent to this mailbox. The link is for this case only and expires in 30 days or when the case closes.\n\n";
    }else{
        $body.="The online response form is unavailable for this request. Please reply to this email with your result and the case reference.\n\n";
    }
    $body.="If you need help, reply to this email. Please do not include any patron information.";
    return [$subject,$body];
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
