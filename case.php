<?php
require __DIR__.'/src/bootstrap.php';
require_once __DIR__.'/src/claims-worklist.php';
require_once __DIR__.'/src/claim-next-action.php';
require_once __DIR__.'/src/alma-search-hint.php';
require_once __DIR__.'/src/claim-action-preview.php';
require_once __DIR__.'/src/partner-handoff.php';
require_once __DIR__.'/src/claim-duplicates.php';

$queueReturn=claims_queue_return_path($_GET['return']??null);

function case_date(?string $value, string $format='M j, Y g:i a'): string {
    if (!$value) return '—';
    return app_format_datetime($value,$format);
}
function search_status(array $case,int $number): string {
    return case_search_step_status($case,$number);
}
function search_label(string $status): string {
    return match($status){'complete'=>'Complete','not_found'=>'Not found','partner_requested'=>'Partner Search Requested',default=>'Pending'};
}

$partnerToken=trim((string)($_GET['partner']??''));$shareToken=trim((string)($_GET['share']??''));$shareId=0;$shareSignature='';
if(preg_match('/^(\d+)\.([a-f0-9]{64})$/',$shareToken,$shareMatch)){$shareId=(int)$shareMatch[1];$shareSignature=$shareMatch[2];}
$shareValid=$shareId>0&&strlen(envv('APP_KEY',''))>=32&&hash_equals(hash_hmac('sha256','partner-view:'.$shareId,envv('APP_KEY','')),$shareSignature);
if($partnerToken!==''||$shareToken!==''){
    if($shareValid){$q=db()->prepare("SELECT c.*,i.name institution_name,i.slug institution_slug,i.timezone institution_timezone,u.display_name assignee_name,u.email assignee_email,ai.name assignee_institution FROM claims_cases c JOIN institutions i ON i.id=c.institution_id LEFT JOIN users u ON u.id=c.assigned_to LEFT JOIN institutions ai ON ai.id=u.institution_id WHERE c.id=? LIMIT 1");$q->execute([$shareId]);}
    else{$q=db()->prepare("SELECT c.*,i.name institution_name,i.slug institution_slug,i.timezone institution_timezone,u.display_name assignee_name,u.email assignee_email,ai.name assignee_institution FROM claims_cases c JOIN institutions i ON i.id=c.institution_id LEFT JOIN users u ON u.id=c.assigned_to LEFT JOIN institutions ai ON ai.id=u.institution_id WHERE c.partner_token_hash=? AND c.stage<>'closed' AND (c.partner_token_expires_at IS NULL OR c.partner_token_expires_at>UTC_TIMESTAMP()) LIMIT 1");$q->execute([hash('sha256',$partnerToken)]);}
    $c=$q->fetch();
    if(!$c){http_response_code(404);exit('Partner link is invalid or expired.');}
    app_set_timezone($c['institution_timezone']??null);
    $currentStatus=str_starts_with((string)$c['stage'],'search_')?'Search '.substr((string)$c['stage'],7).' of 4':(($c['resolution']??'')==='complete'?'Item found':(($c['resolution']??'')==='not_found'?'Item not found':ucfirst(str_replace('_',' ',(string)($c['stage']??'In progress')))));
    $waitingMessage=match((string)($c['partner_status']??'')){
        'requested'=>'Request Sent · Awaiting Response. The case owner is waiting for your team’s update.',
        'under_review'=>'Request Under Review. Your work email is verified, and you can report a search update from the request link.',
        'in_progress'=>'The case owner is waiting for the partner search team’s final result.',
        'complete'=>'A partner result has been received and is waiting for the case owner to verify.',
        'not_found'=>'A partner search result has been received and is waiting for the case owner to review.',
        default=>'No partner response is currently pending.',
    };
    $waitingTone=match((string)($c['partner_status']??'')){'requested'=>'waiting','under_review'=>'under-review','in_progress'=>'waiting','complete','not_found'=>'received',default=>'idle'};
    if($c['stage']==='closed'){$waitingMessage='This case is closed; partner response links are no longer active.';$waitingTone='closed';}
    $replyDueAt=partner_handoff_reply_due_at((int)$c['id'],(string)($c['partner_status']??''));
    $q=db()->prepare("SELECT event_type,summary,detail_json,created_at FROM case_events WHERE case_id=? AND event_type IN ('partner_handoff_sent','partner_handoff_result','partner_handoff_delivery','partner_handoff_revoked') ORDER BY id ASC");$q->execute([(int)$c['id']]);$publicCorrespondence=[];
    foreach($q->fetchAll() as $entry){
        $details=json_decode((string)($entry['detail_json']??''),true);$details=is_array($details)?$details:[];
        if($entry['event_type']==='partner_handoff_sent')$summary='Search request sent';
        elseif($entry['event_type']==='partner_handoff_result')$summary='Partner search team reported '.(partner_handoff_choices()[(string)($details['status']??'')]??'an update');
        elseif($entry['event_type']==='partner_handoff_revoked')$summary=($details['reason']??'')==='owner_withdrew'||($details['reason']??'')==='outcome_changed'?'Partner search request withdrawn':'Partner response links revoked';
        else $summary=(string)$entry['summary'];
        $isPartnerReply=$entry['event_type']==='partner_handoff_result'&&($details['source']??'')!=='staff';
        $sender=$isPartnerReply?'Partner search team':(($details['source']??'')==='staff'?'Staff: '.trim((string)($details['display_name']??'Case team')):'Case team');
        $tone=$isPartnerReply?case_search_status_tone((string)($details['status']??'')):'';
        $publicCorrespondence[]=['time'=>(string)$entry['created_at'],'summary'=>$summary,'note'=>trim((string)($details['note']??'')),'direction'=>$isPartnerReply?'partner':'case','sender'=>$sender,'tone'=>$tone];
    }
    $q=db()->prepare("SELECT template_key,status,created_at FROM notification_log WHERE case_id=? AND channel='email' AND template_key LIKE 'partner_%' ORDER BY id ASC");$q->execute([(int)$c['id']]);
    foreach($q->fetchAll() as $entry){
        $template=(string)$entry['template_key'];
        $summary=match($template){'partner_case_closed'=>'Case closure thank-you email','partner_search_by_reply'=>'Search request email','partner_update'=>'Partner case update email',default=>'Partner email'};
        if($entry['status']!=='sent')$summary.=' was not sent';
        else $summary.=' sent';
        $publicCorrespondence[]=['time'=>(string)$entry['created_at'],'summary'=>$summary,'note'=>'','direction'=>'case','sender'=>'Case team'];
    }
    usort($publicCorrespondence,static fn(array $a,array $b):int=>strcmp($b['time'],$a['time']));
    $statusUrl='case-live-item-status.php?'.($shareValid?'share='.rawurlencode($shareId.'.'.$shareSignature):'partner='.rawurlencode($partnerToken));$statusUrlJson=json_encode($statusUrl,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT);
    $publicCallNumber=partner_handoff_item_call_number($c);
    render_start('Partner search');
    echo '<section class="card public-case-tracking"><div class="public-handoff-heading"><div><p class="eyebrow">Shared case record · '.h(institution_label((string)$c['institution_name'])).'</p><p class="public-case-reference">Case reference · '.h($c['public_id']).'</p></div><span class="public-secure-label">Read-only permalink</span></div>';
    echo '<div class="public-handoff-overview"><section class="public-item-summary"><p class="eyebrow">Item details</p><h1>'.h($c['item_title']).'</h1>';
    if(trim((string)($c['item_author']??''))!=='')echo '<p class="public-item-author">'.h($c['item_author']).'</p>';
    echo '<dl class="public-item-facts"><div><dt>Item barcode</dt><dd>'.h($c['item_barcode']?:'Not provided').'</dd></div><div><dt>Call number</dt><dd>'.h($publicCallNumber!==''?$publicCallNumber:'Not available from Alma').'</dd></div><div><dt>Case type</dt><dd>'.h(case_type_label((string)$c['loan_type'])).'</dd></div></dl></section>';
    echo '<section class="public-case-status"><div class="public-status-heading"><div><p class="eyebrow">Current case status</p><span class="badge public-current-status">'.h($currentStatus).'</span></div><span class="public-updated">Updated '.h(case_date((string)($c['updated_at']??''))).'</span></div><p class="public-waiting-status public-status-'.h($waitingTone).'">'.h($waitingMessage).'</p>';
    if($replyDueAt!==null)echo '<p class="public-reply-due"><strong>Partner reply due by</strong><span>'.h((new DateTimeImmutable('@'.$replyDueAt))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('M j, Y g:i a')).'</span></p>';
    echo '<p id="public-alma-item-status" class="patron-item-status-row muted" role="status"><span class="alma-status-dot unknown" aria-hidden="true"></span>Live Alma item check · Checking status…</p></section></div>';
    echo '<div class="public-case-lower"><section class="public-owner-panel"><div><p class="eyebrow">Assigned case owner</p><p class="public-owner-intro">Contact this person with questions about the case.</p></div>';
    if(!empty($c['assignee_name'])){
        echo '<div class="public-owner-contact"><p class="public-owner-name"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"></circle><path d="M4 21v-2a8 8 0 0 1 16 0v2"></path></svg><strong>'.h($c['assignee_name']).'</strong></p>';
        if(!empty($c['assignee_email']))echo '<p class="public-owner-email"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"></rect><path d="m3 7 9 6 9-6"></path></svg><a href="mailto:'.h($c['assignee_email']).'">'.h($c['assignee_email']).'</a></p>';
        if(!empty($c['assignee_institution']))echo '<p class="public-owner-institution"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 21h18M5 21V7l7-4 7 4v14M9 10h1m4 0h1m-6 4h1m4 0h1m-5 7v-4h2v4"></path></svg><span>'.h(institution_label((string)$c['assignee_institution'])).'</span></p>';
        echo '</div>';
    }
    else echo '<p>No case owner is currently assigned.</p>';
    echo '</section><aside class="public-readonly-note"><span class="public-readonly-icon" aria-hidden="true">i</span><p><strong>Tracking only</strong><span>To report a search result, use the <b>Report search progress or result</b> link in the search request email, or contact the case owner.</span></p></aside></div></section>';
    echo '<script>(()=>{const line=document.getElementById("public-alma-item-status");const url='.$statusUrlJson.';const render=(state,label)=>{const normalized=String(state||"unknown").replace(/_/g,"-");line.classList.remove("muted","checked-in","checked-out","checked-out-other-patron","missing","not-confirmed");line.replaceChildren();const dot=document.createElement("span");dot.className="alma-status-dot "+normalized;dot.setAttribute("aria-hidden","true");line.append(dot,document.createTextNode("Live Alma item check · "+label));if(["checked-in","checked-out","checked-out-other-patron","missing","not-confirmed"].includes(normalized))line.classList.add(normalized);else line.classList.add("muted");};fetch(url,{credentials:"omit",headers:{Accept:"application/json"}}).then(async response=>{const result=await response.json();if(!response.ok||!result.ok)throw new Error(result.error||"Unable to check the item in Alma.");return result.data;}).then(status=>render(status.state,status.label||status.message||"Status unavailable")).catch(error=>render("unknown",error.message||"Unable to verify item status."));})();</script>';
    echo '<details class="card public-correspondence"><summary>Correspondence history ('.count($publicCorrespondence).')</summary>';
    if(!$publicCorrespondence)echo '<p class="muted">No partner correspondence has been recorded.</p>';
    else{echo '<ol class="correspondence-thread">';foreach($publicCorrespondence as $entry){$direction=(string)$entry['direction'];$avatar=$direction==='partner'?'<path d="M3 21h18M5 21V6l7-4 7 4v15M9 10h.01M15 10h.01M9 14h.01M15 14h.01"/>':'<circle cx="12" cy="8" r="3.5"/><path d="M5 21v-1.5a7 7 0 0 1 14 0V21"/>';echo '<li class="correspondence-message is-'.h($direction).(!empty($entry['tone'])?' status-'.h($entry['tone']):'').'"><span class="correspondence-avatar'.($direction==='case'?' is-case':' is-partner').'" aria-hidden="true"><svg viewBox="0 0 24 24">'.$avatar.'</svg></span><div class="correspondence-message-bubble"><div class="correspondence-message-meta"><strong>'.h($entry['sender']).'</strong><time>'.h(case_date($entry['time'])).'</time></div><p class="correspondence-message-title">'.h($entry['summary']).'</p>';if($entry['note']!=='')echo '<p class="correspondence-message-note">'.nl2br(h($entry['note'])).'</p>';echo '</div></li>';}echo '</ol>';}
    echo '</details>';
render_end();exit;
}

require_login();
$id=(int)($_GET['id']??0);$case=$id?case_by_id($id):null;
if($id&&!$case){http_response_code(404);exit('Case not found.');}
if($case&&!can_edit()){http_response_code(403);exit('Access denied.');}

$message='';$patronFound=false;$patronNotes=[];$patronMember='';$patronInstitutionName='';$loans=[];$openCaseByBarcode=[];$selectedItem=false;$loanClassification=null;$progressiveLookup=false;$editSearch=(int)($_GET['edit_search']??0);$selectedInstitutionId=can_manage_all_submissions()?(int)($_POST['institution_id']??tenant_id()):tenant_id();

