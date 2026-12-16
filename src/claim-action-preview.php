<?php
declare(strict_types=1);

function claim_preview_targets(array $case, ?array $assignee=null): array {
    $patronAddress=trim((string)($case['patron_email']??''));
    $patronEnabled=email_only_preference($case)==='email';
    $partnerEnabled=(int)($case['partner_notify_email']??0)===1;
    $partners=[];
    if($partnerEnabled)foreach(email_addresses((string)($case['partner_email']??'')) as $address){
        if(!isset($partners[strtolower($address)]))$partners[strtolower($address)]=$address;
    }
    $display=static fn(string $addr):string=>$addr===''?'No email address on file':(filter_var($addr,FILTER_VALIDATE_EMAIL)?$addr:$addr.' (invalid; no email will be sent)');
    $staffAddress=trim((string)($assignee['email']??''));
    return [
        'Patron'=>$patronEnabled?$display($patronAddress):'Email turned off',
        'Search team'=>$partnerEnabled?($partners?implode(', ',array_map($display,$partners)):'No email address on file'):'Email turned off',
    ]+($assignee!==null?['Assigned staff'=>$display($staffAddress)]:[]);
}

function claim_preview_plan(string $kind,array $case,?array $assignee=null): array {
    $notesEnabled=filter_var(envv('ALMA_ENABLE_NOTE_UPDATES','false'),FILTER_VALIDATE_BOOLEAN);
    $partnerEmailEnabled=(int)($case['partner_notify_email']??0)===1&&trim((string)($case['partner_email']??''))!=='';
    $targets=claim_preview_targets($case,$assignee);
    if($kind==='open'&&$partnerEmailEnabled)$targets['Search team']='Saved for the case page; no request email is sent during case creation.';
    return [
        'item'=>(string)($case['item_title']??''),
        'targets'=>$targets,
        'alma'=>match(true){
            $kind==='reopen'=>'No new Alma note is written when a case is reopened.',
            !$notesEnabled=>'No Alma note will be written. Alma note updates are disabled.',
            $kind==='open'=>'The tracker will try to add one internal note about opening the case.',
            default=>'The tracker will try to add two internal notes: the search or resolution notes, and the closure outcome.',
        },
        'search_request'=>$kind==='open'&&$partnerEmailEnabled,
        'partner_reopen_notice'=>$kind==='reopen'&&$partnerEmailEnabled,
        'note_type'=>$notesEnabled&&$kind!=='reopen'?envv('ALMA_CLAIMS_NOTE_TYPE','OTHER'):'',
    ];
}

/**
 * Select exactly one partner message for a closure. The dedicated closure
 * notice still closes the loop on an existing correspondence; Off suppresses
 * routine updates, not an already-requested search's closure or withdrawal.
 */
function claim_closure_partner_mail_plan(array $case, bool $hasCorrespondence, ?array $withdrawalMailboxes=null): array {
    $enabled=(int)($case['partner_notify_email']??0)===1;
    $kind=match(true){
        $withdrawalMailboxes!==null=>'withdrawal',
        $hasCorrespondence=>'closure',
        $enabled=>'update',
        default=>'off',
    };
    $candidates=$withdrawalMailboxes??($kind==='off'?[]:email_addresses((string)($case['partner_email']??'')));
    $recipients=[];
    foreach($candidates as $address){
        if(filter_var($address,FILTER_VALIDATE_EMAIL))$recipients[strtolower($address)]??=$address;
    }
    return ['kind'=>$kind,'recipients'=>array_values($recipients)];
}

function claim_apply_closure_partner_mail_preview(array $preview, array $mail, bool $hasNotes): array {
    $recipients=$mail['recipients'];
    $preview['targets']['Search team']=$recipients?implode(', ',$recipients):match($mail['kind']){
        'off'=>'Email turned off',
        'withdrawal'=>'No request was sent; no withdrawal email.',
        default=>'No valid email address on file; no email will be sent.',
    };
    $preview['partner_notice']=!$recipients?'':match($mail['kind']){
        'closure'=>'The search team will receive a case closure notice because there was prior correspondence. This notice is sent even when routine search team email is turned off.',
        'withdrawal'=>'The previously contacted search team will receive a withdrawal notice with the case outcome.',
        default=>'The search team will receive a case outcome update.',
    };
    $preview['partner_notes']=$hasNotes&&$mail['kind']==='update'&&$recipients!==[];
    // Keep the actual delivery plan in the confirmation fingerprint.
    $preview['partner_mail']=$mail;
    return $preview;
}

