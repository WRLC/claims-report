<?php
declare(strict_types=1);
require __DIR__.'/../src/claim-action-preview.php';
function email_only_preference(array $case):string {return (string)($case['patron_notice_channel']??'email');}
function email_addresses(string $input):array {return array_filter(array_map('trim',explode(',',$input)));}
function envv(string $key,string $default=''):string {return getenv($key)===false?$default:(string)getenv($key);}
function expect_preview(bool $pass,string $label):void {if(!$pass)throw new RuntimeException($label);}
putenv('ALMA_ENABLE_NOTE_UPDATES=false');
$c=['id'=>7,'item_title'=>'Fixture','patron_email'=>'patron@example.invalid','patron_notice_channel'=>'email','partner_notify_email'=>1,'partner_email'=>'Partner@example.invalid, partner@example.invalid, second@example.invalid'];
$open=claim_preview_plan('open',$c,['email'=>'operator@example.invalid']);
expect_preview($open['targets']===['Patron'=>'patron@example.invalid','Search team'=>'Saved for the case page; no request email is sent during case creation.','Assigned staff'=>'operator@example.invalid'],'Recipients and dedup match live dispatch');
expect_preview(str_contains($open['alma'],'disabled'),'Disabled note setting is respected');
putenv('ALMA_ENABLE_NOTE_UPDATES=true');
expect_preview(str_contains(claim_preview_plan('close_found',$c)['alma'],'two internal notes'),'Close plan lists both notes');
expect_preview(str_contains(claim_preview_plan('reopen',$c)['alma'],'No new Alma note'),'Reopen does not promise a note');
expect_preview(claim_preview_targets(['patron_email'=>'bad', 'patron_notice_channel'=>'none'])['Patron']==='Email turned off','Opt-out is explicit');
expect_preview(str_contains(claim_preview_targets(['patron_email'=>'bad'])['Patron'],'invalid'),'Invalid recipient is not shown as sendable');
$off=array_replace($c,['partner_notify_email'=>0,'partner_email'=>$c['partner_email'].', invalid-address']);
$closure=claim_closure_partner_mail_plan($off,true);
$close=claim_preview_plan('close_found',$off);
$preview=claim_apply_closure_partner_mail_preview($close,$closure,true);
expect_preview($closure===['kind'=>'closure','recipients'=>['Partner@example.invalid','second@example.invalid']],'Prior correspondence overrides routine opt-out with valid, deduplicated recipients');
expect_preview($preview['targets']['Search team']==='Partner@example.invalid, second@example.invalid'&&str_contains($preview['partner_notice'],'prior correspondence'),'Preview names the actual closure recipients and reason');
expect_preview(!$preview['partner_notes'],'Dedicated closure notice does not include staff notes');
$noHistory=claim_apply_closure_partner_mail_preview($close,claim_closure_partner_mail_plan($off,false),true);
expect_preview($noHistory['targets']['Search team']==='Email turned off'&&$noHistory['partner_mail']['recipients']===[],'No prior correspondence preserves opt-out');
expect_preview(claim_preview_fingerprint($preview)!==claim_preview_fingerprint($noHistory),'New correspondence invalidates the prior preview plan');
$update=claim_apply_closure_partner_mail_preview($close,claim_closure_partner_mail_plan($c,false),true);
expect_preview($update['partner_mail']['kind']==='update'&&$update['partner_notes'],'Enabled routine outcome mail keeps staff notes');
$withdrawal=claim_apply_closure_partner_mail_preview($close,claim_closure_partner_mail_plan($off,true,['already-contacted@example.invalid']),true);
expect_preview($withdrawal['partner_mail']['kind']==='withdrawal'&&!$withdrawal['partner_notes']&&$withdrawal['targets']['Search team']==='already-contacted@example.invalid','Withdrawal uses actual past recipients rather than the saved mailbox');
$emptyWithdrawal=claim_apply_closure_partner_mail_preview($close,claim_closure_partner_mail_plan($off,true,[]),true);
expect_preview($emptyWithdrawal['partner_mail']['recipients']===[]&&str_contains($emptyWithdrawal['targets']['Search team'],'no withdrawal email'),'An unsent request never falls back to closure mail');
$invalid=claim_apply_closure_partner_mail_preview($close,claim_closure_partner_mail_plan(array_replace($off,['partner_email'=>'invalid']),true),false);
expect_preview($invalid['partner_mail']['recipients']===[]&&str_contains($invalid['targets']['Search team'],'No valid'),'Invalid mailbox cannot receive closure mail');
$session=[];
$post=['action'=>'save_search','search_note'=>'server copy'];
$token=claim_preview_issue($session,5,7,$c,$open,$post,100);
expect_preview(claim_preview_take($session,$token,5,7,$c,105)['post']===$post,'Use prior server payload');
expect_preview(claim_preview_take($session,$token,5,7,$c,106)===null,'No replay');
$token=claim_preview_issue($session,5,7,$c,$open,$post,100);
$changed=$c;$changed['patron_email']='different@example.invalid';
expect_preview(claim_preview_take($session,$token,5,7,$changed,101)===null,'Changed recipient invalidates confirmation');
$token=claim_preview_issue($session,5,7,$c,$open,$post,100);
expect_preview(claim_preview_take($session,$token,6,7,$c,102)===null,'Cannot confirm as a different actor');
$token=claim_preview_issue($session,5,7,$c,$open,$post,100);
expect_preview(claim_preview_take($session,$token,5,7,$c,700)===null,'Confirmation expires at ten minutes');
echo "Case preview tests passed.\n";