function populate_patron(string $patronId,bool $homeOnly=false,string $member=''): array {
    $homeMember=$member!==''?$member:(string)user()['institution_slug'];
    $r=$homeOnly?alma_request($homeMember,'/users/'.rawurlencode($patronId).'?user_id_type=all_unique&view=full&expand=none'):alma_lookup_user($homeMember,$patronId);
    if(!$r['ok']) return [null,$r['error']];
    $p=$r['data'];if($homeOnly)$p['_alma_member']=$homeMember;return [apply_patron_record($p,$patronId),''];
}
function apply_patron_record(array $p,string $patronId): array {
    $fullName=$p['full_name']??trim((string)($p['first_name']??'').' '.(string)($p['last_name']??''));$_POST['patron_name']=trim((string)$fullName);$_POST['patron_email']=alma_patron_email($p);
    $_POST['patron_primary_id']=$p['primary_id']??$patronId;return $p;
}
function alma_user_notes(array $patron,string $patronId): array {
    $notes=$patron['user_note']??$patron['user_notes']['user_note']??[];
    if(!is_array($notes))return [];
    if(isset($notes['note_text']))$notes=[$notes];
    $out=[];
    foreach($notes as $note){
        if(!is_array($note))continue;
        $text=trim((string)($note['note_text']??''));if($text==='')continue;
        $type=$note['note_type']??'';if(is_array($type))$type=$type['desc']??$type['value']??'';
        $out[]=['text'=>$text,'type'=>trim((string)$type),'created_date'=>trim((string)($note['created_date']??'')),'delete_key'=>hash('sha256',json_encode($note,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE))];
    }
    $emailStatuses=alma_note_email_statuses($out,$patronId);
    foreach($out as $index=>&$note)$note['email_status']=$emailStatuses[$index]??['Internal update — no emails sent'];
    unset($note);
    return $out;
}
function populate_item(string $barcode,string $patronMember='',string $loanPrimaryId='',string $loanMember='',array $loanSuggestion=[],string $loanId='',string $requestId='',?array $prefetched=null): array {
    $r=null;$loan=null;$prefetchedRequest=null;
    if($prefetched!==null){$r=$prefetched['item']??null;$loan=$prefetched['loan']??null;$prefetchedRequest=$prefetched['request']??null;}
    elseif($loanMember!==''&&$loanPrimaryId!==''&&$loanId!==''){
        $requests=[['slug'=>$loanMember,'path'=>'/items?item_barcode='.rawurlencode($barcode)],['slug'=>$loanMember,'path'=>'/users/'.rawurlencode($loanPrimaryId).'/loans/'.rawurlencode($loanId)]];
        if($requestId!=='')$requests[]=['slug'=>$loanMember,'path'=>'/users/'.rawurlencode($loanPrimaryId).'/requests/'.rawurlencode($requestId)];
        $responses=alma_requests_parallel($requests);$r=$responses[0]??null;$loanResult=$responses[1]??[];
        if(!empty($loanResult['ok'])&&is_array($loanResult['data'])){$loan=$loanResult['data']['item_loan']??$loanResult['data'];if(is_array($loan)&&array_is_list($loan))$loan=$loan[0]??[];if(is_array($loan)&&strcasecmp(trim((string)($loan['item_barcode']??'')),$barcode)===0){$loan['_alma_member']=$loanMember;$loan['_alma_primary_id']=$loanPrimaryId;}else $loan=null;}
        if($requestId!==''&&$loan!==null&&alma_value($loan['request_id']??'')===$requestId){$requestResult=$responses[2]??null;if($requestResult)$prefetchedRequest=$requestResult;}
    }
    if(!$r||empty($r['ok']))$r=alma_lookup_item($patronMember?:user()['institution_slug'],$barcode);if(!$r['ok'])return [null,$r['error']];
    $i=$r['data']['item']??$r['data'];if(is_array($i)&&array_is_list($i))$i=$i[0]??[];if(!is_array($i))$i=[];$i['_alma_member']=(string)($r['data']['_alma_member']??'');$d=$i['item_data']??[];$b=$i['bib_data']??[];
    $_POST['item_title']=$b['title']??$d['title']??'';$_POST['item_author']=$b['author']??'';$_POST['item_mms_id']=$b['mms_id']??'';$_POST['item_barcode']=$d['barcode']??$barcode;
    $loanMember=$loanMember?:$patronMember;$loanPrimaryId=$loanPrimaryId?:trim((string)($_POST['patron_primary_id']??''));
    if(!$loan)$loan=alma_lookup_loan((string)($_POST['patron_primary_id']??''),$_POST['item_barcode'],$patronMember,$loanMember,$loanPrimaryId);
    $classification=null;
    if($loan){$_POST['item_loan_status']=$loan['loan_status']??'ACTIVE';$_POST['item_loan_due_date']=$loan['due_date']??'';$_POST['item_loan_date']=$loan['loan_date']??'';$_POST['item_process_status']=$loan['process_status']??'';$_POST['item_loan_library']=is_array($loan['library']??null)?($loan['library']['desc']??$loan['library']['value']??''):(string)($loan['library']??'');$_POST['item_loan_location']=is_array($loan['location_code']??null)?($loan['location_code']['name']??$loan['location_code']['value']??''):(string)($loan['location_code']??'');$_POST['item_call_number']=$loan['call_number']??'';$classification=alma_classify_selected_loan((string)($_POST['patron_primary_id']??''),$patronMember,$loan,$i,$loanMember,$loanPrimaryId,$prefetchedRequest);}
    $suggestedType=(string)($loanSuggestion['category']??'');$suggestedStatus=(string)($loanSuggestion['status']??'');$validTypes=['local','CLS','P2P','ILL'];
    if((!$classification||$classification['status']!=='confirmed')&&$suggestedStatus==='confirmed'&&in_array($suggestedType,$validTypes,true))$classification=['category'=>$suggestedType,'status'=>'confirmed','reason'=>'Using the classification already confirmed for this checked-out loan.','partner_name'=>trim((string)($loanSuggestion['partner_name']??'')),'partner_email'=>trim((string)($loanSuggestion['partner_email']??'')),'partner_matched'=>false,'lending_identifier'=>''];
    elseif($classification&&$classification['status']==='confirmed'&&trim((string)($classification['partner_name']??''))===''&&in_array($suggestedType,$validTypes,true)&&$suggestedType===$classification['category'])$classification['partner_name']=trim((string)($loanSuggestion['partner_name']??''));
    if($classification){$_POST['loan_type']=$classification['category']??'';$_POST['partner_name']=(string)($classification['partner_name']??'');$itemInstitution=alma_item_partner_university($i,$loan??[]);if($itemInstitution!==''&&in_array(strtoupper((string)($_POST['loan_type']??'')),['P2P','ILL'],true))$_POST['partner_name']=$itemInstitution;$contactEmail=resource_sharing_contact_email($_POST['partner_name'],(string)($classification['category']??''));$classificationEmail=trim((string)($classification['partner_email']??''));$suggestedEmail=trim((string)($loanSuggestion['partner_email']??''));$_POST['partner_email']=$contactEmail!==''?$contactEmail:($classificationEmail!==''?$classificationEmail:$suggestedEmail);}
    else{$_POST['loan_type']='';$_POST['partner_name']='';$_POST['partner_email']='';}
    return [$i,'',$classification];
}
function case_institution_field(int $selectedId): string {
    if(!can_manage_all_submissions())return '';
    $institutions=db()->query('SELECT id,name FROM institutions WHERE active=1 ORDER BY name')->fetchAll();$html='<label>Institution<select name="institution_id" required>';
    foreach($institutions as $institution)$html.='<option value="'.(int)$institution['id'].'" '.($selectedId===(int)$institution['id']?'selected':'').'>'.h(institution_label((string)$institution['name'])).'</option>';
    return $html.'</select></label>';
}
function partner_institution_field(string $selected='',bool $disabled=false,bool $required=false): string {
    $institutions=db()->query('SELECT name,partner_email FROM institutions WHERE active=1 ORDER BY name')->fetchAll();
    $contacts=db()->query('SELECT university,cls_email,p2p_email,ill_email FROM resource_sharing_contacts ORDER BY id')->fetchAll();$contactMap=[];
    foreach($contacts as $contact){$key=mb_strtolower(trim((string)$contact['university']));if($key==='')continue;if(!isset($contactMap[$key]))$contactMap[$key]=['cls'=>'','p2p'=>'','ill'=>''];foreach(['cls','p2p','ill'] as $type)foreach(email_addresses((string)($contact[$type.'_email']??'')) as $address){$existing=email_addresses($contactMap[$key][$type]);if(!in_array(strtolower($address),array_map('strtolower',$existing),true))$contactMap[$key][$type]=implode(', ',array_merge($existing,[$address]));}}
    $contactMap['trinity washington university']??=['cls'=>'','p2p'=>'','ill'=>''];
    $html='<label>Partner library<select name="partner_name"'.($disabled?' disabled':'').($required?' required':'').'><option value="">Select an institution or service</option>';$matched=false;
    foreach(['SUNY','P2P','ILL'] as $service){$isSelected=$selected!==''&&strcasecmp(trim($selected),$service)===0;$matched=$matched||$isSelected;$html.='<option value="'.h($service).'"'.($isSelected?' selected':'').'>'.h($service).'</option>';}
    $known=[];foreach($institutions as $institution){$name=(string)$institution['name'];$key=mb_strtolower(trim($name));$known[$key]=true;$email=trim((string)($institution['partner_email']??''));if(!filter_var($email,FILTER_VALIDATE_EMAIL))$email='';$contact=$contactMap[$key]??[];$isSelected=$selected!==''&&strcasecmp(trim($selected),trim($name))===0;$matched=$matched||$isSelected;$html.='<option value="'.h($name).'" data-partner-email="'.h($email).'" data-cls-email="'.h($contact['cls']??'').'" data-p2p-email="'.h($contact['p2p']??'').'" data-ill-email="'.h($contact['ill']??'').'"'.($isSelected?' selected':'').'>'.h(institution_label($name)).'</option>';}
    foreach($contactMap as $key=>$emails){if(isset($known[$key]))continue;$name='';foreach($contacts as $contact)if(mb_strtolower(trim((string)$contact['university']))===$key){$name=trim((string)$contact['university']);break;}if($name===''&&$key==='trinity washington university')$name='Trinity Washington University';if($name==='')continue;$isSelected=$selected!==''&&strcasecmp(trim($selected),$name)===0;$matched=$matched||$isSelected;$html.='<option value="'.h($name).'" data-cls-email="'.h($emails['cls']).'" data-p2p-email="'.h($emails['p2p']).'" data-ill-email="'.h($emails['ill']).'"'.($isSelected?' selected':'').'>'.h($name).'</option>';}
    if($selected!==''&&!$matched&&strcasecmp(trim($selected),'CLS')!==0)$html.='<option value="'.h($selected).'" selected>'.h($selected).' (existing value)</option>';
    return $html.'</select></label>';
}
function valid_cls_partner_library(string $name): bool {
    if(trim($name)==='')return false;
    $q=db()->prepare('SELECT 1 FROM institutions WHERE active=1 AND LOWER(TRIM(name))=LOWER(TRIM(?)) LIMIT 1');$q->execute([$name]);if($q->fetchColumn())return true;$q=db()->prepare('SELECT 1 FROM resource_sharing_contacts WHERE LOWER(TRIM(university))=LOWER(TRIM(?)) LIMIT 1');$q->execute([$name]);return (bool)$q->fetchColumn();
}
function partner_staff_contact(?array $staff): string {
    if(!$staff)return "Assigned staff contact: No staff member is currently assigned.";
    $lines=['Assigned staff contact:','Name: '.(string)$staff['display_name']];
    if(trim((string)($staff['email']??''))!=='')$lines[]='Email: '.trim((string)$staff['email']);
    if(trim((string)($staff['institution_name']??''))!=='')$lines[]='Institution: '.institution_label((string)$staff['institution_name']);
    return implode("\n",$lines);
}
function alma_institution_name(string $member): string {
    if($member==='')return '';
    $q=db()->prepare('SELECT name FROM institutions WHERE slug=? AND active=1 LIMIT 1');$q->execute([$member]);
    return (string)($q->fetchColumn()?:'');
}
function alma_institution_id(string $member,int $fallback): int {
    if(!can_manage_all_submissions()||$member==='')return $fallback;
    $q=db()->prepare('SELECT id FROM institutions WHERE slug=? AND active=1 LIMIT 1');$q->execute([$member]);
    return (int)($q->fetchColumn()?:$fallback);
}

