<?php
declare(strict_types=1);

function case_search_step_status(array $case,int $step): string {
    return (string)($case["search_{$step}_status"]??'') ?: (!empty($case["search_{$step}_at"])?'not_found':'');
}

function case_search_current(array $case): int {
    return preg_match('/^search_([1-4])$/D',(string)($case['stage']??''),$matches)?(int)$matches[1]:0;
}

/** The case owns the contact settings. An individual sent link owns its step. */
function case_search_request_step(array $case): int {
    $current=case_search_current($case);
    if($current&&case_search_step_status($case,$current)==='partner_requested')return $current;
    if(in_array($case['partner_status']??'',['pending','requested','under_review','in_progress','complete','not_found'],true))
        for($step=4;$step>=1;$step--)if(case_search_step_status($case,$step)==='partner_requested')return $step;
    return $current;
}

function case_search_legacy_step(array $case): int {
    for($n=4;$n>=1;$n--)if(case_search_step_status($case,$n)==='partner_requested')return $n;
    $step=case_search_request_step($case);
    if($step)return $step;
    for($n=4;$n>=1;$n--)if(case_search_step_status($case,$n)!=='')return $n;
    return 1;
}

function case_search_details(array $event): array {
    $details=json_decode((string)($event['detail_json']??''),true);
    return is_array($details)?$details:[];
}

function case_search_status_tone(string $status): string {
    return match($status){
        'requested'=>'awaiting',
        'under_review'=>'under-review',
        'in_progress'=>'searching',
        'not_found'=>'not-found',
        'complete'=>'found',
        default=>'',
    };
}

/** Never move explicitly scoped events to a different step. Older data keeps its case-level fallback. */
function case_search_handoff_events(array $events,int $step,int $legacyStep): array {
    return array_values(array_filter($events,static function(array $event)use($step,$legacyStep):bool{
        $type=$event['event_type']??'';
        if(!in_array($type,['partner_handoff_sent','partner_handoff_verified','partner_handoff_result','partner_handoff_delivery','partner_handoff_revoked'],true))return false;
        $assigned=(int)(case_search_details($event)['search_step']??0);
        return ($assigned?:$legacyStep)===$step;
    }));
}

