<?php
require __DIR__.'/src/bootstrap.php';
require_once __DIR__.'/src/claims-worklist.php';
require_login();
if(time()-(int)($_SESSION['last_activity']??time())>1800){session_destroy();header('Location: login.php?expired=1');exit;}
$_SESSION['last_activity']=time();

$filters=claims_queue_filters($_GET);
$allInstitutions=can_manage_all_submissions();
if(!$allInstitutions) $filters['institution_id']=0;
$showClosed=$filters['show']==='closed';
$institutionId=$filters['institution_id'];
$today=claims_queue_today();
[$condition,$params]=claims_queue_where($filters,$today);
$order=$showClosed?'c.updated_at DESC, c.id DESC':claims_queue_order_by();
$q=db()->prepare('SELECT c.*,i.name institution_name,u.display_name assignee_name FROM claims_cases c JOIN institutions i ON i.id=c.institution_id LEFT JOIN users u ON u.id=c.assigned_to WHERE '.$condition.' ORDER BY '.$order);
$q->execute($params);
$cases=$q->fetchAll();

[$scope,$scopeParams]=claims_queue_scope($institutionId);
$closed=db()->prepare("SELECT COUNT(*) FROM claims_cases c WHERE $scope AND c.stage='closed'");
$closed->execute($scopeParams);
$closedCount=(int)$closed->fetchColumn();
$institutions=[];
if($allInstitutions) $institutions=db()->query('SELECT id,name FROM institutions WHERE active=1 ORDER BY name')->fetchAll();

$returnPath=claims_queue_url($filters);
$openUrl='case.php?'.http_build_query(['return'=>$returnPath],'','&',PHP_QUERY_RFC3986);
$scopeLabel=$allInstitutions?($institutionId?'Filtered institution':'All institutions'):institution_label((string)user()['institution_name']);
$views=['all'=>'All active','mine'=>'My cases','due'=>'Due now','partner'=>'Waiting on search team','partner-results'=>'Search team results','unassigned'=>'Unassigned'];
render_start('Claims Tracker queue','claims-queue-page');
?>
<link rel="stylesheet" href="assets/claims-worklist.css?v=queue-no-overflow-full-width-20261208">
<div class="page-title">
    <div>
        <p class="eyebrow"><?=h($scopeLabel)?></p>
        <h1>Claims Tracker queue</h1>
        <p class="muted"><?=count($cases)?> <?=($showClosed?'closed':'active')?> <?=count($cases)===1?'case':'cases'?> in this view</p>
    </div>
    <?php if(can_edit()): ?><a class="button" href="<?=h($openUrl)?>">New case</a><?php endif; ?>
</div>
<section class="card claims-worklist-controls" aria-label="Filter claims">
    <div class="claims-worklist-tabs" role="group" aria-label="Case status">
        <a class="button <?=$showClosed?'secondary':''?>" <?=$showClosed?'':'aria-current="page"'?> href="<?=h(claims_queue_url(array_replace($filters,['show'=>'active','view'=>'all'])))?>">Active cases</a>
        <a class="button <?=$showClosed?'':'secondary'?>" <?=$showClosed?'aria-current="page"':''?> href="<?=h(claims_queue_url(array_replace($filters,['show'=>'closed','view'=>'all'])))?>">Closed cases (<?=$closedCount?>)</a>
    </div>
    <?php if(!$showClosed): ?>
        <div class="claims-worklist-shortcuts" role="group" aria-label="Worklist views">
            <?php foreach($views as $view=>$label): ?>
                <a class="button <?=$view===$filters['view']?'':'secondary'?>" <?=$view===$filters['view']?'aria-current="page"':''?> href="<?=h(claims_queue_url(array_replace($filters,['view'=>$view])))?>"><?=h($label)?></a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <form class="claims-worklist-search" method="get" action="index.php" role="search" aria-label="Search claims cases">
        <?php if($showClosed): ?><input type="hidden" name="show" value="closed"><?php endif; ?>
        <?php if($filters['view']!=='all'): ?><input type="hidden" name="view" value="<?=h($filters['view'])?>"><?php endif; ?>
        <label>Find a case
            <input type="search" name="q" maxlength="100" autocomplete="off" placeholder="Case number, barcode, or title" value="<?=h($filters['q'])?>">
        </label>
        <?php if($allInstitutions): ?>
            <label>Institution
                <select name="institution_id">
                    <option value="0">All institutions</option>
                    <?php foreach($institutions as $institution): ?>
                        <option value="<?=(int)$institution['id']?>" <?=$institutionId===(int)$institution['id']?'selected':''?>><?=h(university_display_label((string)$institution['name']))?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>
        <button>Apply</button>
        <?php if($filters['q']!==''): ?><a class="button secondary" href="<?=h(claims_queue_url(array_replace($filters,['q'=>''])))?>">Clear search</a><?php endif; ?>
    </form>