function claim_preview_fingerprint(array $value): string {
    ksort($value);
    return hash('sha256',json_encode($value,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE));
}

function claim_preview_issue(array &$session,int $actor,int $caseId,?array $case,array $plan,array $post,int $now): string {
    $pending=$session['claim_action_previews']??[];
    $pending=array_filter($pending,static fn(array $entry):bool=>$entry['until']>$now);
    $pending=array_slice($pending,-7,null,true);
    $token=bin2hex(random_bytes(24));
    $pending[$token]=['actor'=>$actor,'case'=>$caseId,'fingerprint'=>$case?claim_preview_fingerprint($case):'',
        'plan'=>claim_preview_fingerprint($plan),'post'=>$post,'until'=>$now+600];
    $session['claim_action_previews']=$pending;
    return $token;
}

function claim_preview_take(array &$session,mixed $token,int $actor,int $caseId,?array $case,int $now): ?array {
    if(!is_string($token)||!preg_match('/^[a-f0-9]{48}$/D',$token))return null;
    $entry=$session['claim_action_previews'][$token]??null;
    unset($session['claim_action_previews'][$token]);
    if(!$entry||$entry['actor']!==$actor||$entry['case']!==$caseId||$entry['until']<=$now)return null;
    if(!hash_equals($entry['fingerprint'],$case?claim_preview_fingerprint($case):''))return null;
    return $entry;
}

function claim_render_preview(string $kind,array $plan,?array $case,string $returnPath,?string $warning=null): never {
    $id=(int)($case['id']??0);
    $post=$_POST;
    unset($post['_csrf'],$post['preview_token']);
    // Bound the transient session copy; never place email/body or case data in the confirmation form.
    if(strlen(serialize($post))>32000){http_response_code(400);exit('The case review is too large. Shorten the notes and try again.');}
    $token=claim_preview_issue($_SESSION,(int)user()['id'],$id,$case,$plan,$post,time());
    $verb=match($kind){'open'=>'open','reopen'=>'reopen',default=>'close'};
    $title='Review before you '.$verb.' this case';
    $action=match($kind){'open'=>'Confirm and open case','reopen'=>'Confirm and reopen case',default=>'Confirm and close case'};
    render_start($title);
    echo '<section class="card claim-action-preview"><p class="eyebrow">Review planned changes</p><h1>'.h($title).'</h1><p><strong>'.h($plan['item']).'</strong></p><p>Nothing has been saved or sent yet.</p>';
    if($warning!==null)echo '<div class="flash error"><strong>Check the item in Alma.</strong> '.h($warning).'</div>';
    echo '<h2>Email recipients</h2><dl>';
    foreach($plan['targets'] as $role=>$destination){
        echo '<div><dt><strong>'.h($role).'</strong></dt><dd>'.h($destination).'</dd></div>';
    }
    echo '</dl>';
    if(!empty($plan['search_request']))echo '<h2>Search request</h2><p>No search request will be sent during case creation. After the case is created, review the current search step and send the request from the case page when you are ready.</p>';
    if(!empty($plan['partner_reopen_notice']))echo '<h2>Partner notification</h2><p>The partner will be told that the case has reopened. No search request will be sent; they will be contacted if their assistance is needed.</p>';
    if(isset($plan['outcome']))echo '<h2>Case outcome</h2><p>'.h($plan['outcome']).'</p>';
    if(!empty($plan['partner_notice']))echo '<h2>Search team notification</h2><p>'.h($plan['partner_notice']).'</p>';
    if(!empty($plan['partner_notes']))echo '<p>The partner email will include the search notes you entered.</p>';
    echo '<h2>What will change in Alma</h2><p>'.h($plan['alma']).'</p><p class="muted">The tracker will not check in the item or change charges.</p>';
    echo '<form method="post" action="'.h(claims_case_path($id,$returnPath)).'"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'"><input type="hidden" name="preview_token" value="'.h($token).'">'.($warning!==null?'<label class="checkbox-label"><input type="checkbox" name="confirm_checkin_warning" value="1" required> I’ve reviewed the item status in Alma.</label>':'').'<div class="actions"><button name="action" value="confirm_case_preview">'.h($action).'</button><button class="secondary" name="action" value="cancel_case_preview" formnovalidate>'.($id?'Cancel':'Back to intake').'</button></div></form></section>';
    render_end();exit;
}