function case_search_handoff_state(array $case,int $step,array $events,array $active=[],?int $legacyStep=null,bool $checkedLinks=false): array {
    $legacyStep??=case_search_legacy_step($case);
    $entries=case_search_handoff_events($events,$step,$legacyStep);
    $latestResult=null;$latestSent=null;$latestStatusEvent=null;$latestActivityEvent=null;$revoked=false;$withdrawn=false;$newRequest=false;
    foreach($entries as $entry){
        if($latestActivityEvent===null&&in_array($entry['event_type'],['partner_handoff_sent','partner_handoff_verified','partner_handoff_result','partner_handoff_revoked'],true))$latestActivityEvent=$entry;
        if($entry['event_type']==='partner_handoff_revoked')continue;
        if($entry['event_type']==='partner_handoff_sent'&&$latestSent===null)$latestSent=$entry;
        if($latestResult===null&&$entry['event_type']==='partner_handoff_result')$latestResult=$entry;
        if($latestStatusEvent===null&&in_array($entry['event_type'],['partner_handoff_sent','partner_handoff_verified','partner_handoff_result'],true))$latestStatusEvent=$entry;
    }
    // A draft on a reopened case must not revive previously fulfilled requests.
    if(($case['stage']??'')!=='closed'){
        foreach($events as $entry){
            if(in_array($entry['event_type']??'',['created','reopened'],true)){
                $lifecycleId=(int)($entry['id']??0);
                $newRequest=$lifecycleId>max((int)($latestSent['id']??0),(int)($latestResult['id']??0));
                break;
            }
        }
    }
    $result=(string)(case_search_details($latestResult??[])['status']??'');
    $caseStatus=($step===$legacyStep&&!$newRequest)?(string)($case['partner_status']??''):'';
    if(($latestActivityEvent['event_type']??'')==='partner_handoff_revoked'){
        $revoked=true;
        $withdrawn=in_array((case_search_details($latestActivityEvent)['reason']??''),['outcome_changed','owner_withdrew'],true);
    }
    // Legacy mail-only or manually recorded state may not have a scoped event.
    $latestEventType=(string)($latestStatusEvent['event_type']??'');
    $key=$newRequest?'':match($latestEventType){
        'partner_handoff_result'=>$result,
        'partner_handoff_verified'=>'under_review',
        'partner_handoff_sent'=>'requested',
        default=>$caseStatus,
    };
    $recordedOutcome=case_search_step_status($case,$step);
    $outcomeChanged=$withdrawn&&in_array($recordedOutcome,['complete','not_found'],true);
    $finalReport=null;
    if($outcomeChanged){
        foreach($events as $event){
            if(($event['event_type']??'')!=='search_'.$step)continue;
            $details=case_search_details($event);
            $finalReport=[
                'note'=>trim((string)($details['note']??'')),
                'name'=>trim((string)($event['display_name']??''))?:'Case team',
                'created_at'=>(string)($event['created_at']??''),
            ];
            break;
        }
    }
    if(!$newRequest&&$withdrawn)$key=$outcomeChanged?$recordedOutcome:'withdrawn';
    $hasRequest=case_search_step_status($case,$step)==='partner_requested'||$entries||in_array($key,['requested','under_review','in_progress','complete','not_found'],true)||$active;
    $closed=($case['stage']??'')==='closed';
    [$label,$next]=match($key){
        'in_progress'=>['Searching','Wait for their final report.'],
        'complete'=>['Found · Ready to verify','Verify the item and its check-in in Alma, then record Item found.'],
        'not_found'=>['Not found',$step===4?'Review the report, then record the final outcome.':'Review where they looked, then record Not found to continue.'],
        'requested'=>['Request Sent · Awaiting Response','Awaiting Initial Review'],
        'under_review'=>['Request Under Review','The partner verified their email and can report search updates.'],
        'withdrawn'=>['Request withdrawn','The request was withdrawn. No further action is needed from the partner team.'],
        default=>['Request not yet sent','Review and send the search request when ready.'],
    };
    if($outcomeChanged){
        $label=$key==='complete'?'Found':'Not found';
        $next=$closed
            ?'Partner search request withdrawn. This case is closed and response links are no longer active.'
            :'Partner search request withdrawn. The partner team has been told no further action is required.';
    }
    if(!$closed&&in_array($key,['requested','under_review','in_progress'],true)&&$checkedLinks&&!$active&&$latestSent){
        $label=$withdrawn?'Request withdrawn':($revoked?'Response links revoked':'No active response link');
        $next=$withdrawn?'The request was withdrawn. No further action is needed from the partner team.':'Review and resend the request, or record the team’s reply if they sent it another way.';
    }
    return ['key'=>$key,'label'=>$label,'next'=>$next,'visible'=>(bool)$hasRequest,'entries'=>$entries,'withdrawn'=>$withdrawn,'outcome_changed'=>$outcomeChanged,'final_report'=>$finalReport,
        'latest_result'=>$newRequest?null:$latestResult,'latest_sent'=>$newRequest?null:$latestSent,'closed'=>$closed,'revoked'=>$revoked];
}

/** Use actual successful sends on this step, never the current contact list. */
function case_search_withdrawal_mailboxes(array $case,int $step,array $events): array {
    $legacy=case_search_legacy_step($case);
    $recipients=[];
    foreach($events as $event){
        $type=$event['event_type']??'';
        if(in_array($type,['created','reopened'],true))break;
        $detail=case_search_details($event);
        if(((int)($detail['search_step']??0)?:$legacy)!==$step)continue;
        if($type==='partner_handoff_revoked'&&in_array(($detail['reason']??''),['outcome_changed','owner_withdrew'],true))break;
        if($type!=='partner_handoff_sent')continue;
        $mailbox=strtolower(trim((string)($detail['mailbox']??'')));
        if(filter_var($mailbox,FILTER_VALIDATE_EMAIL))$recipients[$mailbox]=$mailbox;
    }
    return array_values($recipients);
}

function case_search_handoff_links(array $links,array $events,int $step,int $legacyStep): array {
    $scopes=[];
    foreach($events as $event){
        if(($event['event_type']??'')!=='partner_handoff_sent')continue;
        $detail=case_search_details($event);
        if(!empty($detail['handoff_id']))$scopes[(int)$detail['handoff_id']]=(int)($detail['search_step']??0);
    }
    return array_values(array_filter($links,static fn(array $link):bool=> (($scopes[(int)$link['id']]??0)?:$legacyStep)===$step));
}

