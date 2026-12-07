<?php
declare(strict_types=1);
require __DIR__.'/../src/partner-handoff.php';
function email_addresses(string $value):array {return array_filter(array_map('trim',explode(',',$value)));}
function alma_lookup_item(string $member,string $barcode):array {return ["ok"=>false];}
function expect_handoff(bool $ok,string $name):void {if(!$ok)throw new RuntimeException($name);}
$case=['loan_type'=>'ILL','partner_notify_email'=>1,'partner_name'=>'A lending library','partner_email'=>'Library@example.invalid, library@example.invalid, bad, alternate@example.invalid'];
expect_handoff(partner_handoff_mailboxes($case)===['library@example.invalid','alternate@example.invalid'],'Only configured valid partner mailboxes, deduplicated');
foreach(['local','CLS','P2P','ILL'] as $type){
    expect_handoff(partner_handoff_mailboxes(array_replace($case,['loan_type'=>$type,'partner_name'=>'']))===['library@example.invalid','alternate@example.invalid'],'Enabled mailbox supports '.$type);
}
[$subject,$body]=partner_handoff_request_message(['public_id'=>'CASE','item_title'=>"A library book
Subtitle",'item_barcode'=>'1234','patron_name'=>'PRIVATE'],'https://example.invalid/partner-handoff.php?t=synthetic');
expect_handoff(str_contains($subject,'Action requested: search')&&!str_contains($subject,"
"),'Action is stated and subject has no newlines');
expect_handoff(str_contains($body,'Please search your library')&&str_contains($body,'Barcode: 1234')&&str_contains($body,'/partner-handoff.php?'),'Email has actionable instructions and scoped response URL');
expect_handoff(!str_contains($body,'PRIVATE')&&!str_contains($body,'?share='),'No patron information or generic permalink');
expect_handoff(partner_handoff_mailboxes(array_replace($case,['partner_notify_email'=>0]))===[],'Opt out disables handoff');
expect_handoff(partner_handoff_mailbox_label('library@example.invalid')==='l•••@example.invalid','Public view masks local part');
$one=partner_handoff_hash_code(1,'session-a','012345','test-secret');
expect_handoff(!hash_equals($one,partner_handoff_hash_code(1,'session-b','012345','test-secret')),'Code is bound to requesting browser');
expect_handoff(!hash_equals($one,partner_handoff_hash_code(2,'session-a','012345','test-secret')),'Code is bound to specific request');
expect_handoff(partner_handoff_choices()===['in_progress'=>'Searching','complete'=>'Found','not_found'=>'Not found'],'Only the permitted external outcomes');
[, $reviewed]=partner_handoff_request_message(['stage'=>'search_1','public_id'=>'CASE','item_title'=>'Fixture','search_1_result'=>'PRIVATE STAFF NOTE'],'[Fixture link]','Please check the oversize shelf.');
expect_handoff(str_contains($reviewed,'Please check the oversize shelf.')&&!str_contains($reviewed,'PRIVATE STAFF NOTE'),'Only the expressly written partner note goes in the request');
echo "Partner handoff unit checks passed.\n";
