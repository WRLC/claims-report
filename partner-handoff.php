<?php
declare(strict_types=1);
require __DIR__.'/src/bootstrap.php';
require_once __DIR__.'/src/alma-search-hint.php';
require __DIR__.'/src/partner-handoff.php';

header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$token=is_string($_GET['t']??null)?$_GET['t']:'';
$link=partner_handoff_find($token);
$case=null;
if($link){
    // Select only the external view and the records needed to verify the configured recipient.
    $q=db()->prepare("SELECT c.id,c.public_id,c.item_title,c.item_barcode,c.loan_type,c.stage,c.resolution,c.partner_status,c.partner_name,c.partner_email,c.partner_notify_email,c.updated_at,i.name institution_name,i.timezone institution_timezone,COALESCE(u.display_name,creator.display_name) assignee_name,COALESCE(u.email,creator.email) assignee_email FROM claims_cases c JOIN institutions i ON i.id=c.institution_id LEFT JOIN users u ON u.id=c.assigned_to AND u.active=1 LEFT JOIN users creator ON creator.id=c.created_by AND creator.active=1 WHERE c.id=?");
    $q->execute([(int)$link['case_id']]);
    $case=$q->fetch()?:null;
}
if(!$link||!$case||$case['stage']==='closed'||!in_array($link['mailbox'],partner_handoff_mailboxes($case),true)){
    http_response_code(404);
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Partner link unavailable</title><main><h1>Partner link unavailable</h1><p>Contact the library that sent the request for a fresh link.</p></main>';
    exit;
}
app_set_timezone($case['institution_timezone']??null);
$path='partner-handoff.php?t='.$token;
$flash=$_SESSION['partner_handoff_flash'][$link['token_hash']]??null;
unset($_SESSION['partner_handoff_flash'][$link['token_hash']]);
if($_SERVER['REQUEST_METHOD']==='POST'){
    csrf_token();csrf_check();
    $action=is_string($_POST['action']??null)?$_POST['action']:'';
    [$ok,$message]=partner_handoff_public_action($token,$link,$action,$_POST);
    $all=array_slice($_SESSION['partner_handoff_flash']??[],-7,null,true);
    $all[$link['token_hash']]=[$ok,$message];
    $_SESSION['partner_handoff_flash']=$all;
    header('Location: '.$path,true,303);exit;
}
$verified=(int)($_SESSION['partner_handoff_verified'][$link['token_hash']]??0)>time();
$final=in_array($case['partner_status'],['complete','not_found'],true);
$caseStatus=match((string)$case['stage']){
    'closed'=>($case['resolution']==='complete'?'Item found':($case['resolution']==='not_found'?'Item not found':'Closed')),
    'resolution'=>'Final resolution',
    default=>preg_match('/^search_([1-4])$/',(string)$case['stage'],$step)?'Search '.$step[1].' in progress':ucfirst(str_replace('_',' ',(string)$case['stage'])),
};
$waitingMessage=match((string)$case['partner_status']){
    'requested'=>'Request Sent · Awaiting Response. The case owner is waiting for your team’s update.',
    'under_review'=>'Request Under Review. Your work email is verified, and you can report a search update below.',
    'in_progress'=>'The case owner is waiting for the partner search team’s final result.',
    'complete'=>'A partner result has been received and is waiting for the case owner to verify.',
    'not_found'=>'A partner search result has been received and is waiting for the case owner to review.',
    default=>'No partner response is currently pending.',
};
$waitingTone=match((string)$case['partner_status']){'requested'=>'waiting','under_review'=>'under-review','in_progress'=>'waiting','complete','not_found'=>'received',default=>'idle'};
if($case['stage']==='closed'){$waitingMessage='This case is closed. Response links are no longer active.';$waitingTone='closed';}
$replyDueAt=partner_handoff_reply_due_at((int)$case['id'],(string)$case['partner_status']);
$publicCorrespondence=[];
$q=db()->prepare("SELECT event_type,summary,detail_json,created_at FROM case_events WHERE case_id=? AND event_type IN ('partner_handoff_sent','partner_handoff_result','partner_handoff_delivery','partner_handoff_revoked') ORDER BY id ASC");$q->execute([(int)$case['id']]);
foreach($q->fetchAll() as $entry){$details=json_decode((string)($entry['detail_json']??''),true);$details=is_array($details)?$details:[];$isPartnerReply=$entry['event_type']==='partner_handoff_result'&&($details['source']??'')!=='staff';$summary=$entry['event_type']==='partner_handoff_sent'?'Search request sent':($entry['event_type']==='partner_handoff_result'?'Partner search team reported '.(partner_handoff_choices()[(string)($details['status']??'')]??'an update'):($entry['event_type']==='partner_handoff_revoked'?((($details['reason']??'')==='owner_withdrew'||($details['reason']??'')==='outcome_changed')?'Partner search request withdrawn':'Partner response links revoked'):(string)$entry['summary']));$sender=$isPartnerReply?'Partner search team':(($details['source']??'')==='staff'?'Staff: '.trim((string)($details['display_name']??'Case team')):'Case team');$tone=$isPartnerReply?case_search_status_tone((string)($details['status']??'')):'';$publicCorrespondence[]=['time'=>(string)$entry['created_at'],'summary'=>$summary,'note'=>trim((string)($details['note']??'')),'direction'=>$isPartnerReply?'partner':'case','sender'=>$sender,'tone'=>$tone];}
$q=db()->prepare("SELECT template_key,status,created_at FROM notification_log WHERE case_id=? AND channel='email' AND template_key LIKE 'partner_%' ORDER BY id ASC");$q->execute([(int)$case['id']]);
foreach($q->fetchAll() as $entry){$summary=match((string)$entry['template_key']){'partner_case_closed'=>'Case closure thank-you email','partner_search_by_reply'=>'Search request email','partner_update'=>'Partner case update email',default=>'Partner email'};$publicCorrespondence[]=['time'=>(string)$entry['created_at'],'summary'=>$summary.($entry['status']==='sent'?' sent':' was not sent'),'note'=>'','direction'=>'case','sender'=>'Case team'];}
usort($publicCorrespondence,static fn(array $a,array $b):int=>strcmp($b['time'],$a['time']));
$itemCallNumber=partner_handoff_item_call_number($case);
$form='<form method="post" action="'.h($path).'"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'">';
echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Report search result · WRLC Claims Tracker</title><link rel="stylesheet" href="assets/app.css?v=correspondence-chat-layout-20261208"><link rel="stylesheet" href="assets/partner-verification.css"><script src="assets/flash-notifications.js?v=20261209" defer></script><script src="assets/partner-verification.js" defer></script></head><body><header><div class="brand">WRLC Claims Tracker</div></header><main class="partner-public-main"><section class="card public-handoff-page">';
echo '<div class="public-handoff-heading"><div><p class="eyebrow">Partner search request</p><p class="public-case-reference">Case reference · '.h($case['public_id']).'</p></div><span class="public-secure-label">No account needed</span></div>';
echo '<div class="public-handoff-overview"><section class="public-item-summary"><p class="eyebrow">Item to locate</p><h1>'.h($case['item_title']).'</h1><p class="public-item-instruction">Please check your library for this item and report the result to the owning library.</p><dl class="public-item-facts"><div><dt>Item barcode</dt><dd>'.h($case['item_barcode']?:'Not provided').'</dd></div><div><dt>Call number</dt><dd>'.h($itemCallNumber!==''?$itemCallNumber:'Not available from Alma').'</dd></div></dl></section>';
echo '<section class="public-case-status"><div class="public-status-heading"><div><p class="eyebrow">Case status</p><span class="badge">'.h($caseStatus).'</span></div><span class="public-updated">Updated '.h(app_format_datetime($case['updated_at']??'')).'</span></div><p class="public-waiting-status public-status-'.h($waitingTone).'">'.h($waitingMessage).'</p>';
if($replyDueAt!==null)echo '<p class="public-reply-due"><strong>Partner reply due by</strong><span>'.h((new DateTimeImmutable('@'.$replyDueAt))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('M j, Y g:i a')).'</span></p>';
echo '<div class="public-requested-by"><span class="public-requested-icon" aria-hidden="true">↗</span><p><strong>Requested by</strong><span>'.h(institution_label($case['institution_name'])).($case['assignee_name']?' · '.h($case['assignee_name']):'').'</span>';
if(filter_var($case['assignee_email']??'',FILTER_VALIDATE_EMAIL))echo '<a href="'.h('mailto:'.$case['assignee_email']).'">Contact the case owner</a>';
echo '</p></div></section></div>';
if($flash)echo '<p class="flash'.($flash[0]?'':' error').'" role="status">'.h($flash[1]).'</p>';
if($final)echo '<p class="flash public-latest-result"><strong>Latest reported result:</strong> '.h(partner_handoff_choices()[$case['partner_status']]).'. You can send another update while the case remains open.</p>';
if($verified){
    echo '<section class="public-response-panel"><div class="public-response-heading"><p class="eyebrow">Verified partner</p><h2>Report your search</h2><p>Share what your team found. You can return later to send another update.</p></div>'.$form.'<label>Search result<select name="status" required><option value="">Choose a result</option>';
    foreach(partner_handoff_choices() as $key=>$value)echo '<option value="'.h($key).'">'.h($value).'</option>';
    echo '</select></label><label>Note to the owning library <span class="muted">(optional)</span><textarea name="note" maxlength="1000" rows="4" placeholder="Where you checked or where the item is"></textarea></label><p class="muted">Do not include patron names, contact details, or account information.</p><button name="action" value="submit">Send update</button></form></section>';
}else{
    $codeSent=(bool)($flash[0]??false)&&str_contains((string)($flash[1]??''),'Verification code has been sent via email.');
    echo '<section class="partner-verification" aria-labelledby="partner-verification-title" data-code-sent="'.($codeSent?'true':'false').'">';
    echo '<div class="partner-verification-heading"><span class="partner-verification-icon" aria-hidden="true">✉</span><div><p class="eyebrow">Secure access · No account needed</p><h2 id="partner-verification-title">Report search progress or result</h2><p>Verify your work email to send an update. We’ll send a six-digit code to <strong>'.h(partner_handoff_mailbox_label($link['mailbox'])).'</strong>.</p></div></div>';
    echo '<div class="partner-verification-steps"><section class="partner-verification-step"><div class="partner-verification-step-title"><span class="partner-verification-number">1</span><div><h3>Send a verification code</h3><p>We’ll email a code that expires in 10 minutes.</p></div></div>'.$form.'<button name="action" value="code">Email a verification code</button></form></section>';
    echo '<section class="partner-verification-step partner-code-entry"><div class="partner-verification-step-title"><span class="partner-verification-number">2</span><div><h3>Enter your six-digit code</h3><p>Use the code from your work mailbox to unlock the response form.</p></div></div>'.$form.'<label class="partner-code-label" for="partner-verification-code">Verification code</label><input id="partner-verification-code" class="partner-verification-code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" placeholder="000000" aria-describedby="partner-code-help" required><p id="partner-code-help" class="partner-code-help" aria-live="polite">Enter the six digits from your email.</p><button id="partner-verify-button" class="secondary" name="action" value="verify">Verify code</button></form></section></div>';
    echo '<p class="partner-verification-privacy">Your email address is used only to verify access to this search request. Do not include patron information in your update.</p></section>';
}
echo '<details class="public-correspondence"><summary>Correspondence history ('.count($publicCorrespondence).')</summary>';
if(!$publicCorrespondence)echo '<p class="muted">No partner correspondence has been recorded.</p>';
else{echo '<ol class="correspondence-thread">';foreach($publicCorrespondence as $entry){$direction=(string)$entry['direction'];$avatar=$direction==='partner'?'<path d="M3 21h18M5 21V6l7-4 7 4v15M9 10h.01M15 10h.01M9 14h.01M15 14h.01"/>':'<circle cx="12" cy="8" r="3.5"/><path d="M5 21v-1.5a7 7 0 0 1 14 0V21"/>';echo '<li class="correspondence-message is-'.h($direction).(!empty($entry['tone'])?' status-'.h($entry['tone']):'').'"><span class="correspondence-avatar'.($direction==='case'?' is-case':' is-partner').'" aria-hidden="true"><svg viewBox="0 0 24 24">'.$avatar.'</svg></span><div class="correspondence-message-bubble"><div class="correspondence-message-meta"><strong>'.h($entry['sender']).'</strong><time>'.h(app_format_datetime($entry['time'])).'</time></div><p class="correspondence-message-title">'.h($entry['summary']).'</p>';if($entry['note']!=='')echo '<p class="correspondence-message-note">'.nl2br(h($entry['note'])).'</p>';echo '</div></li>';}echo '</ol>';}
echo '</details></section></main></body></html>';
