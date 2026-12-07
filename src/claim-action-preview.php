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
    if(!empty($plan['partner_notes']))echo '<p>The partner email will include the search notes you entered.</p>';
    echo '<h2>What will change in Alma</h2><p>'.h($plan['alma']).'</p><p class="muted">The tracker will not check in the item or change charges.</p>';
    echo '<form method="post" action="'.h(claims_case_path($id,$returnPath)).'"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'"><input type="hidden" name="preview_token" value="'.h($token).'">'.($warning!==null?'<label class="checkbox-label"><input type="checkbox" name="confirm_checkin_warning" value="1" required> I’ve reviewed the item status in Alma.</label>':'').'<div class="actions"><button name="action" value="confirm_case_preview">'.h($action).'</button><button class="secondary" name="action" value="cancel_case_preview" formnovalidate>'.($id?'Cancel':'Back to intake').'</button></div></form></section>';
    render_end();exit;
}

function claim_render_search_request_preview(array $case,string $returnPath,array $plan,?string $warning=null): never {
    $step=(int)$plan['step'];
    $token=claim_preview_issue($_SESSION,(int)user()['id'],(int)$case['id'],$case,$plan,[],time());
    $back=claims_case_path((int)$case['id'],$returnPath,['search'=>$step]).case_search_anchor($step);
    render_start('Review search request');
    echo '<section class="card claim-action-preview"><p class="eyebrow">Search '.$step.' handoff</p><h1>Review search request</h1><p>No changes have been saved or emails sent.</p>';
    if($warning!==null)echo '<p class="flash error" role="alert">'.h($warning).'</p>';
    echo '<form method="post" action="'.h(claims_case_path((int)$case['id'],$returnPath)).'"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'"><input type="hidden" name="handoff_step" value="'.$step.'"><input type="hidden" name="handoff_preview" value="'.h($token).'">';
    echo '<h2>Search team contact</h2>'.partner_institution_field($plan['partner_name'],false,$case['loan_type']==='CLS');
    echo '<label>Search team email<input type="text" name="partner_email" inputmode="email" maxlength="255" required value="'.h($plan['partner_email']).'"></label><p class="muted">Use work addresses separated by commas. Sending saves these contact details and enables search emails for this case.</p>';
    echo '<label>Note for the partner (optional)<textarea name="partner_request_note" rows="3" maxlength="1000">'.h($plan['note']).'</textarea></label><p class="muted">This note goes in the email. Do not include patron information. Your staff search notes stay out of this request.</p>';
    echo '<div class="actions"><button class="secondary" name="action" value="partner_handoff_refresh" formnovalidate>Update email preview</button></div>';
    echo '<h2>Email preview</h2><dl><dt><strong>To</strong></dt><dd>'.h($plan['mailboxes']?implode(', ',$plan['mailboxes']):'Add a valid search team email above.').'</dd><dt><strong>Subject</strong></dt><dd>'.h($plan['subject']).'</dd></dl>';
    echo '<p>'.nl2br(h($plan['body'])).'</p>';
    echo '<h2>What happens next</h2><p>Each address gets a private response link. Recipients verify their mailbox before reporting Searching, Found, or Not found. The current search stays open and tracks their replies. Sending does not notify the patron, close the case, or write to Alma.</p>';
    echo '<label class="checkbox-label"><input type="checkbox" name="confirm_partner_send" value="1" required> I reviewed the recipients and email and want to send this request.</label>';
    echo '<div class="actions"><button name="action" value="partner_handoff_confirm">Send request</button><a class="button secondary" href="'.h($back).'">Cancel</a></div></form></section>';
    render_end();exit;
}