</section>
<section class="card table-wrap">
<table class="claims-queue <?=$showClosed?'claims-queue-closed':''?>">
    <thead><tr>
        <th scope="col">Case / Patron</th>
        <th scope="col">Institution</th>
        <th scope="col">Item</th>
        <th scope="col">Case type</th>
        <th scope="col">Partner institution</th>
        <th scope="col">Overall status</th>
        <th scope="col" <?=$showClosed?'':'aria-sort="ascending"'?>>Next action</th>
        <th scope="col">Assigned</th>
        <th scope="col" <?=$showClosed?'aria-sort="descending"':''?>>Created/Updated</th>
    </tr></thead>
    <tbody>
    <?php foreach($cases as $case):
        $id=(int)$case['id'];
        $createdAt=(string)$case['created_at'];
        $updatedAt=(string)$case['updated_at'];
        $status=$case['stage']==='closed'?(in_array($case['resolution'],['complete','found'],true)?'Complete':'Not found'):ucfirst(str_replace('_',' ',$case['stage']));
        $partnerStatus=(string)($case['partner_status']??'');
        $waitingOnSearchTeam=$case['stage']!=='closed'&&in_array($partnerStatus,['requested','under_review','in_progress'],true);
        $partnerWaitDetail=match($partnerStatus){'requested'=>'Request Sent · Awaiting Response','under_review'=>'Request Under Review','in_progress'=>'Searching',default=>'Waiting for search team'};
        [$label,$urgency,$dueDate]=claims_queue_action($case,$today);
        $caseUrl='case.php?'.http_build_query(['id'=>$id,'return'=>$returnPath],'','&',PHP_QUERY_RFC3986);
        $shareUrl=partner_share_url($id);
        ?>
        <tr>
            <td><div class="case-patron-cell">
                <?php if($shareUrl!==''): ?>
                    <button type="button" class="icon-button case-patron-copy copy-share-link" data-copy-share-link="<?=h($shareUrl)?>" aria-label="Copy permalink for <?=h($case['public_id'])?>" title="Copy permalink"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="8" width="11" height="13" rx="2"></rect><path d="M15 8V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v11a2 2 0 0 0 2 2h4"></path></svg></button>
                <?php endif; ?>
                <div class="case-patron-details"><a href="<?=h($caseUrl)?>"><strong><?=h($case['public_id'])?></strong></a><br><?=h($case['patron_name'])?><small><?=h($case['patron_primary_id'])?></small></div>
            </div></td>
            <td><?=h(institution_label($case['institution_name']))?></td>
            <td><span class="queue-item-title"><?=h($case['item_title'])?></span><small><?=h($case['item_barcode']??'')?></small></td>
            <td><?=case_type_badge($case['loan_type'])?></td>
            <td><?=h($case['loan_type']!=='local'?($case['partner_name']?:'Not specified'):'—')?></td>
            <td><span class="badge"><?=h($status)?></span>
                <?php if($waitingOnSearchTeam): ?><span class="queue-partner-status queue-partner-status-<?=h($partnerStatus)?>" title="Latest partner search status"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 21h18M5 21V7l7-4 7 4v14M9 21v-5h6v5M8 9h.01M12 9h.01M16 9h.01M8 12h.01M12 12h.01M16 12h.01"></path></svg><span><?=h($partnerWaitDetail)?></span></span><?php endif; ?>
            </td>
            <td data-due="<?=h($dueDate)?>" data-queue-priority="<?=$case['stage']==='resolution'&&$dueDate===''?0:($dueDate!==''?1:2)?>">
                <?php if($showClosed): ?>—
                <?php else: ?><a class="claims-next-task <?=$urgency?>" href="<?=h($caseUrl)?>"><?=h($label)?></a><?php endif; ?>
                <?php if($dueDate!==''): ?><small><time datetime="<?=h($dueDate)?>"><?=h(app_format_datetime($dueDate,'M j, Y'))?></time></small><?php endif; ?>
            </td>
            <td><?=h($case['assignee_name']??'Unassigned')?></td>
            <td data-updated="<?=h($updatedAt)?>">Created: <?=h($createdAt?app_format_datetime($createdAt,'m/d/Y'):'—')?><small>Updated: <?=h($updatedAt?app_format_datetime($updatedAt):'—')?></small></td>
        </tr>
    <?php endforeach; ?>
    <?php if(!$cases): ?><tr><td colspan="9" class="empty"><?=($filters['q']!==''||$filters['view']!=='all')?'No cases match these filters.':($showClosed?'No closed cases.':'No active cases. Create one when a claim is received.')?></td></tr><?php endif; ?>
    </tbody>
</table>
</section>
<script src="assets/claims-queue-sort.js?v=claims-worklist-1" defer></script>
<script src="assets/share-link.js?v=permalink-toast-20261204" defer></script>
<?php render_end();
