<?php
declare(strict_types=1);
require __DIR__.'/src/bootstrap.php';
require __DIR__.'/src/partner-handoff.php';

header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$token=is_string($_GET['t']??null)?$_GET['t']:'';
$link=partner_handoff_find($token);
$case=null;
if($link){
    // Select only the external view and the records needed to verify the configured recipient.
    $q=db()->prepare("SELECT c.id,c.public_id,c.item_title,c.item_barcode,c.loan_type,c.stage,c.partner_status,c.partner_name,c.partner_email,c.partner_notify_email,i.name institution_name,COALESCE(u.display_name,creator.display_name) assignee_name,COALESCE(u.email,creator.email) assignee_email FROM claims_cases c JOIN institutions i ON i.id=c.institution_id LEFT JOIN users u ON u.id=c.assigned_to AND u.active=1 LEFT JOIN users creator ON creator.id=c.created_by AND creator.active=1 WHERE c.id=?");
    $q->execute([(int)$link['case_id']]);
    $case=$q->fetch()?:null;
}
if(!$link||!$case||$case['stage']==='closed'||!in_array($link['mailbox'],partner_handoff_mailboxes($case),true)){
    http_response_code(404);
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Partner link unavailable</title><main><h1>Partner link unavailable</h1><p>Contact the library that sent the request for a fresh link.</p></main>';
    exit;
}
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
$form='<form method="post" action="'.h($path).'"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'">';
echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Report search result · WRLC Claims Tracker</title><link rel="stylesheet" href="assets/app.css"></head><body><header><div class="brand">WRLC Claims Tracker</div></header><main><section class="card">';
echo '<p class="eyebrow">Search request · '.h($case['public_id']).'</p><h1>'.h($case['item_title']).'</h1><p><strong>Item barcode:</strong> '.h($case['item_barcode']?:'Not provided').'</p><p>Please check your library for this item and report the result to the owning library.</p>';
echo '<p><strong>Requested by:</strong> '.h(institution_label($case['institution_name'])).($case['assignee_name']?' · '.h($case['assignee_name']):'').'</p>';
if(filter_var($case['assignee_email']??'',FILTER_VALIDATE_EMAIL))echo '<p><a href="'.h('mailto:'.$case['assignee_email']).'">Contact the case owner</a></p>';
if($flash)echo '<p class="flash'.($flash[0]?'':' error').'" role="status">'.h($flash[1]).'</p>';
if($final)echo '<p><strong>Result recorded:</strong> '.h(partner_handoff_choices()[$case['partner_status']]).'. Contact the case owner if it needs correcting.</p>';
elseif($verified){
    echo '<h2>Report your search</h2>'.$form.'<label>Result<select name="status" required><option value="">Choose a result</option>';
    foreach(partner_handoff_choices() as $key=>$value)if($case['partner_status']!==$key)echo '<option value="'.h($key).'">'.h($value).'</option>';
    echo '</select></label><label>Optional note to the owning library<textarea name="note" maxlength="1000" rows="3" placeholder="Where you checked or where the item is"></textarea></label><p class="muted">Do not include patron names, contact details, or account information.</p><button name="action" value="submit">Send update</button></form>';
}else{
    echo '<h2>Report search progress or result</h2><p>No account is required. Verify your work mailbox first. A code will go to '.h(partner_handoff_mailbox_label($link['mailbox'])).'. Open the email and enter the code here.</p>';
    echo $form.'<button name="action" value="code">Email a verification code</button></form>';
    echo $form.'<label>Verification code<input name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" required></label><button class="secondary" name="action" value="verify">Verify code</button></form>';
}
echo '</section></main></body></html>';
