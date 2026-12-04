<?php
require __DIR__.'/src/bootstrap.php';
require_login();
if(time()-(int)($_SESSION['last_activity']??time())>1800){session_destroy();header('Location: login.php?expired=1');exit;}
$_SESSION['last_activity']=time();

$showClosed=($_GET['show']??'')==='closed';
$allInstitutions=can_manage_all_submissions();
$institutionFilter=$allInstitutions?(int)($_GET['institution_id']??0):0;
$condition=$showClosed?"c.stage='closed'":"c.stage<>'closed'";
$params=[];
if($allInstitutions){if($institutionFilter>0){$condition.=' AND c.institution_id=?';$params[]=$institutionFilter;}}
else{$condition.=' AND (c.institution_id=? OR (c.loan_type=\'CLS\' AND LOWER(TRIM(c.partner_name)) IN (LOWER(TRIM(?)),LOWER(TRIM(?)))))';array_push($params,tenant_id(),(string)user()['institution_name'],institution_label((string)user()['institution_name']));}
$q=db()->prepare("SELECT c.*,i.name institution_name,u.display_name assignee_name FROM claims_cases c JOIN institutions i ON i.id=c.institution_id LEFT JOIN users u ON u.id=c.assigned_to WHERE $condition ORDER BY c.created_at DESC");
$q->execute($params);$cases=$q->fetchAll();
$closedSql="SELECT COUNT(*) FROM claims_cases WHERE stage='closed'";$closedParams=[];
if($allInstitutions){if($institutionFilter>0){$closedSql.=' AND institution_id=?';$closedParams[]=$institutionFilter;}}
else{$closedSql.=' AND (institution_id=? OR (loan_type=\'CLS\' AND LOWER(TRIM(partner_name)) IN (LOWER(TRIM(?)),LOWER(TRIM(?)))))';array_push($closedParams,tenant_id(),(string)user()['institution_name'],institution_label((string)user()['institution_name']));}
$closed=db()->prepare($closedSql);$closed->execute($closedParams);$closedCount=(int)$closed->fetchColumn();
$institutions=[];
if($allInstitutions){$institutions=db()->query('SELECT id,name FROM institutions WHERE active=1 ORDER BY name')->fetchAll();}
render_start('Claims Tracker queue');
$scope=$allInstitutions?($institutionFilter?'Filtered institution':'All institutions'):institution_label((string)user()['institution_name']);
echo '<div class="page-title"><div><p class="eyebrow">'.h($scope).'</p><h1>Claims Tracker queue</h1><p class="muted">'.($showClosed?$closedCount.' closed':count($cases).' active').' · '.$closedCount.' closed</p></div>'.(can_edit()?'<a class="button" href="case.php" style="color:#fff !important">New case</a>':'').'</div>';
if($allInstitutions){echo '<form class="queue-filter" method="get"><input type="hidden" name="show" value="'.($showClosed?'closed':'active').'"><label>Institution<select name="institution_id" onchange="this.form.submit()"><option value="0">All institutions</option>';foreach($institutions as $institution)echo '<option value="'.(int)$institution['id'].'" '.($institutionFilter===(int)$institution['id']?'selected':'').'>'.h(institution_label((string)$institution['name'])).'</option>';echo '</select></label></form>';}
echo '<p class="queue-filter"><a class="button '.(!$showClosed?'':'secondary'). '" href="index.php'.($allInstitutions&&$institutionFilter?'?institution_id='.$institutionFilter:'').'">Active cases</a> <a class="button '.($showClosed?'':'secondary').'" href="index.php?show=closed'.($allInstitutions&&$institutionFilter?'&institution_id='.$institutionFilter:'').'">Closed cases ('.$closedCount.')</a></p>';
echo '<section class="card table-wrap"><table class="claims-queue"><thead><tr><th>Case / Patron</th><th>Institution</th><th>Item</th><th>Case type</th><th>Partner institution</th><th>Overall status</th><th>Next action</th><th>Assigned</th><th>Created/Updated</th></tr></thead><tbody>';
foreach($cases as $c){$status=$c['stage']==='closed'?($c['resolution']==='complete'?'Complete':'Not found'):str_replace('_',' ',$c['stage']);$isPartner=$c['loan_type']!=='local';$createdAt=(string)$c['created_at'];$updatedAt=(string)$c['updated_at'];$shareUrl=partner_share_url((int)$c['id']);echo '<tr><td><div class="case-patron-cell">'.($shareUrl!==''?'<button type="button" class="icon-button case-patron-copy copy-share-link" data-copy-share-link="'.h($shareUrl).'" aria-label="Copy permalink for '.h($c['public_id']).'" title="Copy permalink"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="8" width="11" height="13" rx="2"></rect><path d="M15 8V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v11a2 2 0 0 0 2 2h4"></path></svg></button>':'').'<div class="case-patron-details"><a href="case.php?id='.(int)$c['id'].'"><strong>'.h($c['public_id']).'</strong></a><br>'.h($c['patron_name']).'<small>'.h($c['patron_primary_id']).'</small></div></div></td><td>'.h(institution_label((string)$c['institution_name'])).'</td><td>'.h($c['item_title']).'<small>'.h($c['item_barcode']??'').'</small></td><td>'.case_type_badge((string)$c['loan_type']).'</td><td>'.h($isPartner?($c['partner_name']?:'Not specified'):'—').'</td><td><span class="badge">'.h($status).'</span></td><td>'.h($c['next_action_at']?date('M j, Y',strtotime($c['next_action_at'])):'—').'</td><td>'.h($c['assignee_name']??'Unassigned').'</td><td data-created="'.h($createdAt).'" data-updated="'.h($updatedAt).'">Created: '.h($createdAt?date('m/d/Y',strtotime($createdAt)):'—').'<small>Updated: '.h($updatedAt?date('M j, Y g:i a',strtotime($updatedAt)):'—').'</small></td></tr>';}
if(!$cases)echo '<tr><td colspan="9" class="empty">'.($showClosed?'No closed cases.':'No active cases. Create one when a claim is received.').'</td></tr>';
echo '</tbody></table></section>';
echo '<script src="assets/claims-queue-sort.js?v=claims-queue-sort-20261118" defer></script>';
echo '<script src="assets/share-link.js?v=permalink-toast-20261204" defer></script>';
render_end();