function case_search_outcome_allowed(array $state,string $outcome): bool {
    if(!$state['visible']||$outcome==='partner_requested')return true;
    return match($state['key']){
        'requested','under_review','in_progress'=>false,
        'complete'=>$outcome==='complete',
        'not_found'=>true,
        default=>true,
    };
}

function case_search_events(PDO $pdo,int $id): array {
    $q=$pdo->prepare('SELECT e.*,u.display_name FROM case_events e LEFT JOIN users u ON u.id=e.actor_user_id WHERE e.case_id=? ORDER BY e.id DESC');
    $q->execute([$id]);return $q->fetchAll();
}

/** Pair each reopen event with the immediately preceding case-closing search outcome. */
function case_search_reopened_steps(array $events): array {
    $steps=[];$pendingReopen=null;
    foreach($events as $event){
        if(($event['event_type']??'')==='reopened'){
            $pendingReopen=$event;
            continue;
        }
        if($pendingReopen===null)continue;
        $type=(string)($event['event_type']??'');
        $step=0;
        if($type==='resolution')$step=4;
        elseif(preg_match('/^search_([1-4])$/D',$type,$matches)){
            $candidate=(int)$matches[1];
            $summary=strtolower((string)($event['summary']??''));
            if(str_contains($summary,'item found')||($candidate===4&&str_contains($summary,'item not found')))$step=$candidate;
        }
        if($step>0){
            if(!isset($steps[$step]))$steps[$step]=(string)($pendingReopen['created_at']??'');
            $pendingReopen=null;
        }
    }
    return $steps;
}

function case_search_anchor(int $step): string {
    return $step>=1&&$step<=4?'#search-step-'.$step:'#search-steps';
}

