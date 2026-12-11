<?php

function claims_case_path(int $id, string $returnPath, array $more=[]): string {
    $params=($id>0?['id'=>$id]:[])+$more+($returnPath==='index.php'?[]:['return'=>$returnPath]);
    return 'case.php'.($params?'?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986):'');
}

function claims_search_locations(bool $includePartnerResults=false): array {
    $locations=[
        'shelf'=>'Shelves and nearby shelving',
        'reshelving'=>'Reshelving carts and return bins',
        'desk'=>'Circulation desk or hold shelf',
        'transit'=>'Transit and delivery area',
    ];
    if($includePartnerResults){
        $locations['partner_not_found']='Item not found at partner location';
        $locations['partner_found']='Item found at partner location - close ticket';
    }
    return $locations;
}

function claims_search_note(string $note, mixed $locations): string {
    if (!is_array($locations)) return $note;
    $selected=array_intersect_key(claims_search_locations(true),array_fill_keys(array_filter($locations,'is_string'),true));
    if (!$selected) return $note;
    return 'Searched: '.implode('; ',array_values($selected)).'.'.($note!==''?"\n".$note:'');
}

function render_claim_next_action(array $case, string $returnPath, bool $saved, bool $embedded=false, array $handoff=[]): string {
    $stage=(string)$case['stage'];
    $owner=empty($case['assigned_to'])?'Unassigned':((int)$case['assigned_to']===(int)user()['id']?'Assigned to you':('Assigned to '.($case['assignee_name']??'another staff member')));
    [$label,$tone,$date]=claims_queue_action($case,claims_queue_today());
    $search=preg_match('/^search_([1-4])$/',$stage,$m)?(int)$m[1]:0;
    $isResolution=$stage==='resolution';
    $title=$stage==='closed'?'Case closed':($search?'Record Search '.$search:($isResolution?'Record final resolution':'Review next step'));
    $closedTone=$stage==='closed'?match((string)($case['resolution']??'')){'complete'=>'case-closed-found','not_found'=>'case-closed-not-found',default=>''}:'';
    $html='<section class="'.($embedded?'case-search-inline-action ':'card ').'claim-next-action'.($stage==='closed'?' case-closed'.($closedTone!==''?' '.$closedTone:''):'').'" aria-labelledby="claim-next-title">';
    if($stage==='closed'){
        $html.='<div class="claim-next-heading"><div><h2 id="claim-next-title">Case closed</h2></div><p class="muted">'.h($owner).'</p></div>';
    }else{
        $html.='<div class="claim-next-heading"><div><p class="eyebrow">'.($saved?'Search saved':'Next action').'</p></div>';
        if($embedded&&$search){
            $html.='<aside class="claim-next-info-card"><div><strong id="claim-next-title">'.h($title).'</strong><span>'.h($owner).'</span>'.($date?'<span>Due '.h(app_format_datetime($date,'M j, Y')).'</span>':'').'</div></aside>';
        }else{
            $html.='<div><'.($embedded?'h4':'h2').' id="claim-next-title">'.h($title).'</'.($embedded?'h4':'h2').'><p class="muted">'.h($owner).'</p></div>';
            $html.='<span class="badge">'.h($label).'</span>';
        }
        $html.='</div>';
    }
    if($stage==='closed'){
        $resolution=match((string)($case['resolution']??'')){'complete'=>'Item found','not_found'=>'Item not found',default=>'Case closed'};
        $closedAt=trim((string)($case['closed_at']??''));$closedTime=$closedAt!==''?app_format_datetime($closedAt):'Date unavailable';
        $resolutionNote=trim((string)($case['resolution_note']??''));
        $html.='<div class="closed-case-meta"><p><strong>Final resolution:</strong> '.h($resolution).'</p><p><strong>Closed:</strong> '.h($closedTime).'</p>'
            .($resolutionNote!==''?'<div class="closed-resolution-note"><strong>Resolution notes</strong><p class="case-step-note">'.h($resolutionNote).'</p></div>':'').'</div>';
    }
    if($date&&$stage!=='closed'&&!($embedded&&$search))$html.='<p class="muted">Due '.h(app_format_datetime($date,'M j, Y')).'</p>';
    if(partner_handoff_can_manage($case)&&($search||$isResolution)){
        $html.='<form method="post" action="'.h(claims_case_path((int)$case['id'],$returnPath)).'" class="claim-quick-search"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'"><input type="hidden" name="search_number" value="'.($search?:4).'"><input type="hidden" name="quick_search" value="1"><label>Search outcome<select name="search_status" required><option value="">Select an outcome</option>'.(($handoff['key']??'')!=='complete'?'<option value="not_found">'.($isResolution||$search===4?'Not found — close case':'Not found — continue searching').'</option>':'').'<option value="complete">Item found</option>'.'</select></label>';
        if(!$isResolution&&$search){
            $dueValue=trim((string)($case["search_{$search}_due_at"]??''));
            $html.='<div class="claim-search-due"><label>Search '.$search.' due date<input type="date" name="search_due_date" value="'.h($dueValue!==''?substr($dueValue,0,10):'').'" required></label><button class="secondary" name="action" value="update_search_due_date" formnovalidate>Save due date</button></div>';
        }
        if(!$isResolution){
            $html.='<fieldset class="claim-search-locations"><legend>Places checked <span class="muted">(optional)</span></legend>';
            $partnerSearchConducted=in_array(($handoff['key']??''),['not_found','complete'],true);
            foreach(claims_search_locations($partnerSearchConducted) as $value=>$name)$html.='<label class="checkbox-label"><input type="checkbox" name="search_locations[]" value="'.h($value).'"> '.h($name).'</label>';
            $html.='</fieldset>';
        }
        $note=$isResolution?(string)($case['resolution_note']??''):(string)($case["search_{$search}_result"]??'');
        $html.='<label>'.($isResolution?'Resolution notes':'Search notes').' (optional)<textarea name="search_note" rows="2" maxlength="8000">'.h($note).'</textarea></label><div class="actions"><button name="action" value="save_search">'.($isResolution?'Save resolution':'Save Search '.$search).'</button></div></form>';
    }
    $reopenForm='';
    if($stage==='closed'&&partner_handoff_can_manage($case))$reopenForm='<form method="post" action="'.h(claims_case_path((int)$case['id'],$returnPath)).'"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'"><button class="reopen-case-button" name="action" value="reopen">Reopen case</button></form>';
    if($saved&&can_edit()){
        $next=claims_queue_next_due_id((int)$case['id'],$returnPath);
        $html.='<div class="claim-post-save">'.($next?'<a class="button secondary" href="'.h(claims_case_path($next,$returnPath)).'">Next due case →</a>':'<p class="muted">No other due cases in this view.</p>').'<a href="'.h($returnPath).'">Back to queue</a>'.$reopenForm.'</div>';
    }elseif($reopenForm!==''){
        $html.='<div class="claim-closed-actions">'.$reopenForm.'</div>';
    }
    return $html.'</section>';
}