if($_SERVER['REQUEST_METHOD']==='POST'){
    csrf_check();$action=(string)($_POST['action']??'');
    $casePreview=null;$restoreIntake=false;$reviewedWarning=false;
    if(in_array($action,['confirm_case_preview','cancel_case_preview'],true)){
        if(!can_edit()||($id&&!$case)){http_response_code(403);exit('Access denied.');}
        $entry=claim_preview_take($_SESSION,$_POST['preview_token']??null,(int)user()['id'],$id,$case,time());
        if(!$entry){flash('The preview expired or the case changed. Review the current details again.','error');redirect(claims_case_path($id,$queueReturn));}
        $reviewedWarning=($_POST['confirm_checkin_warning']??'')==='1';
        $_POST=$entry['post'];
        if($action==='cancel_case_preview'){
            if($id){
                $step=(int)($_POST['handoff_step']??0);
                redirect(claims_case_path($id,$queueReturn,$step?['search'=>$step]:[]).case_search_anchor($step));
            }
            $restoreIntake=$selectedItem=true;
            $selectedInstitutionId=can_manage_all_submissions()?(int)($_POST['institution_id']??tenant_id()):tenant_id();
            if(in_array($_POST['loan_classification_status']??'', ['confirmed','unconfirmed'],true)){
                $loanClassification=[
                    'category'=>(string)($_POST['loan_classification_category']??''),
                    'status'=>(string)$_POST['loan_classification_status'],
                    'reason'=>(string)($_POST['loan_classification_reason']??''),
                    'lending_identifier'=>(string)($_POST['alma_lending_identifier']??''),
                    'partner_matched'=>trim((string)($_POST['partner_name']??''))!=='',
                ];
            }
            $action='restore_intake';
        }else{
            $casePreview=$entry;
            $action=(string)($_POST['action']??'');
        }
    }
    if($action==='lookup'){
        if(!can_edit()){http_response_code(403);exit('Access denied.');}
        $patronId=trim((string)($_POST['patron_primary_id']??''));[$p,$message]=populate_patron($patronId,true);$progressiveLookup=true;
        if($p){$patronFound=true;$patronMember=(string)($p['_alma_member']??user()['institution_slug']);$patronInstitutionName=alma_institution_name($patronMember);$patronNotes=alma_user_notes($p,$patronId);$selectedInstitutionId=alma_institution_id($patronMember,$selectedInstitutionId);$loans=alma_lookup_account_loans((string)($p['primary_id']??$patronId),$patronMember,'Active',100);if($loans){$barcodes=array_values(array_filter(array_column($loans,'item_barcode')));$marks=implode(',',array_fill(0,count($barcodes),'?'));$targetInstitution=can_manage_all_submissions()?$selectedInstitutionId:tenant_id();$q=db()->prepare("SELECT id,public_id,item_barcode FROM claims_cases WHERE institution_id=? AND stage<>'closed' AND item_barcode IN ($marks)");$q->execute(array_merge([$targetInstitution],$barcodes));foreach($q->fetchAll() as $open)$openCaseByBarcode[(string)$open['item_barcode']]=$open;}}else{$patronFound=true;$message='';}
    }elseif($action==='select_item'){
        if(!can_edit()){http_response_code(403);exit('Access denied.');}
        $patronId=trim((string)($_POST['patron_primary_id']??''));$knownHome=trim((string)($_POST['patron_home_member']??''));$loanMember=trim((string)($_POST['loan_member']??''));$loanPrimaryId=trim((string)($_POST['loan_primary_id']??''));$loanId=trim((string)($_POST['loan_id']??''));$requestId=trim((string)($_POST['request_id']??''));$prefetched=null;$p=null;$message='';$snapshot=null;$snapshotJson=(string)($_POST['_case_snapshot']??'');$snapshotSignature=(string)($_POST['_case_snapshot_signature']??'');$snapshotKey=(string)($_SESSION['patron_case_snapshot_key']??'');
        if($snapshotJson!==''&&$snapshotSignature!==''&&$snapshotKey!==''&&hash_equals(hash_hmac('sha256',$snapshotJson,$snapshotKey),$snapshotSignature)){$decoded=json_decode($snapshotJson,true);if(is_array($decoded)&&hash_equals($patronId,(string)($decoded['patron_primary_id']??''))&&hash_equals(trim((string)($_POST['item_barcode']??'')),(string)($decoded['barcode']??'')))$snapshot=$decoded;}
        if($snapshot){$_POST['patron_name']=(string)$snapshot['patron_name'];$_POST['patron_email']=(string)$snapshot['patron_email'];$_POST['item_title']=(string)$snapshot['item_title'];$_POST['item_author']=(string)$snapshot['item_author'];$_POST['item_mms_id']=(string)$snapshot['item_mms_id'];$knownHome=(string)$snapshot['home_member'];$patronMember=$knownHome;$patronInstitutionName=alma_institution_name($patronMember);$selectedInstitutionId=alma_institution_id($patronMember,$selectedInstitutionId);$loanClassification=['category'=>(string)$snapshot['case_category'],'status'=>(string)$snapshot['classification_status'],'reason'=>(string)$snapshot['reason'],'lending_identifier'=>(string)$snapshot['lending_identifier'],'partner_code'=>(string)$snapshot['partner_code'],'partner_name'=>(string)$snapshot['partner_name'],'partner_email'=>(string)$snapshot['partner_email'],'partner_matched'=>(bool)$snapshot['partner_matched']];$_POST['loan_type']=$loanClassification['category']??'';$_POST['partner_name']=(string)($loanClassification['partner_name']??'');$contactEmail=resource_sharing_contact_email($_POST['partner_name'],(string)$_POST['loan_type']);$_POST['partner_email']=$contactEmail!==''?$contactEmail:(string)($loanClassification['partner_email']??'');$selectedItem=true;}
        if(!$snapshot){
        if($knownHome!==''&&$loanMember!==''&&$loanPrimaryId!==''&&$loanId!==''){
            $requests=[['slug'=>$knownHome,'path'=>'/users/'.rawurlencode($patronId).'?user_id_type=all_unique&view=full&expand=none'],['slug'=>$loanMember,'path'=>'/items?item_barcode='.rawurlencode((string)($_POST['item_barcode']??''))],['slug'=>$loanMember,'path'=>'/users/'.rawurlencode($loanPrimaryId).'/loans/'.rawurlencode($loanId)]];$requestIndex=null;
            if($requestId!==''){$requestIndex=count($requests);$requests[]=['slug'=>$loanMember,'path'=>'/users/'.rawurlencode($loanPrimaryId).'/requests/'.rawurlencode($requestId)];}
            $responses=alma_requests_parallel($requests);$profileResult=$responses[0]??[];$itemResult=$responses[1]??[];$loanResult=$responses[2]??[];
            if(!empty($profileResult['ok'])&&is_array($profileResult['data'])){$p=$profileResult['data'];$p['_alma_member']=$knownHome;apply_patron_record($p,$patronId);}
            if($p&&!empty($itemResult['ok'])&&is_array($itemResult['data'])&&!empty($loanResult['ok'])&&is_array($loanResult['data'])){
                $loan=$loanResult['data']['item_loan']??$loanResult['data'];if(is_array($loan)&&array_is_list($loan))$loan=$loan[0]??[];
                if(is_array($loan)&&strcasecmp(trim((string)($loan['item_barcode']??'')),trim((string)($_POST['item_barcode']??'')))===0){$loan['_alma_member']=$loanMember;$loan['_alma_primary_id']=$loanPrimaryId;$itemData=$itemResult['data'];$itemData['_alma_member']=$loanMember;$prefetched=['item'=>['ok'=>true,'data'=>$itemData],'loan'=>$loan,'request'=>null];if($requestIndex!==null&&alma_value($loan['request_id']??'')===$requestId)$prefetched['request']=$responses[$requestIndex]??['ok'=>false,'data'=>null];}
            }
        }
        if(!$p)[$p,$message]=populate_patron($patronId,$knownHome!=='',$knownHome);
        if(!$p&&$knownHome!=='')[$p,$message]=populate_patron($patronId);
        if($p){$patronMember=(string)($p['_alma_member']??$knownHome);$patronInstitutionName=alma_institution_name($patronMember);$patronNotes=alma_user_notes($p,$patronId);$selectedInstitutionId=alma_institution_id($patronMember,$selectedInstitutionId);$loanSuggestion=['category'=>(string)($_POST['loan_case_category']??''),'status'=>(string)($_POST['loan_classification_status']??''),'partner_name'=>(string)($_POST['loan_partner_name']??''),'partner_email'=>(string)($_POST['loan_partner_email']??'')];[$item,$message,$loanClassification]=populate_item(trim((string)($_POST['item_barcode']??'')),$patronMember,$loanPrimaryId,$loanMember,$loanSuggestion,$loanId,$requestId,$prefetched);$selectedItem=(bool)$item;}
        }
    }elseif($action==='create'){
        if($id||!can_edit()){http_response_code(403);exit('Access denied.');}
        $institutionId=can_manage_all_submissions()?(int)($_POST['institution_id']??0):tenant_id();$validInstitution=db()->prepare('SELECT id FROM institutions WHERE id=? AND active=1');$validInstitution->execute([$institutionId]);if(!$validInstitution->fetchColumn()){flash('Choose an active institution for this submission.','error');redirect('case.php');}
        $patronId=trim((string)($_POST['patron_primary_id']??''));$patronName=trim((string)($_POST['patron_name']??''));$title=trim((string)($_POST['item_title']??''));$loan=(string)($_POST['loan_type']??'local');$channel=isset($_POST['patron_notice_email'])?'email':'none';$partnerName=trim((string)($_POST['partner_name']??''));$partnerEmail=trim((string)($_POST['partner_email']??''));$partnerNotify=isset($_POST['partner_notify_email']);
        if(!$patronId||!$patronName||!$title||!in_array($loan,['local','CLS','P2P','ILL'],true)||!valid_email_list($partnerEmail)||($partnerNotify&&$partnerEmail==='')){flash('Enter the patron ID, name, item title, and valid workflow options. Enter valid partner email addresses separated by commas; at least one is required when partner notifications are enabled.','error');redirect('case.php');}
        if($loan==='CLS'&&!valid_cls_partner_library($partnerName)){flash('Choose a partner library institution for CLS cases.','error');redirect('case.php');}
        $assign=(int)($_POST['assigned_to']??0);$assignedStaff=null;
        if($assign){$assigneeQuery=db()->prepare('SELECT u.id,u.email,u.display_name,i.name institution_name FROM users u JOIN institutions i ON i.id=u.institution_id WHERE u.id=? AND u.active=1 AND i.active=1');$assigneeQuery->execute([$assign]);$assignedStaff=$assigneeQuery->fetch()?:null;if(!$assignedStaff){flash('Choose an active staff account.','error');redirect('case.php');}}
        $barcode=trim((string)($_POST['item_barcode']??''));
        $formToken=is_string($_POST['_claim_intake_form']??null)?$_POST['_claim_intake_form']:'';
        $priorChoice=$_POST['acknowledged_prior_case']??'';
        $acknowledgedPrior=is_string($priorChoice)&&preg_match('/^[0-9]+$/D',$priorChoice)?(int)$priorChoice:0;
        $previousSubmission=claim_intake_submitted_id($_SESSION,$formToken);
        if($previousSubmission){
            $saved=case_by_id($previousSubmission);
            if($saved&&(int)$saved['institution_id']===$institutionId){
                flash('This form already created a case. No additional notices were sent.');
                redirect(claims_case_path($previousSubmission,$queueReturn));
            }
            flash('This form was already submitted. Start a fresh intake to open another case.','error');
            redirect(claims_case_path(0,$queueReturn));
        }
        $openPlan=claim_preview_plan('open',['item_title'=>$title,'patron_email'=>trim((string)($_POST['patron_email']??'')),'patron_notice_channel'=>$channel,'partner_email'=>$partnerEmail,'partner_notify_email'=>$partnerNotify?1:0],$assignedStaff);
        if(!$casePreview||!hash_equals($casePreview['plan'],claim_preview_fingerprint($openPlan)))claim_render_preview('open',$openPlan,null,$queueReturn);
        $public=strtoupper(bin2hex(random_bytes(6)));$ptoken=null;$pstatus='not_required';$search1Due=date('Y-m-d',strtotime('+1 week'));$search2Due=date('Y-m-d',strtotime('+2 weeks'));$search3Due=date('Y-m-d',strtotime('+3 weeks'));$search4Due=date('Y-m-d',strtotime('+4 weeks'));$next=$search1Due;
        $insertColumns=['public_id','institution_id','created_by','assigned_to','patron_primary_id','patron_name','patron_email','item_barcode','item_mms_id','item_title','item_author','loan_type','partner_name','partner_email','partner_notify_email','partner_status','partner_requested_at','partner_token_hash','partner_token_expires_at','stage','search_1_due_at','search_2_due_at','search_3_due_at','search_4_due_at','next_action_at','opened_at','patron_notice_channel'];
        $insertValues=[$public,$institutionId,user()['id'],$assign?:null,$patronId,$patronName,trim((string)($_POST['patron_email']??'')),$barcode,trim((string)($_POST['item_mms_id']??'')),$title,trim((string)($_POST['item_author']??'')),$loan,$partnerName,$partnerEmail,$partnerNotify?1:0,$pstatus,$ptoken?gmdate('Y-m-d H:i:s'):null,$ptoken?hash('sha256',$ptoken):null,$ptoken?gmdate('Y-m-d H:i:s',strtotime('+90 days')):null,'search_1',$search1Due,$search2Due,$search3Due,$search4Due,$next,gmdate('Y-m-d H:i:s'),$channel];
        $creation=claim_intake_with_institution_lock(db(),$institutionId,static function(PDO $pdo) use($institutionId,$barcode,$patronId,$acknowledgedPrior,$insertColumns,$insertValues): array {
            $open=claim_intake_find_open($pdo,$institutionId,$barcode);
            if($open)return ['open'=>$open];
            $prior=claim_intake_find_prior($pdo,$institutionId,$barcode,$patronId);
            if($prior&&(int)$prior['id']!==$acknowledgedPrior)return ['prior'=>$prior];
            $q=$pdo->prepare('INSERT INTO claims_cases('.implode(',',$insertColumns).') VALUES('.implode(',',array_fill(0,count($insertValues),'?')).')');
            $q->execute($insertValues);
            return ['id'=>(int)$pdo->lastInsertId()];
        },true);
        if(isset($creation['open'])){
            $open=$creation['open'];
            render_start('Existing open case');
            echo '<section class="card"><p class="eyebrow">Duplicate prevented</p><h1>This item already has an open case</h1><p>No new case or notices were created.</p><div class="actions"><a class="button" href="'.h(claims_case_path((int)$open['id'],$queueReturn)).'">Open existing case '.h($open['public_id']).'</a><a class="button secondary" href="'.h(claims_case_path(0,$queueReturn)).'">Find another item</a></div></section>';
            render_end();exit;
        }
        if(isset($creation['prior'])){
            $prior=$creation['prior'];
            render_start('Review a previous case');
            echo '<section class="card"><p class="eyebrow">Before you create a case</p><h1>A previous case matches this patron and item</h1><p>Case '.h($prior['public_id']).' closed '.h(case_date($prior['closed_at']??null,'M j, Y')).'. If this is the same claim, review or reopen it instead. Only create a separate case if this is a new claim.</p><p>No case was created and no notices were sent.</p><div class="actions"><a class="button" href="'.h(claims_case_path((int)$prior['id'],$queueReturn)).'" target="_blank" rel="noopener">Review or reopen prior case (opens in new tab)</a></div><form method="post"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="create"><input type="hidden" name="acknowledged_prior_case" value="'.(int)$prior['id'].'">';
            foreach(['_claim_intake_form','institution_id','patron_primary_id','patron_name','patron_email','item_barcode','item_mms_id','item_title','item_author','loan_type','partner_name','partner_email','assigned_to','patron_notice_email','partner_notify_email','loan_classification_category','loan_classification_status','loan_classification_reason','alma_lending_identifier','next_action_at'] as $field){
                if(isset($_POST[$field])&&is_string($_POST[$field]))echo '<input type="hidden" name="'.h($field).'" value="'.h($_POST[$field]).'">';
            }
            echo '<div class="actions"><button class="secondary" type="submit">Create a separate case</button><a href="'.h(claims_case_path(0,$queueReturn)).'">Start over</a></div></form></section>';
            render_end();exit;
        }
        $newId=$creation['id'];
        claim_intake_mark_submitted($_SESSION,$formToken,$newId);
        event($newId,'created','Claims Returned case opened',['public_id'=>$public,'loan_type'=>$loan,'auto_classification_category'=>trim((string)($_POST['loan_classification_category']??'')),'auto_classification_status'=>trim((string)($_POST['loan_classification_status']??'')),'auto_classification_reason'=>trim((string)($_POST['loan_classification_reason']??'')),'alma_lending_identifier'=>trim((string)($_POST['alma_lending_identifier']??''))]);$case=case_by_id($newId);
        if($assignedStaff){event($newId,'assigned','Case initially assigned to '.$assignedStaff['display_name']);notify_case_assignee($case,$assignedStaff);}
        $openingText='Thank you for letting us know you’re having trouble locating this item. Your library has opened a Claims Returned search, and staff will search for it over the coming weeks. While the search is underway, please continue checking places where the item may be, such as your home or office. We’ll contact you when the search reaches its final outcome. We appreciate your patience.';$nr=alma_append_claim_note($case,patron_notice_text($case,$openingText));event($newId,'alma_note',$nr['ok']?'Added initial patron notification to Alma user notes':'Initial Alma note not updated',['ok'=>$nr['ok'],'skipped'=>$nr['skipped']??false,'error'=>$nr['error']??'']);notice_message($case,$openingText);
        flash('Case '.$public.' created. No search request was sent. Review the current search step on the case page to send one when ready.');redirect(claims_case_path($newId,$queueReturn));
    }elseif(in_array($action,['partner_handoff_send','partner_handoff_refresh','partner_handoff_confirm','partner_handoff_revoke','partner_handoff_staff_result'],true)){
        if(!$case||!partner_handoff_can_manage($case)){http_response_code(403);exit('Access denied.');}
        $step=(int)($_POST['handoff_step']??0);
        $target=case_search_request_step($case);
        if(!$step||$step!==$target){
            flash('The search step changed. Return to the current tracker.','error');
            redirect(claims_case_path($id,$queueReturn).'#search-steps');
        }
        $handoffReturn=claims_case_path($id,$queueReturn,['search'=>$step]).case_search_anchor($step);
        if(in_array($action,['partner_handoff_send','partner_handoff_refresh','partner_handoff_confirm'],true)){
            if(case_search_current($case)!==$step){
                flash('Open the current search step before sending a new request.','error');redirect($handoffReturn);
            }
            if(!partner_handoff_available()){
                flash('Verified response links are unavailable. Ask the site administrator to check HTTPS and the handoff migration.','error');
                redirect($handoffReturn);
            }
            $postedText=static fn(string $key,string $fallback,int $max): string =>
                mb_substr(trim(is_string($_POST[$key]??null)?$_POST[$key]:$fallback),0,$max);
            $name=$postedText('partner_name',(string)($case['partner_name']??''),190);
            $defaultEmail=(string)($case['partner_email']??'');
            if($defaultEmail===''&&$case['loan_type']!=='local')$defaultEmail=resource_sharing_contact_email($name,(string)$case['loan_type']);
            $email=$postedText('partner_email',$defaultEmail,255);
            $note=$postedText('partner_request_note','',1001);
            $draft=array_replace($case,['partner_name'=>$name,'partner_email'=>$email,'partner_notify_email'=>1]);
            $validEmail=mb_strlen($email)<=254&&valid_email_list($email,false);
            $mailboxes=$validEmail?partner_handoff_mailboxes($draft):[];
            [$subject,$body]=partner_handoff_request_message($draft,'[Secure response link added when you send]',$note);
            $plan=['step'=>$step,'partner_name'=>$name,'partner_email'=>$email,'note'=>$note,'mailboxes'=>$mailboxes,'subject'=>$subject,'body'=>$body];
            if($action!=='partner_handoff_confirm')claim_render_search_request_preview($case,$queueReturn,$plan);
            $entry=claim_preview_take($_SESSION,$_POST['handoff_preview']??null,(int)user()['id'],$id,$case,time());
            $problem=match(true){
                !$entry=>'This preview expired or the case changed. Review the current email before sending.',
                !$mailboxes=>'Enter a valid work email for the search team.',
                $case['loan_type']==='CLS'&&!valid_cls_partner_library($name)=>'Choose a partner library institution for CLS cases.',
                mb_strlen($note)>1000=>'Keep the partner note to 1,000 characters or fewer.',
                !hash_equals($entry['plan'],claim_preview_fingerprint($plan))=>'The contact details or note changed. Review this updated email and confirm before sending.',
                ($_POST['confirm_partner_send']??'')!=='1'=>'Check the confirmation box after reviewing the email.',
                default=>null,
            };
            if($problem!==null)claim_render_search_request_preview($case,$queueReturn,$plan,$problem);
            $column=db()->query("SHOW COLUMNS FROM claims_cases LIKE 'search_{$step}_status'")->fetch();
            if(!$column||!str_contains((string)$column['Type'],"'partner_requested'")){
                flash('The search status migration is required before sending. Ask the administrator to run php bin/migrate-partner-search-requested.php.','error');
                redirect($handoffReturn);
            }
            $pdo=db();$pdo->beginTransaction();
            try {
                $fresh=partner_handoff_locked_case($pdo,$id);
                // Compare the same case view used to issue the one-time preview.
                $freshView=$fresh?case_by_id($id):null;
                if(!$freshView||!partner_handoff_can_manage($freshView)||case_search_current($freshView)!==$step||case_search_request_step($freshView)!==$step
                    ||!hash_equals($entry['fingerprint'],claim_preview_fingerprint($freshView))){
                    $pdo->rollBack();flash('The case changed. Review the current step again before sending.','error');redirect($handoffReturn);
                }
                $existingAddress=partner_handoff_mailboxes(array_replace($freshView,['partner_notify_email'=>1]));
                $revokedAddress=false;
                foreach(array_diff($existingAddress,$mailboxes) as $oldMailbox){
                    $q=$pdo->prepare('UPDATE claim_partner_handoffs SET revoked_at=UTC_TIMESTAMP(),code_hash=NULL,code_binding=NULL,code_expires_at=NULL WHERE case_id=? AND mailbox=? AND revoked_at IS NULL');
                    $q->execute([$id,$oldMailbox]);$revokedAddress=$revokedAddress||$q->rowCount()>0;
                }
                if($revokedAddress)event($id,'partner_handoff_revoked','Response links for removed addresses were revoked.',['search_step'=>$step]);
                $q=$pdo->prepare("UPDATE claims_cases SET partner_name=?,partner_email=?,partner_notify_email=1,search_{$step}_status='partner_requested',search_{$step}_at=COALESCE(search_{$step}_at,UTC_TIMESTAMP()),search_{$step}_by=COALESCE(search_{$step}_by,?) WHERE id=? AND institution_id=?");
                $q->execute([$name,$email,user()['id'],$id,(int)$freshView['institution_id']]);
                if(search_status($freshView,$step)!=='partner_requested')event($id,'search_'.$step,'Partner library search requested.',['previous_status'=>search_status($freshView,$step)]);
                $pdo->commit();
            }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
            $sent=0;$failed=[];
            foreach($mailboxes as $mailbox){
                $singlePlan=['mailbox'=>$mailbox,'subject'=>$subject,'body'=>$body];
                [$ok,$resultMessage]=partner_handoff_staff($draft,'send',$mailbox,claim_preview_fingerprint($singlePlan),$step,$note);
                if($ok)$sent++;else $failed[]=$mailbox.': '.$resultMessage;
            }
            if(!$failed)flash('Search request sent to '.count($mailboxes).' '.(count($mailboxes)===1?'mailbox':'mailboxes').'.','success');
            elseif($sent)flash('Search request sent to '.$sent.' of '.count($mailboxes).' mailboxes. Failed: '.implode('; ',$failed),'error');
            else flash('No search requests were sent. The request remains in the tracker. '.implode('; ',$failed),'error');
            unset($_SESSION['partner_request_preview_overlays'][$id]);
            redirect($handoffReturn);
        }
        [$ok,$message]=$action==='partner_handoff_staff_result'?partner_handoff_staff_result($case,$_POST):partner_handoff_staff($case,'revoke','',null,$step);
        flash($message,$ok?'success':'error');
        redirect($handoffReturn);
    }elseif($action==='partner_handoff_withdraw'){
        if(!$case||!partner_handoff_can_manage($case)){http_response_code(403);exit('Access denied.');}
        $n=(int)($_POST['search_number']??0);
        $note=trim(is_string($_POST['withdrawal_note']??null)?$_POST['withdrawal_note']:'');
        $return=claims_case_path($id,$queueReturn,['search'=>$n]).case_search_anchor($n);
        if($n<1||$n>4||case_search_current($case)!==$n||search_status($case,$n)!=='partner_requested'||$case['stage']==='closed'||mb_strlen($note)>1000){
            flash('The partner request can only be withdrawn from its current open search step.','error');redirect(claims_case_path($id,$queueReturn,['search'=>max(1,min(4,$n))]).case_search_anchor(max(1,min(4,$n))));
        }
        $pdo=db();$pdo->beginTransaction();
        try{
            $fresh=partner_handoff_locked_case($pdo,$id);
            if(!$fresh||!partner_handoff_can_manage($fresh)||case_search_current($fresh)!==$n||search_status($fresh,$n)!=='partner_requested'||$fresh['stage']==='closed'){
                $pdo->rollBack();flash('The search step changed. Review the current case before withdrawing the request.','error');redirect($return);
            }
            $events=case_search_events($pdo,$id);
            $mailboxes=case_search_withdrawal_mailboxes($fresh,$n,$events);
            partner_handoff_revoke($id);
            $q=$pdo->prepare("UPDATE claims_cases SET search_{$n}_status='',search_{$n}_at=NULL,search_{$n}_by=NULL,partner_status='not_required',partner_requested_at=NULL,partner_completed_at=NULL WHERE id=? AND institution_id=? AND stage=? AND search_{$n}_status='partner_requested'");
            $q->execute([$id,(int)$fresh['institution_id'],$fresh['stage']]);
            if($q->rowCount()!==1){$pdo->rollBack();flash('The search step changed. Review the current case before withdrawing the request.','error');redirect($return);}
            event($id,'partner_handoff_revoked','Partner search request withdrawn by case owner.',['search_step'=>$n,'reason'=>'owner_withdrew','note'=>$note]);
            $pdo->commit();
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        if($mailboxes){
            $withdrawal='The partner search request for this case has been withdrawn. No further action is required from your team at this time.';
            if($note!=='')$withdrawal.="\n\nNote from the case owner:\n{$note}";
            $results=notify_partner_request_withdrawn($fresh,$withdrawal,$mailboxes);
            $sent=count(array_filter($results,static fn(array $result):bool=>!empty($result['ok'])));
            flash('The case remains on Search '.$n.'. Withdrawal notices sent to '.$sent.' of '.count($mailboxes).' partner contact(s).',$sent===count($mailboxes)?'success':'error');
        }else{
            flash('The case remains on Search '.$n.'. The request was withdrawn; no partner email had been sent.','success');
        }
        redirect($return);
    }elseif($action==='retry_case_receipt'){
        if(!$case||!case_receipt_can_manage($case)){http_response_code(403);exit('Access denied.');}
        [$ok,$message]=case_receipt_retry($case,(int)($_POST['receipt_id']??0));
        flash($message,$ok?'success':'error');
        $returnPath=claims_queue_return_path($_GET['return']??'');
        redirect('case.php?id='.$id.($returnPath==='index.php'?'':'&return='.rawurlencode($returnPath)).'#case-receipts');
    }elseif($action==='edit_search_notes'){
        if(!$case||!partner_handoff_can_manage($case)){http_response_code(403);exit('Access denied.');}
        $n=(int)($_POST['search_number']??0);$note=trim((string)($_POST['search_note']??''));
        if($n<1||$n>4||!search_status($case,$n)||mb_strlen($note)>8000){
            flash('Choose a recorded search and keep notes under 8,000 characters.','error');
            redirect(claims_case_path($id,$queueReturn).'#search-steps');
        }
        $due=trim((string)($_POST['search_due_date']??''));
        $date=$due!==''?DateTimeImmutable::createFromFormat('!Y-m-d',$due):false;
        $setDue=$date&&$date->format('Y-m-d')===$due&&case_search_current($case)===$n;
        $q=db()->prepare("UPDATE claims_cases SET search_{$n}_result=?".($setDue?",search_{$n}_due_at=?,next_action_at=?":"")." WHERE id=? AND institution_id=? AND search_{$n}_at IS NOT NULL AND search_{$n}_result <=> ? AND stage=?");
        $q->execute(array_merge([$note],$setDue?[$due,$due]:[],[$id,(int)$case['institution_id'],$case["search_{$n}_result"]??null,$case['stage']]));
        if($q->rowCount()===1)event($id,'search_note_edited','Search '.$n.' notes edited.',['search_step'=>$n]);
        flash($q->rowCount()===1?'Search '.$n.' notes saved.':'No notes changed. If another staff member edited this search, reload and try again.');
        redirect(claims_case_path($id,$queueReturn).'#search-steps');
    }elseif($action==='save_search'){
        if(!$case||!partner_handoff_can_manage($case)){http_response_code(403);exit('Access denied.');}
        $n=(int)($_POST['search_number']??0);$status=(string)($_POST['search_status']??'');$note=trim((string)($_POST['search_note']??''));
        $finalOnly=$case['stage']==='resolution';
        $expected=$finalOnly?4:case_search_current($case);
        $return=claims_case_path($id,$queueReturn).'#search-steps';
        if(!$expected||$expected!==$n||!in_array($status,['not_found','complete'],true)||mb_strlen($note)>8000){
            flash('Choose a valid outcome for the current search step.','error');redirect($return);
        }
        if(!$finalOnly&&$note===''&&search_status($case,$n)==='partner_requested'){
            $note=(string)($case["search_{$n}_result"]??'');
        }
        $withdrawPartnerRequest=!$finalOnly&&search_status($case,$n)==='partner_requested'&&$status!=='partner_requested';
        $note=claims_search_note($note,$_POST['search_locations']??[]);
        $scope=case_search_request_step($case);
        $searchEvents=case_search_events(db(),$id);
        $state=case_search_handoff_state($case,$scope?:$n,$searchEvents);
        if(!$withdrawPartnerRequest&&!case_search_outcome_allowed($state,$status)){
            flash('Review the search team’s current response before changing the outcome.','error');redirect($return);
        }
        $isFinal=$status==='complete'||($n===4&&$status==='not_found');
        if($isFinal){
            if($case['stage']==='closed'){flash('This case is already closed. Reopen it before recording a new outcome.','error');redirect(claims_case_path($id,$queueReturn));}
            $kind=$status==='complete'?'close_found':'close_not_found';
            $closePlan=claim_preview_plan($kind,$case);
            $closePlan['outcome']=$status==='complete'?'Item found':'Item not found';
            $closePlan['partner_notes']=$note!==''&&(int)$case['partner_notify_email']===1&&trim((string)$case['partner_email'])!=='';
            if($withdrawPartnerRequest){
                $withdrawTargets=case_search_withdrawal_mailboxes($case,$n,$searchEvents);
                $closePlan['targets']['Search team']=$withdrawTargets?implode(', ',$withdrawTargets):'No request was sent; no withdrawal email.';
                $closePlan['partner_notes']=false;
            }

            $closureCheckin=$status==='complete'?alma_item_checkin_status($case):null;
            $warning=null;
            if($closureCheckin&&($closureCheckin['state']??'unknown')!=='checked_in'){
                $warning=match($closureCheckin['state']??'unknown'){
                    'checked_out'=>'Alma still shows this item checked out to the patron on the claim. Verify the check-in before confirming.',
                    'checked_out_other_patron'=>'Alma shows a different borrower. Verify the barcode and item association before confirming.',
                    default=>'Alma could not confirm check-in. Verify the item in Alma before confirming.',
                };
            }
            $closePlan['checkin_warning']=$warning;
            if(!$casePreview||($warning!==null&&!$reviewedWarning)||!hash_equals($casePreview['plan'],claim_preview_fingerprint($closePlan)))claim_render_preview($kind,$closePlan,$case,$queueReturn,$warning);
        }
        $oldStatus=search_status($case,$n);
        $nextStage=$isFinal?'closed':'search_'.($n+1);
        $resolution=$isFinal?($status==='complete'?'complete':'not_found'):'';
        $closed=$isFinal?gmdate('Y-m-d H:i:s'):null;
        $next=$isFinal?null:($case['search_'.($n+1).'_due_at']??date('Y-m-d',strtotime('+'.($n+1).' weeks')));
        db()->beginTransaction();
        $row=db()->prepare('SELECT id FROM claims_cases WHERE id=? FOR UPDATE');$row->execute([$id]);
        $fresh=case_by_id($id);
        $fingerprint=$isFinal?$casePreview['fingerprint']:claim_preview_fingerprint($case);
        $freshEvents=$fresh?case_search_events(db(),$id):[];
        $freshState=$fresh?case_search_handoff_state($fresh,$scope?:$n,$freshEvents):null;
        $withdrawMailboxes=$fresh&&$withdrawPartnerRequest?case_search_withdrawal_mailboxes($fresh,$n,$freshEvents):[];
        if(!$fresh||!hash_equals($fingerprint,claim_preview_fingerprint($fresh))||(!$withdrawPartnerRequest&&!case_search_outcome_allowed($freshState,$status))){
            db()->rollBack();flash('Case details changed. Review the current step again.','error');redirect($return);
        }
        if($finalOnly){
            $q=db()->prepare("UPDATE claims_cases SET stage='closed',resolution=?,resolution_note=?,closed_at=?,next_action_at=NULL WHERE id=? AND institution_id=?");
            $q->execute([$resolution,$note,$closed,$id,(int)$case['institution_id']]);
        }else{
            $q=db()->prepare("UPDATE claims_cases SET search_{$n}_at=COALESCE(search_{$n}_at,UTC_TIMESTAMP()),search_{$n}_by=?,search_{$n}_result=?,search_{$n}_status=?,stage=?,resolution=?,resolution_note=?,closed_at=?,next_action_at=? WHERE id=? AND institution_id=?");
            $q->execute([user()['id'],$note,$status,$nextStage,$resolution,$isFinal?$note:null,$closed,$next,$id,(int)$case['institution_id']]);
        }
        if($isFinal||$withdrawPartnerRequest||$freshState['visible']){
            partner_handoff_revoke($id);
            if($withdrawPartnerRequest||!$isFinal)db()->prepare("UPDATE claims_cases SET partner_status='not_required',partner_requested_at=NULL,partner_completed_at=NULL WHERE id=?")->execute([$id]);
        }
        if($withdrawPartnerRequest)event($id,'partner_handoff_revoked','Partner search request withdrawn by case owner.',['search_step'=>$n,'reason'=>'outcome_changed']);
        $eventOutcome=match($status){'complete'=>'item found','not_found'=>'item not found',default=>'partner search requested'};
        event($id,$finalOnly?'resolution':'search_'.$n,($finalOnly?'Resolution recorded':('Search '.$n.' updated')).': '.$eventOutcome,['note'=>$note,'previous_status'=>$oldStatus]);
        db()->commit();
        $case=case_by_id($id);
        $caseUrl=app_url().'/case.php?id='.(int)$case['id'];$almaNote='WRLC Claims Returned Case - '.$case['public_id']."\nSearch Notes: ".($note!==''?$note:'(No search notes entered)')."\nStep: ".($finalOnly?'Final resolution':'Search '.$n)."\nCase URL: ".$caseUrl;$nr=alma_append_claim_note($case,$almaNote);event($id,'alma_note',$nr['ok']?'Updated Alma user note':'Alma note update not completed',['ok'=>$nr['ok'],'skipped'=>$nr['skipped']??false,'error'=>$nr['error']??'']);
        $statusSummary=match($status){'complete'=>'item found','not_found'=>'item not found',default=>'another university is looking for the item'};
        $partnerUpdate=($finalOnly?"Resolution update: ":"Search {$n} update: ").$statusSummary.'.';
        if($note!=='')$partnerUpdate.="\nStaff notes: {$note}";
        if($isFinal)$partnerUpdate.="\nCase outcome: ".($resolution==='complete'?'item found':'item not found').'.';
        if($withdrawPartnerRequest){
            $withdrawal='The partner search request for this case has been withdrawn. No further action is required from your team at this time.';
            if($isFinal)$withdrawal.=' The case is now closed with outcome: '.($resolution==='complete'?'item found':'item not found').'.';
            if($withdrawMailboxes)notify_partner_request_withdrawn($case,$withdrawal,$withdrawMailboxes);
        }elseif($isFinal&&case_has_partner_correspondence($case))notify_partner_case_closed($case);
        else notify_partner_update($case,'Partner search update: '.$case['item_title'],$partnerUpdate);
        if($status==='complete'){$closedText=match($closureCheckin['state']??'unknown'){'checked_in'=>'Good news—we found your item, and Alma now shows it as checked in. Your account has been updated. Thank you for your patience while we looked into this.','checked_out'=>'Good news—we found your item. Alma still shows it as checked out to your account, so it may not yet be reflected as returned. Please contact your library so staff can confirm its return and help update your account.','checked_out_other_patron'=>'Good news—we found your item. Alma shows it is currently checked out to a different patron. Please contact your library if you have questions.','not_confirmed'=>'Good news—we found your item. Alma does not currently confirm that it has been checked in. Please contact your library if your account still shows a charge or if you have questions.','unknown'=>'Good news—we found your item. We could not confirm its check-in status in Alma, so please contact your library if your account still shows a charge or if you have questions.',default=>'Good news—we found your item. Please contact your library if your account still shows a charge or if you have questions.'};$closedNote=alma_append_claim_note($case,patron_notice_text($case,$closedText));event($id,'alma_note',$closedNote['ok']?'Added case closure note to Alma':'Case closure note not added to Alma',['ok'=>$closedNote['ok'],'already_present'=>$closedNote['already_present']??false,'skipped'=>$closedNote['skipped']??false,'error'=>$closedNote['error']??'']);notice_message($case,$closedText);}elseif($isFinal){$closedText='Thank you for your patience while we searched for your item. Unfortunately, we were unable to locate it. Any applicable lost-item replacement charges remain in place. If you think this result is incorrect or have questions, please contact your library—we are happy to help.';$closedNote=alma_append_claim_note($case,patron_notice_text($case,$closedText));event($id,'alma_note',$closedNote['ok']?'Added case closure note to Alma':'Case closure note not added to Alma',['ok'=>$closedNote['ok'],'already_present'=>$closedNote['already_present']??false,'skipped'=>$closedNote['skipped']??false,'error'=>$closedNote['error']??'']);notice_message($case,$closedText);}
        flash($isFinal?'Case completed.':'Search '.$n.' saved.');
        redirect(claims_case_path($id,$queueReturn,$withdrawPartnerRequest?['saved'=>'search','search'=>$n]:['saved'=>'search']));
    }elseif($action==='reopen'){
        if(!$case||!can_edit()){http_response_code(403);exit('Access denied.');}
        if($case['stage']!=='closed'){flash('This case is already open.');redirect(claims_case_path($id,$queueReturn));}
        $reopenPlan=claim_preview_plan('reopen',$case);
        if(!$casePreview||!hash_equals($casePreview['plan'],claim_preview_fingerprint($reopenPlan)))claim_render_preview('reopen',$reopenPlan,$case,$queueReturn);
        $reopened=claim_intake_with_institution_lock(db(),(int)$case['institution_id'],static function(PDO $pdo) use($id,$casePreview): array {
            $row=$pdo->prepare('SELECT id FROM claims_cases WHERE id=? FOR UPDATE');$row->execute([$id]);
            $current=case_by_id($id);
            if(!$current||$current['stage']!=='closed')return ['unchanged'=>true];
            if(!hash_equals($casePreview['fingerprint'],claim_preview_fingerprint($current)))return ['stale'=>true];
            $open=claim_intake_find_open($pdo,(int)$current['institution_id'],(string)($current['item_barcode']??''));
            if($open)return ['open'=>$open];
            $nextStage='resolution';
            $next=null;
            for($n=1;$n<=4;$n++)if(empty($current['search_'.$n.'_at'])){
                $nextStage='search_'.$n;
                $next=$current['search_'.$n.'_due_at']??date('Y-m-d',strtotime('+'.$n.' weeks'));
                break;
            }
            $q=$pdo->prepare("UPDATE claims_cases SET stage=?,resolution='',resolution_note=NULL,closed_at=NULL,next_action_at=?,partner_status='not_required' WHERE id=? AND institution_id=? AND stage='closed'");
            $q->execute([$nextStage,$next,$id,(int)$current['institution_id']]);
            if(!$q->rowCount())return ['unchanged'=>true];
            partner_handoff_revoke($id);
            return ['stage'=>$nextStage,'case'=>case_by_id($id)];
        });
        if(isset($reopened['open'])){
            $otherId=(int)$reopened['open']['id'];
            if(case_by_id($otherId)){
                flash('This item already has an open case. The closed case was not reopened.','error');
                redirect(claims_case_path($otherId,$queueReturn));
            }
            flash('Could not reopen this case. Check with the owning institution.','error');
            redirect(claims_case_path($id,$queueReturn));
        }
        if(isset($reopened['stale'])){flash('Case details changed. Review the current details again.','error');redirect(claims_case_path($id,$queueReturn));}
        if(isset($reopened['unchanged'])){
            flash('This case is already open. No additional notices were sent.');
            redirect(claims_case_path($id,$queueReturn));
        }
        $case=$reopened['case'];event($id,'reopened','Case reopened',['stage'=>$reopened['stage']]);notify_partner_update($case,'Claims Returned case reopened: '.$case['item_title'],'This case has been reopened. No action is needed from your search team at this time. We will contact you if your assistance is required.','reopened');notice_message($case,'The Claims Returned case has been reopened and the search will continue.');flash('Case reopened.');redirect('case.php?id='.$id);
    }elseif($action==='delete'){
        if(!$case||!can_manage_all_submissions()){http_response_code(403);exit('Access denied.');}
        if((string)($_POST['confirm_delete']??'')!=='DELETE'){flash('Type DELETE to confirm case removal.','error');redirect('case.php?id='.$id);}
        $q=db()->prepare('DELETE FROM claims_cases WHERE id=?');$q->execute([$id]);flash('Case '.$case['public_id'].' was deleted.');redirect('index.php');
    }elseif($action==='update'&&array_key_exists('tracker_settings',$_POST)){
        if(!$case||!partner_handoff_can_manage($case)){http_response_code(403);exit('Access denied.');}
        $step=(int)($_POST['tracker_settings']??0);
        $pdo=db();
        $pdo->beginTransaction();
        try {
            $fresh=partner_handoff_locked_case($pdo,$id);
            if(!$fresh||!partner_handoff_can_manage($fresh)){
                $pdo->rollBack();http_response_code(403);exit('Access denied.');
            }
            $validSettingsStep=$step===case_search_request_step($fresh)||($fresh['stage']==='resolution'&&$step===case_search_legacy_step($fresh));
            if($step<1||$step>4||!$validSettingsStep||$fresh['stage']==='closed'){
                $pdo->rollBack();
                flash('The search step changed. Open the current tracker before updating its contact.','error');
                redirect(claims_case_path($id,$queueReturn).'#search-steps');
            }
            $back=claims_case_path($id,$queueReturn,['search'=>$step]).case_search_anchor($step);
            $loanType=(string)($_POST['loan_type']??$fresh['loan_type']);
            $partnerName=trim((string)($_POST['partner_name']??$fresh['partner_name']??''));
            $partnerEmail=trim((string)($_POST['partner_email']??$fresh['partner_email']??''));
            $partnerNotify=array_key_exists('partner_notify_email_present',$_POST)?isset($_POST['partner_notify_email']):(bool)$fresh['partner_notify_email'];
            if($loanType==='local'&&$fresh['loan_type']!=='local'&&$partnerEmail===trim((string)($fresh['partner_email']??''))){
                $partnerName='';$partnerEmail='';$partnerNotify=false;
            }
            $problem=match(true){
                !in_array($loanType,['local','CLS','P2P','ILL'],true)=>'Choose a valid case type.',
                $loanType==='CLS'&&!valid_cls_partner_library($partnerName)=>'Choose a partner library institution for CLS cases.',
                !valid_email_list($partnerEmail)=>'Enter valid search team email addresses separated by commas.',
                $partnerNotify&&$partnerEmail===''=>'Enter a search team email address or turn off search team notifications.',
                default=>'',
            };
            if($problem!==''){
                $pdo->rollBack();flash($problem,'error');redirect($back);
            }
            $changed=$loanType!==$fresh['loan_type']||$partnerName!==($fresh['partner_name']??'')||
                $partnerEmail!==trim((string)($fresh['partner_email']??''))||$partnerNotify!==(bool)$fresh['partner_notify_email'];
            if($changed){
                // Contact settings never write the assignee, stage, or due dates.
                $q=$pdo->prepare('UPDATE claims_cases SET loan_type=?,partner_name=?,partner_email=?,partner_notify_email=? WHERE id=? AND institution_id=?');
                $q->execute([$loanType,$partnerName,$partnerEmail?:null,$partnerNotify?1:0,$id,(int)$fresh['institution_id']]);
                partner_handoff_revoke($id);
                event($id,'case_updated','Search team contact settings updated.',['search_step'=>$step,'loan_type'=>$loanType,'partner_notify_email'=>$partnerNotify]);
            }
            $pdo->commit();
            flash($changed?'Search team settings saved. No email was sent.':'Search team settings are unchanged. No email was sent.');
            redirect($back);
        }catch(Throwable $e){
            if($pdo->inTransaction())$pdo->rollBack();
            throw $e;
        }
    }elseif($action==='update'){
        if(!$case||!can_edit()){http_response_code(403);exit('Access denied.');}
        $assign=(int)($_POST['assigned_to']??0);
        $loanType=(string)($_POST['loan_type']??$case['loan_type']);
        $partnerName=trim((string)($_POST['partner_name']??$case['partner_name']??''));
        $partnerEmail=trim((string)($_POST['partner_email']??$case['partner_email']??''));
        $partnerNotify=array_key_exists('partner_notify_email_present',$_POST)?isset($_POST['partner_notify_email']):(bool)($case['partner_notify_email']??false);
        if($loanType==='local'&&$case['loan_type']!=='local'&&$partnerEmail===trim((string)($case['partner_email']??''))){
            $partnerName='';$partnerEmail='';$partnerNotify=false;
        }
        if(!in_array($loanType,['local','CLS','P2P','ILL'],true)){flash('Choose a valid case type.','error');redirect(claims_case_path($id,$queueReturn));}
        if($loanType==='CLS'&&!valid_cls_partner_library($partnerName)){flash('Choose a partner library institution for CLS cases.','error');redirect(claims_case_path($id,$queueReturn));}
        if(!valid_email_list($partnerEmail)){flash('Enter valid partner email addresses separated by commas, or leave the field blank.','error');redirect(claims_case_path($id,$queueReturn));}
        if($partnerNotify&&$partnerEmail===''){flash('Enter a partner email address or turn off partner notifications.','error');redirect(claims_case_path($id,$queueReturn));}
        $assignedStaff=null;
        if($assign){$check=db()->prepare('SELECT u.id,u.email,u.display_name,i.name institution_name FROM users u JOIN institutions i ON i.id=u.institution_id WHERE u.id=? AND u.active=1 AND i.active=1');$check->execute([$assign]);$assignedStaff=$check->fetch()?:null;if(!$assignedStaff){flash('Choose an active staff account.','error');redirect(claims_case_path($id,$queueReturn));}}
        $assignmentChanged=(int)($case['assigned_to']??0)!==$assign;
        $hasDue=array_key_exists('search_due_date',$_POST);$dueNumber=(int)($_POST['search_due_number']??0);$dueDate=trim((string)($_POST['search_due_date']??''));
        if($dueNumber<1||$dueNumber>4)$dueNumber=(int)substr((string)$case['stage'],7);
        $nextAction=$dueDate?:$case['next_action_at'];
        if($hasDue&&$dueNumber>=1&&$dueNumber<=4){$q=db()->prepare('UPDATE claims_cases SET assigned_to=?,next_action_at=?,loan_type=?,partner_name=?,partner_email=?,partner_notify_email=?,search_'.$dueNumber.'_due_at=? WHERE id=? AND institution_id=?');$q->execute([$assign?:null,$nextAction,$loanType,$partnerName,$partnerEmail?:null,$partnerNotify?1:0,$dueDate?:null,$id,(int)$case['institution_id']]);}
        else{$q=db()->prepare('UPDATE claims_cases SET assigned_to=?,next_action_at=?,loan_type=?,partner_name=?,partner_email=?,partner_notify_email=? WHERE id=? AND institution_id=?');$q->execute([$assign?:null,$case['next_action_at'],$loanType,$partnerName,$partnerEmail?:null,$partnerNotify?1:0,$id,(int)$case['institution_id']]);}
        if($loanType!==$case['loan_type']||$partnerName!==($case['partner_name']??'')||$partnerEmail!==trim((string)($case['partner_email']??''))||$partnerNotify!==(bool)($case['partner_notify_email']??0))partner_handoff_revoke($id);
        $updatedCase=case_by_id($id);
        event($id,'case_updated','Case assignment, case type, partner details, or search due date updated',['loan_type'=>$loanType,'partner_notify_email'=>$partnerNotify,'search_due_number'=>$dueNumber]);
        if($assignmentChanged&&$assignedStaff){event($id,'assigned','Case assigned to '.$assignedStaff['display_name']);notify_case_assignee($updatedCase,$assignedStaff);}
        $partnerEmailChanged=$partnerEmail!==trim((string)($case['partner_email']??''));
        $partnerDetailsChanged=$loanType!==$case['loan_type']||$partnerName!==($case['partner_name']??'')||$partnerEmailChanged||!(bool)($case['partner_notify_email']??false);
        $dueDateChanged=$nextAction!==($case['next_action_at']??null);
        $searchNotice='';
        if($partnerNotify&&$partnerEmail&&$updatedCase['stage']!=='closed'&&($partnerEmailChanged||$loanType!==$case['loan_type']||!(bool)($case['partner_notify_email']??false))){
            $searchNotice=' Search team settings saved. Review the request in Search handoff before sending.';
        }elseif($partnerNotify&&$partnerEmail){
            $details=[];
            if($assignmentChanged)$details[]='The staff contact for this Claims Returned case changed.';
            if($partnerEmailChanged)$details[]='The partner email recipient list was changed. This message confirms the saved search request.';
            elseif($partnerDetailsChanged)$details[]='Partner contact settings were updated.';
            if($dueDateChanged)$details[]='The next search date is now '.($nextAction?:'not scheduled').'.';
            if(!$details)$details[]='Assignment details were saved.';
            notify_partner_update($updatedCase,'Claims Returned case update: '.$updatedCase['item_title'],implode("\n",$details));
        }
        flash('Case updated.'.$searchNotice);redirect(claims_case_path($id,$queueReturn));
    }elseif($action==='update_contact'){
        if(!$case||!can_edit()){http_response_code(403);exit('Access denied.');}
        $email=trim((string)($_POST['patron_email']??''));$channel=isset($_POST['patron_notice_email'])?'email':'none';
        if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL)){flash('Enter a valid patron email address or leave it blank.','error');redirect(claims_case_path($id,$queueReturn));}
        if(!in_array($channel,['email','none'],true)){flash('Choose a valid patron contact preference.','error');redirect(claims_case_path($id,$queueReturn));}
        $q=db()->prepare('UPDATE claims_cases SET patron_email=?,patron_notice_channel=? WHERE id=? AND institution_id=?');$q->execute([$email?:null,$channel,$id,(int)$case['institution_id']]);event($id,'contact_updated','Patron contact information or notification preference updated');flash('Patron contact information updated.');redirect(claims_case_path($id,$queueReturn));
    }elseif($action==='add_patron_note'){
        if(!$case||!can_edit()){http_response_code(403);exit('Access denied.');}
        $customNote=trim((string)($_POST['custom_patron_note']??''));
        if($customNote===''){flash('Enter a note to add to Alma.','error');redirect(claims_case_path($id,$queueReturn));}
        $caseUrl=app_url().'/case.php?id='.(int)$case['id'];
        $almaNote='WRLC Claims Returned Case - '.$case['public_id']."\nCustom Patron Note: {$customNote}\n\nItem details:\nTitle: {$case['item_title']}\nBarcode: ".($case['item_barcode']?:'Not available')."\nAuthor: ".($case['item_author']?:'Not available')."\nMMS ID: ".($case['item_mms_id']?:'Not available')."\nCase: {$case['public_id']}\nCase URL: {$caseUrl}";
        if(mb_strlen($almaNote)>2000){flash('The note is too long once case and item details are included. Shorten the note and try again.','error');redirect(claims_case_path($id,$queueReturn));}
        $result=alma_append_claim_note($case,$almaNote);
        event($id,'alma_note',$result['ok']?'Added a custom patron note to Alma':'Custom patron note was not added to Alma',['ok'=>$result['ok'],'already_present'=>$result['already_present']??false,'error'=>$result['error']??'']);
        flash($result['ok']?'Custom patron note added to Alma.':'Could not add the patron note to Alma: '.($result['error']??'unknown API error'),$result['ok']?'success':'error');
        redirect(claims_case_path($id,$queueReturn));
    }
}