function render_case_search_timeline(array $case,array $states,array $links,string $returnPath,string $settings,int $selected,int $editing,bool $saved,array $events=[]): string {
    $id=(int)$case['id'];
    $base=claims_case_path($id,$returnPath);
    $stage=(string)$case['stage'];
    $current=case_search_current($case);
    $owner=partner_handoff_can_manage($case);
    $scope=case_search_request_step($case);
    $legacy=case_search_legacy_step($case);
    $reopenedSteps=case_search_reopened_steps($events);
    $foundSearchStep=0;
    if($stage==='closed'&&($case['resolution']??'')==='complete'){
        for($n=1;$n<=4;$n++)if(case_search_step_status($case,$n)==='complete'){$foundSearchStep=$n;break;}
    }
    $visibleSearchCount=$foundSearchStep?:4;
    $default=$stage==='resolution'?0:($current?:$legacy);
    if($stage!=='closed'&&$scope&&$scope!==$current&&$states[$scope]['visible']&&in_array($states[$scope]['key'],['requested','under_review','in_progress','complete'],true))$default=$scope;
    $opened=[];
    for($n=1;$n<=4;$n++){
        if($n===$current||case_search_step_status($case,$n)!==''||$states[$n]['visible'])$opened[$n]=true;
    }
    if($stage==='resolution')$opened[0]=true;
    if(!$owner||!isset($opened[$editing])||!case_search_step_status($case,$editing))$editing=0;
    if($foundSearchStep&&$editing>$foundSearchStep)$editing=0;
    if(!isset($opened[$selected]))$selected=$default;
    if($editing)$selected=$editing;
    if($foundSearchStep&&$selected>$foundSearchStep)$selected=$foundSearchStep;
    $html='<section class="case-search-area" id="search-steps" aria-labelledby="case-search-title"><div class="case-search-head"><h2 id="case-search-title">Search steps</h2><strong class="case-search-step-count">'.h($stage==='closed'?'Case closed':($current?'Step '.$current.' of 4':'Final resolution')).'</strong></div><div class="case-search-layout"><nav class="case-search-rail" aria-label="Search timeline"><ol>';
    for($n=1;$n<=$visibleSearchCount;$n++){
        $status=case_search_step_status($case,$n);
        $state=$states[$n];
        $unlocked=isset($opened[$n]);
        $label=match(true){
            $editing===$n=>'Editing',
            $state['visible']&&($status==='partner_requested'||$n===$current)=>$state['label'],
            $status==='complete'=>'Item found',
            $status==='not_found'=>'Not found',
            $n===$current=>'Current step',
            $stage==='closed'=>'Not reached',
            default=>'Locked',
        };
        $stepDateValue=(string)($case["search_{$n}_due_at"]??'');
        $stepDateLabel='Due';
        $partnerSearchStep=$status==='partner_requested'||!empty($state['entries'])||!empty($state['latest_sent'])||!empty($state['latest_result']);
        if(in_array($status,['complete','not_found'],true)&&!empty($case["search_{$n}_at"]??'')){
            $stepDateValue=(string)$case["search_{$n}_at"];$stepDateLabel='Recorded';
        }elseif($status==='partner_requested'){
            if(!empty($state['latest_sent']['created_at'])){$stepDateValue=(string)$state['latest_sent']['created_at'];$stepDateLabel='Sent';}
            elseif(!empty($case["search_{$n}_at"]??'')){$stepDateValue=(string)$case["search_{$n}_at"];$stepDateLabel='Assigned';}
        }
        $stepDateTime=$stepDateValue!==''?app_datetime_timestamp($stepDateValue):null;
        $tone=case_search_status_tone((string)$state['key']);
        $foundResolvedStep=$foundSearchStep===$n;
        $classes=implode(' ',array_filter(['case-rail-step',$tone!==''?'status-'.$tone:'',$unlocked?'':'is-locked',$n===$current?'is-current':'',$selected===$n?'is-selected':'',$editing===$n?'is-editing':'',$foundResolvedStep?'is-found-resolved':'']));
        $html.='<li class="'.h($classes).'">';
        $number=$foundResolvedStep?'<svg viewBox="0 0 24 24" focusable="false"><path d="m5 12 4.5 4.5L19 7"></path></svg>':(string)$n;
        $entry='<span class="case-rail-number" aria-hidden="true">'.$number.'</span><span class="case-rail-label"><strong>Search '.$n.'</strong><small>'.h($label).($n===$current&&$label!=='Current step'?' · Current':'').'</small>';
        if($partnerSearchStep)$entry.='<small class="case-rail-partner-request"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 21h18M5 21V7l7-4 7 4v14M9 21v-5h6v5M8 9h.01M12 9h.01M16 9h.01M8 12h.01M12 12h.01M16 12h.01"></path></svg><span>Partner search request</span></small>';
        if($stepDateTime!==null)$entry.='<small class="case-rail-date"><time datetime="'.h(date('Y-m-d',$stepDateTime)).'">'.h($stepDateLabel.' '.date('m/d/y',$stepDateTime)).'</time></small>';
        if(isset($reopenedSteps[$n])){
            $reopenedAt=app_datetime_timestamp($reopenedSteps[$n]);
            $reopenedLabel='Case reopened'.($reopenedAt!==null?' '.date('m/d/y',$reopenedAt):'');
            $entry.='<small class="case-rail-reopened"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 7v5h-5M4 17v-5h5M5.6 9a7 7 0 0 1 11.8-2L20 12M4 12l2.6 5a7 7 0 0 0 11.8-2"></path></svg><span>'.h($reopenedLabel).'</span></small>';
        }
        $entry.='</span>';
        if($unlocked){
            $url=claims_case_path($id,$returnPath,['search'=>$n]);
            $html.='<a href="'.h($url).'"'.($selected===$n?' aria-current="location"':'').'>'.$entry.'</a>';
        }else $html.='<span class="case-rail-disabled">'.$entry.'</span>';
        $html.='</li>';
    }
    $html.='</ol>';
    if($stage==='resolution')$html.='<a class="case-rail-final" href="'.h($base.'#search-steps').'"'.($selected===0?' aria-current="location"':'').'>Final resolution</a>';
    $html.='</nav><div class="case-search-main">';
    if($selected>=1&&$selected<=4){
        $status=case_search_step_status($case,$selected);$state=$states[$selected];$due=$case["search_{$selected}_due_at"]??null;
        $requestNotSent=$owner&&$selected===$current&&!$editing&&(($state['label']??'')==='Request not yet sent'||empty($state['visible']))&&partner_handoff_available();
        $showEdit=$owner&&$status&&!$editing;
        $requestLabel=match((string)($case['loan_type']??'')){'local'=>'Local','CLS'=>'CLS','P2P'=>'P2P','ILL'=>'ILL',default=>'Partner'};
        $html.='<article class="card case-search-card'.($editing?' is-editing':($selected===$current?' is-current':'')).'" id="search-step-'.$selected.'" aria-labelledby="case-search-step-title"><div class="case-search-card-head"><div><p class="eyebrow">'.h($editing?'Editing':($selected===$current?'Current step':($status?'Saved search':'Search correspondence'))).'</p><h3 id="case-search-step-title">Search '.$selected.($status==='partner_requested'&&!$editing?' / Partner Search Requested':'').'</h3></div>';
        if($requestNotSent||$showEdit){
            $html.='<div class="case-search-card-actions">';
            if($requestNotSent)$html.='<form method="post" action="'.h($base).'" class="case-request-library-form"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'"><input type="hidden" name="handoff_step" value="'.$selected.'"><button name="action" value="partner_handoff_send">'.h($requestLabel.' Search Request').'</button></form>';
            if($showEdit)$html.='<a class="button secondary" href="'.h(claims_case_path($id,$returnPath,['edit_search'=>$selected]).case_search_anchor($selected)).'">Edit'.($selected!==$current||$stage==='closed'?' notes':'').'</a>';
            $html.='</div>';
        }
        $html.='</div>';
        if($due)$html.='<p class="muted">Due '.h(case_date($due,'M j, Y')).'</p>';
        if($editing){
            $html.='<form method="post" action="'.h($base).'" class="case-edit-step"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="edit_search_notes"><input type="hidden" name="search_number" value="'.$selected.'"><label>Search notes<textarea name="search_note" rows="5" maxlength="8000">'.h($case["search_{$selected}_result"]??'').'</textarea></label>'.($selected===$current?'<label>Search due date<input type="date" name="search_due_date" value="'.h($due?substr($due,0,10):'').'"></label>':'').'<p class="muted">Editing notes does not change progress or send email.</p><div class="actions"><button>Save edits</button><a class="button secondary" href="'.h($base.'#search-steps').'">Cancel</a></div></form>';
            if($selected===$current&&$status==='partner_requested'){
                $html.='<form method="post" action="'.h($base).'" class="case-withdraw-partner-form"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="partner_handoff_withdraw"><input type="hidden" name="search_number" value="'.$selected.'"><label>Note to include in partner search correspondence <span class="muted">(optional)</span><textarea name="withdrawal_note" rows="3" maxlength="1000" placeholder="Add a note for the partner search team"></textarea></label><p class="muted">This withdraws the request and revokes its response links. The case stays on Search '.$selected.'. If the request was sent, the partner contacts will be told no further action is needed.</p><button class="danger" type="submit">Withdraw partner search request</button></form>';
            }
        }else{
            $recorded=trim((string)($case["search_{$selected}_result"]??''));
            if($status&&$status!=='partner_requested')$html.='<p><strong>'.h($status==='complete'?'Item found':'Not found').'</strong> · '.h(case_date($case["search_{$selected}_at"]??null)).'</p>';
            if($recorded!=='')$html.='<p class="case-step-note">'.h($recorded).'</p>';
            if($state['visible']){
                $inline=render_partner_handoff_staff($case,$returnPath,$settings,$selected,$state,$links[$selected],$selected===$scope);
                if($inline!=='')$html.=$inline;
                else $html.='<p><strong>'.h($state['label']).'</strong></p>';
            }
            if($selected===$current&&$owner){
                $waiting=$scope&&$states[$scope]['visible']&&in_array($states[$scope]['key'],['requested','under_review','in_progress'],true);
                if($waiting&&$scope!==$selected)$html.='<p class="muted">Search '.$scope.' is waiting for a final report.</p>';
                if(!$waiting)$html.=render_claim_next_action($case,$returnPath,$saved,true,$scope?$states[$scope]:$state);
            }
        }
        $html.='</article>';
    }
    if($stage==='resolution'){
        if(!$scope||!in_array($states[$scope]['key'],['requested','under_review','in_progress'],true))
            $html.=render_claim_next_action($case,$returnPath,$saved,false,$scope?$states[$scope]:[]);
        else $html.='<p class="muted">Record the final resolution after the search team’s final report.</p>';
    }
    elseif($saved&&$owner&&$selected!==$current){
        $next=claims_queue_next_due_id($id,$returnPath);
        if($next)$html.='<p><a href="'.h(claims_case_path($next,$returnPath)).'">Next due case →</a></p>';
    }
    return $html.'</div></div></section>';
}