function claim_render_search_request_preview(array $case,string $returnPath,array $plan,?string $warning=null): never {
    $step=(int)$plan['step'];
    $token=claim_preview_issue($_SESSION,(int)user()['id'],(int)$case['id'],$case,$plan,[],time());
    $_SESSION['partner_request_preview_overlays'][(int)$case['id']]=[
        'case_id'=>(int)$case['id'],'step'=>$step,'token'=>$token,'plan'=>$plan,'warning'=>$warning,'until'=>time()+600,
    ];
    $url=claims_case_path((int)$case['id'],$returnPath,['search'=>$step,'partner_request_preview'=>'1']).case_search_anchor($step);
    redirect($url);
}

function claim_search_request_preview_overlay(array $case,string $returnPath,array $overlay): string {
    $step=(int)$overlay['step'];$plan=$overlay['plan'];$token=(string)$overlay['token'];
    $back=claims_case_path((int)$case['id'],$returnPath,['search'=>$step,'partner_request_cancel'=>'1']).case_search_anchor($step);
    $html='<div class="partner-request-overlay" id="partner-request-overlay" data-cancel-url="'.h($back).'"><section class="partner-request-dialog" role="dialog" aria-modal="true" aria-labelledby="partner-request-title" tabindex="-1"><p class="eyebrow">Search '.$step.' handoff</p><h2 id="partner-request-title">Review search request</h2><p class="muted">Nothing has been saved or sent yet.</p>';
    if(($overlay['warning']??null)!==null)$html.='<p class="flash error" role="alert">'.h((string)$overlay['warning']).'</p>';
    $html.='<form method="post" action="'.h(claims_case_path((int)$case['id'],$returnPath)).'" data-case-type="'.h($case['loan_type']).'"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'"><input type="hidden" name="handoff_step" value="'.$step.'"><input type="hidden" name="handoff_preview" value="'.h($token).'">';
    $html.='<h3>Search team contact</h3>'.partner_institution_field($plan['partner_name'],false,$case['loan_type']==='CLS');
    $html.='<label>Search team email<input type="text" name="partner_email" inputmode="email" maxlength="255" required value="'.h($plan['partner_email']).'"></label><p class="muted">Use work addresses separated by commas. Sending saves these contact details and enables search emails for this case.</p>';
    $html.='<label>Note for the partner (optional)<textarea name="partner_request_note" rows="3" maxlength="1000">'.h($plan['note']).'</textarea></label><p class="muted">This note goes in the email. Do not include patron information. Your staff search notes stay out of this request.</p>';
    $html.='<div class="actions"><button class="secondary" name="action" value="partner_handoff_refresh" formnovalidate>Update email preview</button></div>';
    $html.='<div class="partner-request-email-preview"><h3>Email preview</h3><dl><dt><strong>To</strong></dt><dd>'.h($plan['mailboxes']?implode(', ',$plan['mailboxes']):'Add a valid search team email above.').'</dd><dt><strong>Subject</strong></dt><dd>'.h($plan['subject']).'</dd></dl><p>'.h($plan['body']).'</p></div>';
    $html.='<h3>What happens next</h3><p>Each address gets a private response link. Recipients verify their mailbox before reporting Searching, Found, or Not found. The current search stays open and tracks their replies. Sending does not notify the patron, close the case, or write to Alma.</p>';
    $html.='<label class="checkbox-label"><input type="checkbox" name="confirm_partner_send" value="1" required> I reviewed the recipients and email and want to send this request.</label>';
    $html.='<div class="actions"><button name="action" value="partner_handoff_confirm">Send request</button><a class="button secondary" href="'.h($back).'">Cancel</a></div></form></section></div>';
    $html.='<script>(()=>{const overlay=document.getElementById("partner-request-overlay");const dialog=overlay?.querySelector("[role=dialog]");if(!overlay||!dialog)return;document.body.classList.add("has-partner-request-overlay");const focusable=()=>[...dialog.querySelectorAll("a[href],button:not([disabled]),input:not([type=hidden]):not([disabled]),select:not([disabled]),textarea:not([disabled])")];focusable()[0]?.focus();dialog.addEventListener("keydown",event=>{if(event.key==="Escape"){event.preventDefault();location.href=overlay.dataset.cancelUrl;return;}if(event.key!=="Tab")return;const items=focusable();if(!items.length)return;const first=items[0],last=items[items.length-1];if(event.shiftKey&&document.activeElement===first){event.preventDefault();last.focus();}else if(!event.shiftKey&&document.activeElement===last){event.preventDefault();first.focus();}});overlay.addEventListener("click",event=>{if(event.target===overlay)location.href=overlay.dataset.cancelUrl;});})();</script>';
    return $html;
}