if(!$case&&$id){http_response_code(404);exit('Case not found.');}
$partnerRequestOverlay=null;
if($case&&($_GET['partner_request_cancel']??'')==='1'){
    unset($_SESSION['partner_request_preview_overlays'][(int)$case['id']]);
}elseif($case&&($_GET['partner_request_preview']??'')==='1'){
    $pending=$_SESSION['partner_request_preview_overlays'][(int)$case['id']]??null;
    if(is_array($pending)&&($pending['case_id']??0)===(int)$case['id']&&($pending['until']??0)>time()
        &&($pending['step']??0)===case_search_request_step($case)&&partner_handoff_can_manage($case))$partnerRequestOverlay=$pending;
    else unset($_SESSION['partner_request_preview_overlays'][(int)$case['id']]);
}
$restoreIntake=$restoreIntake??false;
$caseTypeOptions='';if($case){foreach(['local'=>'Local','CLS'=>'CLS','P2P'=>'P2P','ILL'=>'ILL'] as $value=>$label)$caseTypeOptions.='<option value="'.h($value).'"'.($case['loan_type']===$value?' selected':'').'>'.h($label).'</option>';}
$createLoanValue=(string)($_POST['loan_type']??'local');if(!$restoreIntake&&$selectedItem&&(!$loanClassification||$loanClassification['status']!=='confirmed'))$createLoanValue='';
$createTypeField='<label>Case type<select name="loan_type" class="case-type-select case-type-'.case_type_key($createLoanValue).'" data-case-type-select>';if($createLoanValue==='')$createTypeField.='<option value="" selected>Select a case type</option>';foreach(['local'=>'Local','CLS'=>'CLS','P2P'=>'P2P','ILL'=>'ILL'] as $value=>$label)$createTypeField.='<option value="'.h($value).'"'.($createLoanValue===$value?' selected':'').'>'.h($label).'</option>';$createTypeField.='</select></label>';
$createPartnerEmail=trim((string)($_POST['partner_email']??''));if(!array_key_exists('partner_email',$_POST))$createPartnerEmail=resource_sharing_contact_email((string)($_POST['partner_name']??''),$createLoanValue);$partnerNotifyDefault=$restoreIntake?isset($_POST['partner_notify_email']):($createLoanValue!==''&&$createLoanValue!=='local'&&$createPartnerEmail!=='');$createPartnerEmailAuto=($_POST['action']??'')==='select_item'?$createPartnerEmail:'';
$createPartnerFields=partner_institution_field((string)($_POST['partner_name']??''),false,$createLoanValue==='CLS').'<label>Search team email<input id="partner-email-field" type="text" inputmode="email" name="partner_email" value="'.h($createPartnerEmail).'" data-auto-partner-email="'.h($createPartnerEmailAuto).'"><small class="muted">For Local cases, use your library’s search team. Otherwise, use the lending library. Separate multiple work addresses with commas.</small></label><label class="checkbox-label"><input type="checkbox" name="partner_notify_email" value="1"'.($partnerNotifyDefault?' checked':'').'> Enable search team email notifications. To send a search request, use the case management page.</label>';
if($selectedItem&&$loanClassification){$hint='';if($loanClassification['status']==='confirmed')$hint='Alma classified this loan as '.strtoupper((string)$loanClassification['category']).'. '.$loanClassification['reason'];else $hint='Alma could not confirm the case type. Choose it manually. '.$loanClassification['reason'];if($loanClassification['category']!=='local'&&!empty($loanClassification['lending_identifier'])&&!$loanClassification['partner_matched'])$hint.=' Alma lending identifier: '.$loanClassification['lending_identifier'].'.';$createPartnerFields.='<p class="muted loan-classification-hint">'.h($hint).'</p><input type="hidden" name="loan_classification_category" value="'.h($loanClassification['category']??'').'"><input type="hidden" name="loan_classification_status" value="'.h($loanClassification['status']).'"><input type="hidden" name="loan_classification_reason" value="'.h($loanClassification['reason']).'"><input type="hidden" name="alma_lending_identifier" value="'.h($loanClassification['lending_identifier']).'">';}
$customPatronNoteForm='';
if($case&&can_edit())$customPatronNoteForm='<form method="post" class="custom-patron-note-form"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="add_patron_note"><label>Add a custom note to Alma<textarea name="custom_patron_note" rows="4" maxlength="1100" required></textarea></label><p class="muted">The note will include the case number and item details. It is saved as an internal update; no email is sent.</p><button>Add note to Alma</button></form>';
$partnerFields='';
if($case){
    $settingsStep=case_search_request_step($case)?:case_search_legacy_step($case);
    $settingsDisabled=!partner_handoff_can_manage($case)||$case['stage']==='closed';
    $typeField='<label>Case type<select name="loan_type" class="case-type-select case-type-'.case_type_key((string)$case['loan_type']).'" data-case-type-select'.($settingsDisabled?' disabled':'').'>';
    foreach(['local'=>'Local','CLS'=>'CLS','P2P'=>'P2P','ILL'=>'ILL'] as $value=>$label)$typeField.='<option value="'.h($value).'"'.($case['loan_type']===$value?' selected':'').'>'.h($label).'</option>';
    $typeField.='</select></label>';
    $partnerFields='<div class="assigned-partner-settings"><p class="eyebrow">Partner search settings</p><form id="partner-settings-form" method="post" class="partner-settings-form assigned-settings-form"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="update"><input type="hidden" name="tracker_settings" value="'.$settingsStep.'"><input type="hidden" name="partner_notify_email_present" value="1">'.$typeField.partner_institution_field((string)($case['partner_name']??''),$settingsDisabled,($case['loan_type']??'')==='CLS').'<label>Search team email<input class="partner-search-email" type="text" inputmode="email" name="partner_email" value="'.h($case['partner_email']??'').'"'.($settingsDisabled?' disabled':'').'><small class="muted">For Local cases, use your library’s search team. Otherwise, use the lending library. Contact addresses are prefilled from the resource sharing list; separate multiple work addresses with commas.</small></label><label class="checkbox-label"><input type="checkbox" name="partner_notify_email" value="1"'.(!empty($case['partner_notify_email'])?' checked':'').($settingsDisabled?' disabled':'').'> Email search requests and status updates</label>'.(!$settingsDisabled?'<div class="assigned-settings-actions"><button class="secondary">Save partner search settings</button><p class="muted">Saving settings does not send a search request.</p></div>':'').'</form></div>';
}
$createInstitutionField=$case? '':case_institution_field($selectedInstitutionId);
$createStaffField='';
if(!$case&&$selectedItem){
    $createStaffQuery=db()->prepare("SELECT u.id,u.display_name,i.name institution_name FROM users u JOIN institutions i ON i.id=u.institution_id WHERE u.active=1 AND i.active=1 ORDER BY CASE WHEN LOWER(i.name)='scf' THEN 'WRLC' ELSE i.name END,SUBSTRING_INDEX(TRIM(u.display_name),' ',-1),u.display_name");$createStaffQuery->execute();
    $createStaffField='<label>Assigned staff<select name="assigned_to"><option value="">Unassigned</option>';
    foreach($createStaffQuery->fetchAll() as $candidate)$createStaffField.='<option value="'.(int)$candidate['id'].'"'.((int)($_POST['assigned_to']??0)===(int)$candidate['id']?' selected':'').'>'.h($candidate['display_name']).' — '.h(institution_label((string)$candidate['institution_name'])).'</option>';
    $createStaffField.='</select></label>';
}
ob_start(static function(string $output) use ($case,$caseTypeOptions,$createStaffField,$createInstitutionField,$customPatronNoteForm,$partnerFields,$createTypeField,$createPartnerFields,$restoreIntake): string {
    $output=str_replace('Save Search 0','Save Search 1',$output);
    if(!$case){
        $output=preg_replace('/<section class="card"><h2>Patron notes<\/h2>(.*?)<\/section>/s','<section class="card patron-notes"><h2>Patron notes</h2>$1</section>',$output,1);
        if($createInstitutionField!==''){
            $output=str_replace($createInstitutionField,'',$output);
            $output=str_replace('<div class="form-section"><h2>Patron Information</h2>','<div class="form-section"><h2>Patron Information</h2>'.$createInstitutionField,$output);
        }
        $output=str_replace('<form method="post" class="card form-grid">','<form id="new-case-form" method="post" class="card form-grid">',$output);
        $output=str_replace('<label>Loan channel<select name="loan_type"><option value="local">Local</option><option value="CLS">CLS</option><option value="P2P">P2P</option><option value="ILL">ILL</option></select></label>',$createTypeField,$output);
        $output=str_replace('<div class="form-section"><h2>Workflow and notifications</h2>','<div class="form-section workflow-section"><h2>Workflow and notifications</h2>'.$createStaffField,$output);
        $output=str_replace('<label>Patron notices<select name="patron_notice_channel"><option value="email">Email</option><option value="none">Manual / none</option></select></label>','',$output);
        $output=preg_replace_callback('/<div class="two">(<label>Patron email<input type="email" name="patron_email" value="[^"]*"><\/label>)<\/div>/',static fn($match)=>'<div class="two patron-email-row">'.$match[1].'<label class="checkbox-label"><input type="checkbox" name="patron_notice_email" value="1"'.((!$restoreIntake||isset($_POST['patron_notice_email']))?' checked':'').'> Email updates to patron</label></div>',$output,1);
        $output=str_replace('<div class="two"><label>Partner library<input name="partner_name"></label><label>Search team email<input type="email" name="partner_email"></label></div>',$createPartnerFields,$output);
    }
    if($case){
        $output=str_replace('<section class="card history"><h2>Activity history</h2><ul>','<details class="card history"><summary>Activity history</summary><ul>',$output);
        // Limit the replacement to the history block; other cards also contain lists.
        $output=preg_replace('/(<details class="card history">.*?<\/ul>)<\/section>/s','$1</details>',$output,1);
    }
    if($case){
        $output=str_replace('<section class="card"><h2>Patron contact</h2><form method="post">','<section class="card"><h2>Patron Contact/Patron Note</h2>'.$customPatronNoteForm.'<form method="post">',$output);
        $checked=$case['patron_notice_channel']==='email'?' checked':'';$disabled=can_edit()?'':' disabled';
        $output=preg_replace('/<label>Notification preference<select name="patron_notice_channel"[^>]*>.*?<\/select><\/label>/','<label class="checkbox-label"><input type="checkbox" name="patron_notice_email" value="1"'.$checked.$disabled.'> Email updates to patron</label>',$output,1);
        $output=preg_replace('/(<label>Email<input type="email" name="patron_email" value="[^"]*"[^>]*><\/label>)(<label class="checkbox-label"><input type="checkbox" name="patron_notice_email" value="1"[^>]*> Email updates to patron<\/label>)/','<div class="two patron-email-row">$1$2</div>',$output,1);
    }
    return $output;
});
render_start($case?'Case '.$case['public_id']:'New case');
if(!$case){
    if(!$selectedItem){
        echo '<section class="card"><h2>Find patron</h2><p class="muted">Enter the patron identifier first, then choose the checked-out item to report missing.</p><form method="post" onsubmit="this.querySelector(\'button[type=submit]\').disabled=true;document.getElementById(\'patron-lookup-progress\').hidden=false"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="lookup"><label>Patron primary ID<input name="patron_primary_id" value="'.h($_POST['patron_primary_id']??'').'" required autofocus></label><button type="submit">Look up patron</button><p id="patron-lookup-progress" class="lookup-progress" role="status" aria-live="polite" hidden><progress aria-label="Searching home institution first"></progress> Searching the home institution first…</p></form></section>';
        if($patronFound){
            echo '<section class="card"><h2>Checked out items for '.h($_POST['patron_name']??$_POST['patron_primary_id']??'').(trim((string)($_POST['patron_email']??''))!==''?' ('.h($_POST['patron_email']).')':'').($patronInstitutionName!==''?' - '.h(institution_label($patronInstitutionName)):'').'</h2>';
            if($loans||$progressiveLookup){echo '<div class="table-wrap"><table><thead><tr><th>Open case</th><th>Title</th><th>Barcode</th><th>Institution</th><th>Case type</th><th>Call number</th><th>Due date</th><th>Library</th></tr></thead><tbody id="patron-loan-rows" data-patron-id="'.h($_POST['patron_primary_id']??'').'" data-csrf="'.h(csrf_token()).'" data-institution-id="'.$selectedInstitutionId.'" data-home-member="'.h($patronMember).'" data-progressive="'.($progressiveLookup?'1':'0').'" data-stage="'.($patronMember!==''?'network':'home').'">';foreach($loans as $loan){$open=$openCaseByBarcode[(string)($loan['item_barcode']??'')]??null;$due=$loan['due_date']??'';$dueDateTime=$due!==''?app_datetime($due):null;$library=is_array($loan['library']??null)?($loan['library']['desc']??$loan['library']['value']??''):(string)($loan['library']??'');$caseType=(string)($loan['_claims_case_type']??'unconfirmed');echo '<tr><td>'.($open?'<a href="case.php?id='.(int)$open['id'].'">View '.$open['public_id'].'</a>':'—').'</td><td><form method="post"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="select_item"><input type="hidden" name="patron_primary_id" value="'.h($_POST['patron_primary_id']??'').'"><input type="hidden" name="patron_home_member" value="'.h($patronMember).'"><input type="hidden" name="institution_id" value="'.$selectedInstitutionId.'"><input type="hidden" name="loan_primary_id" value="'.h($loan['_alma_primary_id']??$_POST['patron_primary_id']??'').'"> <input type="hidden" name="loan_member" value="'.h($loan['_alma_member']??$patronMember).'"><input type="hidden" name="loan_id" value="'.h($loan['loan_id']??'').'"><input type="hidden" name="request_id" value="'.h($loan['request_id']??'').'"><input type="hidden" name="loan_case_category" value="'.h($loan['_claims_case_type']??'unconfirmed').'"><input type="hidden" name="loan_classification_status" value="'.h($loan['_claims_classification_status']??'unresolved').'"><input type="hidden" name="loan_partner_name" value="'.h($loan['_claims_partner_name']??'').'"><input type="hidden" name="loan_partner_email" value="'.h($loan['_claims_partner_email']??'').'"><button class="secondary" '.($progressiveLookup?'disabled':'').' name="item_barcode" value="'.h($loan['item_barcode']??'').'">'.h($loan['title']??'Untitled item').'</button></form></td><td>'.h($loan['item_barcode']??'').'</td><td>'.h(institution_label(alma_institution_name((string)($loan['_alma_member']??'')))).'</td><td>'.($progressiveLookup?'<span class="case-type-pill case-type-unconfirmed">Checking…</span>':case_type_badge($caseType)).'</td><td>'.h($loan['call_number']??'').'</td><td>'.h($dueDateTime?$dueDateTime->format('M j, Y g:i a'):$due).'</td><td>'.h($library).'</td></tr>';}echo '</tbody></table></div>';}elseif(!$progressiveLookup)echo '<p class="empty">No active checked-out items were found for this patron.</p>';
            echo '</section>';
            if($patronNotes){
                echo '<section class="card"><h2>Patron notes</h2><ul class="patron-note-list">';
                foreach($patronNotes as $note){
                    echo '<li data-patron-note>';if($note['type']!=='')echo '<strong>'.h($note['type']).'</strong><br>';
                    echo '<p style="white-space:pre-wrap">'.h($note['text']).'</p>';
                    if($note['created_date']!=='')echo '<small>Added '.h($note['created_date']).'</small>';
                    foreach($note['email_status'] as $emailStatus)echo '<small class="note-delivery">'.h($emailStatus).'</small>';
                    if(can_delete_patron_notes())echo '<form class="patron-note-delete" method="post" action="patron-note.php"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'"><input type="hidden" name="patron_primary_id" value="'.h($_POST['patron_primary_id']??'').'"><input type="hidden" name="alma_member" value="'.h($patronMember).'"><input type="hidden" name="note_key" value="'.h($note['delete_key']).'"><button type="submit" class="danger secondary">Delete note</button></form>';
                    echo '</li>';
                }
                echo '</ul></section>';
            }
        }
    }else{
        echo '<div class="page-title"><div><p class="eyebrow">'.h(user()['institution_name']).'</p><h1>Open a Claims Returned case</h1></div><a href="'.h($queueReturn).'">← Queue</a></div><form method="post" class="card form-grid"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="create"><input type="hidden" name="_claim_intake_form" value="'.h(claim_intake_form_token($_SESSION)).'">'.case_institution_field($selectedInstitutionId).'<div class="form-section"><h2>Patron Information</h2><label>Patron ID<input name="patron_primary_id" value="'.h($_POST['patron_primary_id']??'').'" readonly></label><label>Patron name<input name="patron_name" value="'.h($_POST['patron_name']??'').'" required></label><div class="two"><label>Patron email<input type="email" name="patron_email" value="'.h($_POST['patron_email']??'').'"></label></div></div><div class="form-section"><h2>Item Information</h2><label>Item barcode<input name="item_barcode" value="'.h($_POST['item_barcode']??'').'" readonly></label><label>Item title<input name="item_title" value="'.h($_POST['item_title']??'').'" required></label><div class="two"><label>Author<input name="item_author" value="'.h($_POST['item_author']??'').'"></label><label>Alma MMS ID<input name="item_mms_id" value="'.h($_POST['item_mms_id']??'').'"></label></div></div><div class="form-section"><h2>Workflow and notifications</h2><div class="two"><label>Loan channel<select name="loan_type"><option value="local">Local</option><option value="CLS">CLS</option><option value="P2P">P2P</option><option value="ILL">ILL</option></select></label><label>Patron notices<select name="patron_notice_channel"><option value="email">Email</option><option value="none">Manual / none</option></select></label></div><label>First search due date<input type="date" name="next_action_at" value="'.h(date('Y-m-d',strtotime('+7 days'))).'" required></label><div class="two"><label>Partner library<input name="partner_name"></label><label>Search team email<input type="email" name="partner_email"></label></div></div><button>Create case and start search</button></form>';if($message)echo '<p class="flash error">'.h($message).'</p>';
    }
}else{
    $history=case_search_events(db(),$id);
    $staffq=db()->prepare("SELECT u.id,u.display_name,i.name institution_name FROM users u JOIN institutions i ON i.id=u.institution_id WHERE u.active=1 AND i.active=1 ORDER BY CASE WHEN LOWER(i.name)='scf' THEN 'WRLC' ELSE i.name END,SUBSTRING_INDEX(TRIM(u.display_name),' ',-1),u.display_name");
    $staffq->execute();$staff=$staffq->fetchAll();
    $activeLinks=[];
    $checkedLinks=partner_handoff_can_manage($case)&&partner_handoff_available()&&$case['stage']!=='closed';
    if($checkedLinks){
        $q=db()->prepare('SELECT id,mailbox,expires_at FROM claim_partner_handoffs WHERE case_id=? AND activated_at IS NOT NULL AND revoked_at IS NULL AND expires_at>UTC_TIMESTAMP() ORDER BY id DESC');
        $q->execute([$id]);$mailboxes=partner_handoff_mailboxes($case);
        $activeLinks=array_values(array_filter($q->fetchAll(),static fn(array $link):bool=>in_array($link['mailbox'],$mailboxes,true)));
    }
    $states=[];$links=[];$legacy=case_search_legacy_step($case);
    for($n=1;$n<=4;$n++){
        $links[$n]=case_search_handoff_links($activeLinks,$history,$n,$legacy);
        $states[$n]=case_search_handoff_state($case,$n,$history,$links[$n],$legacy,$checkedLinks);
    }
    $scope=case_search_request_step($case);
    $shareUrl=partner_share_url((int)$case['id']);
    echo '<div class="page-actions case-page-toolbar"><a class="button secondary" href="'.h($queueReturn).'">← Queue</a>';
    echo '</div><section class="card case-page-shell"><div class="case-page-hero"><div class="case-page-hero-top"><div class="case-page-meta"><span class="case-page-type">'.h(strtoupper((string)$case['loan_type'])).'</span><span class="case-page-stage'.($case['stage']==='closed'?' is-closed':'').'"><span class="case-page-stage-dot" aria-hidden="true"></span>'.h($case['stage']==='closed'?'Closed':'Open').'</span><span class="case-page-reference">'.h($case['public_id']).' · '.h($case['institution_name']).' · '.h($case['item_barcode']).'</span></div>';
    if(can_manage_all_submissions())echo '<form method="post" class="delete-top case-page-delete" onsubmit="return confirm(\'Permanently delete case '.h($case['public_id']).'?\');"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="delete"><input type="hidden" name="confirm_delete" value="DELETE"><button class="danger">Delete case</button></form>';
    echo '</div><h1>'.h($case['item_title']).'</h1><p class="case-page-patron"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 21a8 8 0 0 0-16 0M12 13a4 4 0 1 0 0-8 4 4 0 0 0 0 8Z"></path></svg><span>'.h($case['patron_name']).' · '.h($case['patron_primary_id']).'</span></p></div><div class="case-page-overview">';
    if(can_edit())echo render_alma_search_hint();
    echo '<div class="case-page-status-strip"><p id="live-alma-item-status" class="patron-item-status-row muted" role="status"><span class="alma-status-dot unknown" aria-hidden="true"></span>Live Alma item check · Checking status…</p><div class="case-page-status-actions">';
    if($shareUrl!=='')echo '<button type="button" class="button secondary permalink-button copy-share-link" data-copy-share-link="'.h($shareUrl).'" aria-label="Copy permalink" title="Copy permalink"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="8" width="11" height="13" rx="2"></rect><path d="M15 8V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v11a2 2 0 0 0 2 2h4"></path></svg><span>Permalink</span></button><span class="copy-share-status" role="status" aria-live="polite"></span>';
    echo '</div></div></div><div class="case-page-divider" role="separator" aria-orientation="horizontal"></div>';
    echo '<link rel="stylesheet" href="assets/claim-next-action.css?v=next-action-no-duplicate-20261208"><link rel="stylesheet" href="assets/case-receipts.css?v=20261207"><link rel="stylesheet" href="assets/case-search-timeline.css?v=search-reopened-marker-20261208"><link rel="stylesheet" href="assets/alma-search-hint.css?v=alma-overview-effects-20261208"><script src="assets/case-search-timeline.js?v=20261207" defer></script>';
    if($case['stage']==='closed'){
        echo render_claim_next_action($case,$queueReturn,($_GET['saved']??'')==='search');
    }
    $selected=isset($_GET['search'])?(int)$_GET['search']:-1;
    echo render_case_search_timeline($case,$states,$links,$queueReturn,'',$selected,$editSearch,($_GET['saved']??'')==='search',$history);
    echo '</section>';
    echo render_case_receipts($case);
    if(can_view_patron_account($case))echo '<section class="card patron-account"><h2>Patron account</h2><details id="patron-account-details" data-case-id="'.$id.'" data-url="patron-account.php?id='.$id.'"><summary>View patron account summary</summary><p class="muted account-info-status">Patron details and notes will load from Alma when expanded.</p><div class="account-info-data"></div></details></section>';
    echo '<section class="card history"><h2>Activity history</h2><ul>';foreach($history as $e)echo '<li><time>'.h(app_format_datetime($e['created_at']??'')).'</time><strong>'.h($e['summary']).'</strong><span>'.h($e['display_name']??'System').'</span></li>';echo '</ul></section>';
    echo '<div class="detail-grid persistent-sections"><section class="card" id="case-search-settings"><h2>Assigned staff and partner search settings</h2><form id="case-assignment-form" method="post"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="update"><label>Assigned staff<select name="assigned_to" '.(can_edit()?'':'disabled').'><option value="">Unassigned</option>';foreach($staff as $s)echo '<option value="'.(int)$s['id'].'" '.((int)$case['assigned_to']===(int)$s['id']?'selected':'').'>'.h($s['display_name']).' — '.h(institution_label((string)$s['institution_name'])).'</option>';echo '</select></label><div class="assigned-actions">';if(can_edit())echo '<button class="secondary">Save assignment</button>';echo '</div></form>'.$partnerFields;echo '</section><section class="card"><h2>Patron contact</h2><form method="post"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="update_contact"><label>Email<input type="email" name="patron_email" value="'.h($case['patron_email']??'').'" '.(can_edit()?'':'disabled').'></label><label>Notification preference<select name="patron_notice_channel" '.(can_edit()?'':'disabled').'><option value="email" '.($case['patron_notice_channel']==='email'?'selected':'').'>Email</option><option value="none" '.($case['patron_notice_channel']==='none'?'selected':'').'>Manual / none</option></select></label>';if(can_edit())echo '<button class="secondary">Save patron contact</button>';echo '</form></section></div>';
}
if($case&&can_view_patron_account($case)){
    echo '<script>
(()=>{
 const panel=document.getElementById("patron-account-details");
 if(!panel)return;
 const status=panel.querySelector(".account-info-status");
 const output=panel.querySelector(".account-info-data");
 const add=(tag,cls,text,parent)=>{const node=document.createElement(tag);if(cls)node.className=cls;if(text!==undefined)node.textContent=text;parent.append(node);return node;};
 const displayDate=value=>{if(!value)return "—";const date=new Date(value);return Number.isNaN(date.getTime())?value:date.toLocaleDateString(undefined,{year:"numeric",month:"short",day:"numeric"});};
 const render=(data)=>{
  const summary=add("dl","patron-summary-grid",undefined,output);
  [["Full name",data.full_name],["Primary ID",data.primary_id],["Email address",data.email],["Institution",data.institution]].forEach(([label,value])=>{add("dt","",label,summary);add("dd","",value||"—",summary);});
  const notesSection=add("section","patron-account-section patron-notes",undefined,output);add("h3","","Patron notes",notesSection);
  if(!data.notes?.length)add("p","muted","No patron notes were returned.",notesSection);
  else{const notes=add("ul","patron-note-list",undefined,notesSection);for(const note of data.notes){const li=add("li","",undefined,notes);li.dataset.patronNote="";const meta=[note.type,displayDate(note.created_date)].filter(value=>value&&value!=="—").join(" · ");if(meta)add("small","",meta,li);add("p","",note.text,li);for(const delivery of note.email_status||[])add("small","note-delivery",delivery,li);if(data.can_delete_patron_notes){const form=add("form","patron-note-delete",undefined,li);form.method="post";form.action="patron-note.php";[["_csrf",data.csrf_token],["case_id",panel.dataset.caseId],["patron_primary_id",data.primary_id],["note_key",note.delete_key]].forEach(([name,value])=>{const input=add("input","",undefined,form);input.type="hidden";input.name=name;input.value=value;});const button=add("button","danger secondary","Delete note",form);button.type="submit";}}}
 };
 panel.addEventListener("toggle",async()=>{
  if(!panel.open)return;
  status.hidden=false;status.textContent="Loading current account information from Alma…";output.replaceChildren();
  try{
   const response=await fetch(panel.dataset.url,{credentials:"same-origin",headers:{Accept:"application/json"}});
   const result=await response.json();
   if(!response.ok||!result.ok)throw new Error(result.error||"Could not load this account.");
   status.hidden=true;render(result.data);
  }catch(error){status.textContent=error.message||"Could not load this account.";}
 });
})();
</script>';
}
echo '<script>
(()=>{
 const categories=[...document.querySelectorAll("select[name=loan_type]")];
 const typeClass=value=>({local:"local",cls:"cls",p2p:"p2p",ill:"ill"})[String(value||"").toLowerCase()]||"unconfirmed";
 const colorCaseType=select=>{select.classList.remove("case-type-local","case-type-cls","case-type-p2p","case-type-ill","case-type-unconfirmed");select.classList.add("case-type-select",`case-type-${typeClass(select.value)}`);};
 categories.forEach(colorCaseType);
 const partners=[...document.querySelectorAll("select[name=partner_name]")];
 const setPartnerRequirement=()=>{const required=categories.some(category=>category.value==="CLS");partners.forEach(partner=>partner.required=required);};
 const contactEmail=(partner)=>{const option=partner.selectedOptions[0];if(!option)return "";const type=String(partner.closest("form")?.querySelector("select[name=loan_type]")?.value||"").toLowerCase();if(type==="local")return "";return option.dataset[`${type}Email`]||option.dataset.partnerEmail||"";};
 partners.forEach(partner=>{
  const form=partner.closest("form"),email=form?.querySelector("input[name=partner_email]");
  const initialContact=contactEmail(partner);let automaticPartnerEmail=email?.dataset.autoPartnerEmail||initialContact;if(email&&email.value.trim()==="")email.value=initialContact;if(email&&email.value===initialContact)automaticPartnerEmail=email.value;
  const refreshEmail=()=>{const next=contactEmail(partner);if(email&&(email.value.trim()===""||email.value===automaticPartnerEmail))email.value=next;automaticPartnerEmail=next;};
  partner.addEventListener("change",refreshEmail);
  form?.querySelector("select[name=loan_type]")?.addEventListener("change",refreshEmail);
 });
 categories.forEach(category=>category.addEventListener("change",()=>{
  categories.forEach(other=>{if(other!==category)other.value=category.value;colorCaseType(other);});
  if(category.value==="local")partners.forEach(partner=>{if(!partner.value)return;partner.value="";const form=partner.closest("form"),email=form?.querySelector("input[name=partner_email]"),notify=form?.querySelector("input[name=partner_notify_email]");if(email)email.value="";if(notify)notify.checked=false;});
  setPartnerRequirement();
 }));
 setPartnerRequirement();
})();
</script>';
if($case&&can_edit())echo '<script src="assets/alma-search-hint.js?v=alma-local-date-20261208" data-status-url="case-live-item-status.php?id='.$id.'" defer></script>';
if($case&&can_edit())echo '<script>
(()=>{
 const line=document.getElementById("case-item-status");if(!line)return;
 const add=(tag,cls,text)=>{const node=document.createElement(tag);if(cls)node.className=cls;if(text!==undefined)node.textContent=text;line.append(node);return node;};
 const displayDate=value=>{if(!value)return "date unavailable";const date=new Date(value);return Number.isNaN(date.getTime())?value:date.toLocaleDateString(undefined,{year:"numeric",month:"short",day:"numeric"});};
 line.hidden=false;line.classList.add("muted");line.textContent="Checking item status in Alma…";
 fetch("case-item-status.php?id='.$id.'",{credentials:"same-origin",headers:{Accept:"application/json"}}).then(async response=>{const result=await response.json();if(!response.ok||!result.ok)throw new Error(result.error||"Unable to verify item status.");return result.data;}).then(status=>{
  line.replaceChildren();line.classList.remove("muted","checked-in","checked-out","checked-out-other-patron","missing");
  if(status.state==="checked_in"){line.classList.add("checked-in");const icon=add("span","patron-item-status-icon checked-in","✓");icon.setAttribute("aria-hidden","true");add("span","","Checked in · "+displayDate(status.checkin_date));}
  else if(status.state==="checked_out"){line.classList.add("checked-out");const icon=add("span","patron-item-status-icon checked-out","!");icon.setAttribute("aria-hidden","true");add("span","","Checked out to the patron on this claim · Due "+displayDate(status.due_date));}
  else if(status.state==="checked_out_other_patron"){line.classList.add("checked-out-other-patron");const icon=add("span","patron-item-status-icon checked-out-other-patron","!");icon.setAttribute("aria-hidden","true");add("span","","Associated with another patron");}
  else if(status.state==="missing"){line.classList.add("missing");const icon=add("span","patron-item-status-icon missing","×");icon.setAttribute("aria-hidden","true");add("span","","Reported missing");}
  else{line.classList.add("muted");line.textContent=status.message||"Alma could not confirm the item status.";}
 }).catch(error=>{line.classList.add("muted");line.textContent=error.message||"Unable to verify item status.";});
})();
</script>';
if($case)echo '<script src="assets/share-link.js?v=permalink-toast-20261204" defer></script>';
if($partnerRequestOverlay!==null)echo claim_search_request_preview_overlay($case,$queueReturn,$partnerRequestOverlay);
render_end();
