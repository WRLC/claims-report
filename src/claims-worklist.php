<?php
/** Shared query and navigation for the staff worklist. */

function claims_queue_filters(array $query): array {
    $views=['all','mine','due','partner','partner-results','unassigned'];
    $status=($query['show']??'')==='closed'?'closed':'active';
    $view=is_string($query['view']??null)&&in_array($query['view'],$views,true)?$query['view']:'all';
    if($status==='closed') $view='all';
    $search=is_string($query['q']??null)?mb_substr(trim($query['q']),0,100):'';
    $institutionId=is_scalar($query['institution_id']??null)?max(0,(int)$query['institution_id']):0;
    return ['show'=>$status,'view'=>$view,'q'=>$search,'institution_id'=>$institutionId];
}

function claims_queue_url(array $query=[]): string {
    $filters=claims_queue_filters($query);
    if($filters['show']==='active') unset($filters['show']);
    if($filters['view']==='all') unset($filters['view']);
    if($filters['q']==='') unset($filters['q']);
    if(!$filters['institution_id']) unset($filters['institution_id']);
    return 'index.php'.($filters?'?'.http_build_query($filters,'','&',PHP_QUERY_RFC3986):'');
}

function claims_queue_return_path(mixed $candidate): string {
    if(!is_string($candidate)||strlen($candidate)>2000) return 'index.php';
    $parts=explode('?',$candidate,2);
    if($parts[0]!=='index.php'||str_contains($candidate,'#')) return 'index.php';
    parse_str($parts[1]??'',$query);
    return claims_queue_url($query);
}

function claims_queue_today(): string {
    // Match the application timezone used when assigning search dates in case.php.
    return (new DateTimeImmutable('now'))->format('Y-m-d');
}

function claims_queue_scope(int $institutionId): array {
    if(can_manage_all_submissions()){
        if($institutionId>0) return ['c.institution_id=?',[$institutionId]];
        return ['1=1',[]];
    }
    $institution=(string)(user()['institution_name']??'');
    return ["(c.institution_id=? OR (c.loan_type='CLS' AND LOWER(TRIM(c.partner_name)) IN (LOWER(TRIM(?)),LOWER(TRIM(?)))))",
        [tenant_id(),$institution,institution_label($institution)]];
}

function claims_queue_due_condition(): string {
    return "((c.next_action_at IS NOT NULL AND c.next_action_at < DATE_ADD(?, INTERVAL 1 DAY)) OR (c.stage='resolution' AND c.next_action_at IS NULL))";
}

function claims_queue_where(array $filters,string $today): array {
    [$scope,$params]=claims_queue_scope($filters['institution_id']);
    $condition=$scope.($filters['show']==='closed'?" AND c.stage='closed'":" AND c.stage<>'closed'");
    if($filters['q']!==''){
        // Literal substring lookup, including barcodes containing a percent or underscore.
        $like='%'.strtr($filters['q'],['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
        $condition.=" AND (c.public_id LIKE ? ESCAPE '!' OR c.item_barcode LIKE ? ESCAPE '!' OR c.item_title LIKE ? ESCAPE '!')";
        array_push($params,$like,$like,$like);
    }
    switch($filters['view']){
        case 'mine': $condition.=' AND c.assigned_to=?';$params[]=(int)(user()['id']??0);break;
        case 'due': $condition.=' AND '.claims_queue_due_condition();$params[]=$today;break;
        case 'partner':
            $condition.=" AND c.loan_type<>'local' AND NULLIF(TRIM(c.partner_name),'') IS NOT NULL AND c.partner_status IN ('requested','in_progress')";break;
        case 'partner-results':
            $condition.=" AND c.loan_type<>'local' AND c.partner_status IN ('complete','not_found')";break;
        case 'unassigned': $condition.=' AND c.assigned_to IS NULL';break;
    }
    return [$condition,$params];
}

function claims_queue_order_by(): string {
    return "CASE WHEN c.stage='resolution' AND c.next_action_at IS NULL THEN 0 WHEN c.next_action_at IS NULL THEN 2 ELSE 1 END, c.next_action_at, c.created_at, c.id";
}

function claims_queue_next_due_id(int $excludeId,string $returnPath='index.php'): ?int {
    if(!can_edit()) return null;
    $parts=explode('?',claims_queue_return_path($returnPath),2);
    parse_str($parts[1]??'',$query);
    $filters=claims_queue_filters($query);
    if($filters['show']==='closed') return null;
    $today=claims_queue_today();
    [$condition,$params]=claims_queue_where($filters,$today);
    $condition.=' AND c.id<>? AND '.claims_queue_due_condition();
    $params[]=$excludeId;
    $params[]=$today;
    // A regular staff member may view a partner CLS case but the next-case
    // shortcut should never pull them outside their own institution's tasks.
    if(!can_manage_all_submissions()){$condition.=' AND c.institution_id=?';$params[]=tenant_id();}
    $q=db()->prepare('SELECT c.id FROM claims_cases c WHERE '.$condition.' ORDER BY '.claims_queue_order_by().' LIMIT 1');
    $q->execute($params);
    $caseId=$q->fetchColumn();
    return $caseId===false?null:(int)$caseId;
}

function claims_queue_action(array $case,string $today): array {
    $stage=(string)($case['stage']??'');
    $due=substr((string)($case['next_action_at']??''),0,10);
    if($stage==='closed') return ['—','',''];
    if(($case['loan_type']??'local')!=='local'&&($case['partner_status']??'')==='complete')return ['Partner found · Ready to verify','due-today',$due];
    $action=match($stage){
        'search_1'=>'Search 1','search_2'=>'Search 2','search_3'=>'Search 3','search_4'=>'Search 4',
        'resolution'=>'Final resolution', default=>'Review case',
    };
    if($due==='') return [$stage==='resolution'?'Final resolution ready':$action,$stage==='resolution'?'due-today':'',''];
    $status=$due<$today?'overdue':($due===$today?'due-today':'');
    $label=$action.($status==='overdue'?' overdue':($status==='due-today'?' due today':''));
    return [$label,$status,$due];
}
