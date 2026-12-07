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
