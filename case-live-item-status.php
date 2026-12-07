<?php
require __DIR__.'/src/bootstrap.php';
require __DIR__.'/src/alma-search-hint.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

$shareToken=trim((string)($_GET['share']??''));$partnerToken=trim((string)($_GET['partner']??''));$case=null;$publicLink=($shareToken!==''||$partnerToken!=='');
if($shareToken!==''||$partnerToken!==''){
 $shareId=0;$signature='';if(preg_match('/^(\d+)\.([a-f0-9]{64})$/',$shareToken,$matches)){$shareId=(int)$matches[1];$signature=$matches[2];}
 $shareValid=$shareId>0&&strlen(envv('APP_KEY',''))>=32&&hash_equals(hash_hmac('sha256','partner-view:'.$shareId,envv('APP_KEY','')),$signature);
 if($shareValid){$q=db()->prepare('SELECT c.*,i.name institution_name,i.slug institution_slug FROM claims_cases c JOIN institutions i ON i.id=c.institution_id WHERE c.id=? LIMIT 1');$q->execute([$shareId]);$case=$q->fetch()?:null;}
 elseif($partnerToken!==''){$q=db()->prepare("SELECT c.*,i.name institution_name,i.slug institution_slug FROM claims_cases c JOIN institutions i ON i.id=c.institution_id WHERE c.partner_token_hash=? AND c.stage<>'closed' AND (c.partner_token_expires_at IS NULL OR c.partner_token_expires_at>UTC_TIMESTAMP()) LIMIT 1");$q->execute([hash('sha256',$partnerToken)]);$case=$q->fetch()?:null;}
 if(!$case){http_response_code(404);echo json_encode(['ok'=>false,'error'=>'Case not found.']);exit;}
}else{
 require_login();
 $caseId=(int)($_GET['id']??0);$case=$caseId?case_by_id($caseId):null;
 if(!$case){http_response_code(404);echo json_encode(['ok'=>false,'error'=>'Case not found.']);exit;}
 if(!can_edit()){http_response_code(403);echo json_encode(['ok'=>false,'error'=>'Access denied.']);exit;}
}

$barcode=trim((string)($case['item_barcode']??''));
$lookup=$barcode!==''?alma_lookup_item((string)$case['institution_slug'],$barcode):null;
$status=alma_item_checkin_status($case,$lookup);
if(!$publicLink){
 $ownerSlug=(string)($lookup['data']['_alma_member']??'');$owner='';
 if($ownerSlug!==''){
  if($ownerSlug===(string)$case['institution_slug'])$owner=institution_label((string)$case['institution_name']);
  else{
   $ownerQuery=db()->prepare('SELECT name FROM institutions WHERE LOWER(TRIM(slug))=LOWER(TRIM(?)) OR LOWER(TRIM(alma_code))=LOWER(TRIM(?)) LIMIT 1');
   $ownerQuery->execute([$ownerSlug,$ownerSlug]);$ownerValue=$ownerQuery->fetchColumn();
   if($ownerValue!==false)$owner=institution_label((string)$ownerValue);
  }
 }
 $status['search_hint']=alma_search_hint($lookup??[],$owner,$barcode!==''?gmdate(DATE_ATOM):'',$barcode);
}
if(($status['state']??'')==='checked_out_other_patron'){
 if($publicLink){unset($status['other_patron_id'],$status['other_patron_member']);}
 else{
  $otherId=trim((string)($status['other_patron_id']??''));$member=trim((string)($status['other_patron_member']??''));$barcode='';$primaryId=$otherId;
  if($otherId!==''&&$member!==''){
   $userResult=alma_request($member,'/users/'.rawurlencode($otherId).'?user_id_type=all_unique&view=full&expand=none');
   if(!empty($userResult['ok'])&&is_array($userResult['data'])){
    $otherUser=$userResult['data']['user']??$userResult['data'];$primaryId=trim((string)($otherUser['primary_id']??$otherId));$identifiers=$otherUser['user_identifiers']['user_identifier']??[];
    if(isset($identifiers['id_type'])||isset($identifiers['value']))$identifiers=[$identifiers];
    foreach((array)$identifiers as $identifier){if(!is_array($identifier))continue;$type=strtoupper(alma_value($identifier['id_type']??''));if($type==='BARCODE'){$barcode=alma_value($identifier['value']??'');if($barcode!=='')break;}}
   }
  }
  $institution=$member;
  if($member!==''){$q=db()->prepare('SELECT name FROM institutions WHERE LOWER(TRIM(slug))=LOWER(TRIM(?)) OR LOWER(TRIM(alma_code))=LOWER(TRIM(?)) LIMIT 1');$q->execute([$member,$member]);$institution=(string)($q->fetchColumn()?:$member);}
  $status['other_patron']=['barcode_or_id'=>$barcode!==''?$barcode:$primaryId,'institution'=>institution_label($institution)];
  unset($status['other_patron_id'],$status['other_patron_member']);
 }
}
echo json_encode(['ok'=>true,'data'=>$status],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
