<?php
declare(strict_types=1);
require __DIR__.'/../src/case-search-timeline.php';
function expect_timeline(bool $ok,string $name):void {
    if(!$ok)throw new RuntimeException($name);
}
function test_timeline_event(int $id,string $type,array $details=[]):array {
    return ['id'=>$id,'event_type'=>$type,'detail_json'=>json_encode($details)];
}
$start=['stage'=>'search_1','partner_status'=>'not_required'];
expect_timeline(case_search_current($start)===1&&!case_search_handoff_state($start,1,[])['visible'],'No tracker on a fresh step');
$in=['stage'=>'search_2','search_1_at'=>'2026-12-01','search_2_status'=>'partner_requested','partner_status'=>'not_required'];
$edited=$in+['search_2_at'=>'2026-12-07'];
expect_timeline(case_search_step_status($in,1)==='not_found','Preserve old recorded search status');
expect_timeline(case_search_handoff_state($edited,2,[])['label']==='Request not yet sent','Draft is not a request sent');
$sent=test_timeline_event(12,'partner_handoff_sent',['search_step'=>2,'handoff_id'=>7]);
$reply=test_timeline_event(13,'partner_handoff_result',['search_step'=>2,'status'=>'in_progress','note'=>'Checked returns']);
$state=case_search_handoff_state($edited,2,[$reply,$sent]);
expect_timeline($state['key']==='in_progress'&&!case_search_outcome_allowed($state,'not_found'),'Searching holds progression');
expect_timeline(!case_search_handoff_state($edited,3,[$reply,$sent])['visible'],'Reply stays in the step that requested it');
expect_timeline(case_search_handoff_links([['id'=>7]],[$reply,$sent],2,1)===[['id'=>7]],'The link stays with its request step');
expect_timeline(case_search_handoff_links([['id'=>7]],[$reply,$sent],1,1)===[],'A scoped link cannot appear in a legacy step');
$found=test_timeline_event(14,'partner_handoff_result',['search_step'=>2,'status'=>'complete']);
$state=case_search_handoff_state($edited,2,[$found,$reply,$sent]);
expect_timeline($state['key']==='complete'&&case_search_outcome_allowed($state,'complete')&&!case_search_outcome_allowed($state,'not_found'),'Found prompts staff verification');
$retry=test_timeline_event(15,'partner_handoff_sent',['search_step'=>2,'handoff_id'=>8]);
expect_timeline(case_search_handoff_state($edited,2,[$retry,$found,$reply,$sent])['key']==='requested','Resending starts a fresh wait');
$miss=test_timeline_event(16,'partner_handoff_result',['search_step'=>2,'status'=>'not_found']);
expect_timeline(case_search_outcome_allowed(case_search_handoff_state($edited,2,[$miss,$retry,$found,$reply,$sent]),'not_found'),'Final Not found allows next search');
$reopen=test_timeline_event(17,'reopened');
expect_timeline(case_search_handoff_state($edited,2,[$reopen,$miss,$retry,$found,$reply,$sent])['label']==='Request not yet sent','Reopen does not revive an older response as current');
$withdrawal=test_timeline_event(18,'partner_handoff_revoked',['search_step'=>2,'reason'=>'outcome_changed']);
$updated=array_replace($edited,['stage'=>'search_3','search_2_status'=>'not_found','search_2_at'=>'2026-12-08 12:00:00','partner_status'=>'not_required']);
$state=case_search_handoff_state($updated,2,[$withdrawal,$reply,$sent]);
expect_timeline($state['key']==='not_found'&&$state['label']==='Not found'&&$state['withdrawn'],'Advancing after withdrawing a partner search displays the final not-found outcome');
$closed=array_replace($updated,['stage'=>'closed','resolution'=>'complete','search_2_status'=>'complete']);
$state=case_search_handoff_state($closed,2,[$withdrawal,$reply,$sent]);
expect_timeline($state['key']==='complete'&&$state['label']==='Found'&&$state['withdrawn']&&$state['closed'],'Closing after withdrawing a partner search displays the final found outcome');
$legacy=array_replace($in,['stage'=>'search_3','partner_status'=>'requested']);
expect_timeline(case_search_request_step($legacy)===2,'Legacy waiting request stays on its original search');
$legacy['partner_status']='not_required';
expect_timeline(case_search_request_step($legacy)===3,'A settled legacy request does not block the next step');
echo "Search timeline tests passed.\n";

$a=test_timeline_event(14,'partner_handoff_sent',['search_step'=>2,'mailbox'=>'ACTUAL@example.invalid']);
$b=test_timeline_event(13,'partner_handoff_sent',['search_step'=>1,'mailbox'=>'other@example.invalid']);
expect_timeline(case_search_withdrawal_mailboxes($edited,2,[])===[],'An unsent draft does not email anyone');
expect_timeline(case_search_withdrawal_mailboxes($edited,2,[$a,$b])===['actual@example.invalid'],'Withdrawals go only to mailboxes sent this step');
expect_timeline(case_search_withdrawal_mailboxes($edited,2,[test_timeline_event(15,'reopened'),$a])===[],'Old lifecycle recipients are not contacted');
