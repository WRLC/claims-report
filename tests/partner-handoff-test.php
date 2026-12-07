<?php
declare(strict_types=1);
require __DIR__.'/../src/partner-handoff.php';
function email_addresses(string $value):array {return array_filter(array_map('trim',explode(',',$value)));}
function expect_handoff(bool $ok,string $name):void {if(!$ok)throw new RuntimeException($name);}
$case=['loan_type'=>'ILL','partner_notify_email'=>1,'partner_name'=>'A lending library','partner_email'=>'Library@example.invalid, library@example.invalid, bad, alternate@example.invalid'];
expect_handoff(partner_handoff_mailboxes($case)===['library@example.invalid','alternate@example.invalid'],'Only configured valid partner mailboxes, deduplicated');
expect_handoff(partner_handoff_mailboxes(array_replace($case,['loan_type'=>'local']))===[],'Local cases cannot hand off');
expect_handoff(partner_handoff_mailboxes(array_replace($case,['partner_notify_email'=>0]))===[],'Opt out disables handoff');
expect_handoff(partner_handoff_mailbox_label('library@example.invalid')==='l•••@example.invalid','Public view masks local part');
$one=partner_handoff_hash_code(1,'session-a','012345','test-secret');
expect_handoff(!hash_equals($one,partner_handoff_hash_code(1,'session-b','012345','test-secret')),'Code is bound to requesting browser');
expect_handoff(!hash_equals($one,partner_handoff_hash_code(2,'session-a','012345','test-secret')),'Code is bound to specific request');
expect_handoff(partner_handoff_choices()===['in_progress'=>'Searching','complete'=>'Found','not_found'=>'Not found'],'Only the permitted external outcomes');
echo "Partner handoff unit checks passed.\n";
