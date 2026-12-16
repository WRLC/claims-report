<?php
declare(strict_types=1);
require_once __DIR__.'/action-receipts.php';
require_once __DIR__.'/university-catalog.php';
$claimsEnvFile='/etc/claims-report/claims-report.env';
if(is_readable($claimsEnvFile)){
 foreach(file($claimsEnvFile,FILE_IGNORE_NEW_LINES)?:[] as $line){
  $line=trim($line);if($line===''||str_starts_with($line,'#'))continue;
  if(str_starts_with($line,'export '))$line=substr($line,7);
  $equals=strpos($line,'=');if($equals===false)continue;
  $key=trim(substr($line,0,$equals));if(!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/',$key)||getenv($key)!==false)continue;
  $value=trim(substr($line,$equals+1));
  if(strlen($value)>=2&&(($value[0]==='"'&&$value[strlen($value)-1]==='"')||($value[0]==="'"&&$value[strlen($value)-1]==="'")))$value=substr($value,1,-1);
  putenv($key.'='.$value);$_ENV[$key]=$value;$_SERVER[$key]=$value;
 }
}
$claimsSessionPath=envv('CLAIMS_SESSION_PATH','/var/lib/claims-report/sessions');
if(is_dir($claimsSessionPath)&&is_writable($claimsSessionPath)){
 session_save_path($claimsSessionPath);
 ini_set('session.gc_maxlifetime','604800');
}
session_name('claims_session');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>filter_var(getenv('SESSION_SECURE')?:'false',FILTER_VALIDATE_BOOLEAN),'httponly'=>true,'samesite'=>'Lax']);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
date_default_timezone_set(envv('APP_TIMEZONE','America/New_York'));
function envv(string $key,string $default=''): string { return trim((string)(getenv($key)!==false?getenv($key):$default)); }
function app_set_timezone(mixed $timezone): void {
 $name=is_string($timezone)?trim($timezone):'';
 if($name==='')$name=envv('APP_TIMEZONE','America/New_York');
 try{$zone=new DateTimeZone($name);}catch(Throwable){$zone=new DateTimeZone(envv('APP_TIMEZONE','America/New_York'));}
 date_default_timezone_set($zone->getName());
}
function app_datetime(mixed $value): ?DateTimeImmutable {
 $text=trim((string)$value);if($text==='')return null;
 try{
  if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$text))return new DateTimeImmutable($text,new DateTimeZone(date_default_timezone_get()));
  $hasZone=(bool)preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/i',$text);
  return (new DateTimeImmutable($text,$hasZone?null:new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(date_default_timezone_get()));
 }catch(Throwable){return null;}
}
function app_datetime_timestamp(mixed $value): ?int { $date=app_datetime($value);return $date?->getTimestamp(); }
function app_format_datetime(mixed $value,string $format='M j, Y g:i a'): string { $date=app_datetime($value);return $date?$date->format($format):(trim((string)$value)!==''?(string)$value:'—'); }
function app_url(): string { return rtrim(envv('APP_URL', ''), '/'); }
function partner_share_url(int $caseId): string {
 $key=envv('APP_KEY','');if($caseId<1||strlen($key)<32)return '';
 $signature=hash_hmac('sha256','partner-view:'.$caseId,$key);
 return app_url().'/case.php?share='.$caseId.'.'.$signature;
}
function h(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function institution_label(string $name): string { return strcasecmp(trim($name),'scf')===0?'WRLC':$name; }
function case_type_key(string $type): string { return match(strtolower(trim($type))){'local'=>'local','cls'=>'cls','p2p'=>'p2p','ill'=>'ill',default=>'unconfirmed'}; }
function case_type_label(string $type): string { return match(case_type_key($type)){'local'=>'Local','cls'=>'CLS','p2p'=>'P2P','ill'=>'ILL',default=>'Unconfirmed'}; }
function case_type_badge(string $type): string { $key=case_type_key($type);return '<span class="case-type-pill case-type-'.$key.'">'.h(case_type_label($type)).'</span>'; }
function email_addresses(string $value): array { $emails=array_map('trim',explode(',',$value));return array_values(array_unique(array_filter($emails,static fn(string $email): bool=>$email!==''))); }
function alma_patron_email(array $patron): string {
 $emails=$patron['contact_info']['email']??$patron['contact_info']['emails']['email']??[];
 if(isset($emails['email_address'])||isset($emails['email']))$emails=[$emails];
 $first='';foreach((array)$emails as $email){if(!is_array($email))continue;$address=trim((string)($email['email_address']??$email['email']??''));if($address==='')continue;if($first==='')$first=$address;if(filter_var($email['preferred']??false,FILTER_VALIDATE_BOOLEAN))return $address;}
 return $first;
}
function valid_email_list(string $value,bool $allowEmpty=true): bool {
 $value=trim($value);if($value==='')return $allowEmpty;
 $parts=array_map('trim',explode(',',$value));if(in_array('',$parts,true))return false;
 foreach($parts as $email)if(!filter_var($email,FILTER_VALIDATE_EMAIL))return false;
 return true;
}
function resource_sharing_contact_email(string $partnerLibrary,string $caseType): string {
 $column=resource_sharing_email_key($caseType);
 if($column===''||trim($partnerLibrary)==='')return '';
 $q=db()->prepare('SELECT '.$column.' FROM resource_sharing_contacts WHERE LOWER(TRIM(university))=LOWER(TRIM(?)) AND '.$column.' IS NOT NULL AND TRIM('.$column.')<>\'\' ORDER BY id');$q->execute([$partnerLibrary]);
 return resource_sharing_contact_address_list($q->fetchAll(PDO::FETCH_COLUMN));
}
function db(): PDO { static $p; if(!$p){$dsn=envv('DB_DSN');if(!$dsn)throw new RuntimeException('DB_DSN is not configured.');$p=new PDO($dsn,envv('DB_USER'),envv('DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);$p->exec("SET time_zone = '+00:00'");}return $p; }
function csrf_token(): string { return $_SESSION['csrf']??=bin2hex(random_bytes(32)); }
function csrf_check(): void { if(!hash_equals((string)($_SESSION['csrf']??''),(string)($_POST['_csrf']??''))){http_response_code(400);exit('Request expired. Reload and try again.');} }
function logged_in(): bool { return isset($_SESSION['user']['id']); }
function require_login(): void {
 if(!logged_in()){header('Location: login.php');exit;}
 $now=time();$lastActivity=(int)($_SESSION['last_activity']??0);
 if($lastActivity>0&&$now-$lastActivity>=7200){
  $_SESSION=[];session_regenerate_id(true);
  $_SESSION['flash']=['Your account session expired after two hours without activity. Please sign in again.','error'];
  header('Location: login.php');exit;
 }
 $_SESSION['last_activity']=$now;
 $q=db()->prepare('SELECT u.id,u.institution_id,u.email,u.display_name,u.role,u.active,i.name institution_name,i.slug institution_slug,i.timezone institution_timezone,i.active institution_active,i.search_interval_days FROM users u JOIN institutions i ON i.id=u.institution_id WHERE u.id=? LIMIT 1');
 $q->execute([user()['id']]);$fresh=$q->fetch();
 if(!$fresh||!$fresh['active']||!$fresh['institution_active']){$_SESSION=[];session_destroy();header('Location: login.php');exit;}
 $_SESSION['user']=$fresh;app_set_timezone($fresh['institution_timezone']??null);
}
function require_admin(): void { require_login();if(!can_manage_accounts()){http_response_code(403);exit('Access denied.');} }
function user(): array { return $_SESSION['user']??[]; }
function tenant_id(): int { return (int)(user()['institution_id']??0); }
function is_admin(): bool { return (user()['role']??'')==='admin'; }
function is_super_user(): bool { return (user()['role']??'')==='super_user'; }
function can_manage_all_submissions(): bool { return is_admin()||is_super_user(); }
function can_manage_accounts(): bool { return is_admin(); }
function can_edit(): bool { return in_array(user()['role']??'', ['admin','super_user','user'],true); }
function can_delete_patron_notes(): bool { return can_edit(); }
function is_case_partner_institution(array $case): bool {
 if(can_manage_all_submissions()||(int)($case['institution_id']??0)===tenant_id()||($case['loan_type']??'')!=='CLS')return false;
 $partner=strtolower(trim((string)($case['partner_name']??'')));$institution=strtolower(trim((string)(user()['institution_name']??'')));$label=strtolower(trim(institution_label((string)(user()['institution_name']??''))));
 return $partner!==''&&($partner===$institution||$partner===$label);
}
function can_view_patron_account(array $case): bool { return can_edit(); }
function flash(string $m,string $k='success'): void { $_SESSION['flash']=[$m,$k]; }
function take_flash(): ?array { $f=$_SESSION['flash']??null;unset($_SESSION['flash']);return $f; }
function redirect(string $u='index.php'): never { header('Location: '.$u);exit; }
function event(int $cid,string $type,string $summary,array $detail=[]): void { $q=db()->prepare('INSERT INTO case_events(case_id,actor_user_id,event_type,summary,detail_json) VALUES(?,?,?,?,?)');$q->execute([$cid,user()['id']??null,$type,mb_substr($summary,0,500),$detail?json_encode($detail,JSON_UNESCAPED_UNICODE):null]); }
function case_by_id(int $id): ?array { $sql='SELECT c.*,i.name institution_name,i.slug institution_slug,u.display_name assignee_name FROM claims_cases c JOIN institutions i ON i.id=c.institution_id LEFT JOIN users u ON u.id=c.assigned_to WHERE c.id=?';$params=[$id];if(!can_manage_all_submissions()){$sql.=' AND (c.institution_id=? OR (c.loan_type=\'CLS\' AND LOWER(TRIM(c.partner_name)) IN (LOWER(TRIM(?)),LOWER(TRIM(?)))))';array_push($params,tenant_id(),(string)user()['institution_name'],institution_label((string)user()['institution_name']));}$q=db()->prepare($sql);$q->execute($params);return $q->fetch()?:null; }
function alma_key(string $slug): string { $members=array_filter(array_map('trim',explode(',',envv('ALMA_MEMBERS'))));if(!in_array($slug,$members,true))return '';return envv('ALMA_KEY_'.strtoupper(preg_replace('/[^a-zA-Z0-9]/','_',$slug))); }
function alma_request(string $slug,string $path,string $method='GET',?array $payload=null): array {
 $key=alma_key($slug);if(!$key)return ['ok'=>false,'status'=>0,'data'=>null,'error'=>'Alma API is not configured for this member.'];$url=rtrim(envv('ALMA_BASE_URL','https://api-na.hosted.exlibrisgroup.com/almaws/v1'),'/').$path.(str_contains($path,'?')?'&':'?').'apikey='.rawurlencode($key);$headers=['Accept: application/json'];if($payload!==null)$headers[]='Content-Type: application/json';$tries=0;
 do{$ch=curl_init($url);curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_HTTPHEADER=>$headers,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_MAXREDIRS=>5]);if($payload!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));$body=curl_exec($ch);$err=curl_error($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);$last=['ok'=>$err===''&&$status>=200&&$status<300,'status'=>$status,'data'=>json_decode($body?:'',true),'error'=>$err?:''];if($last['ok']||!in_array($status,[408,429,500,502,503,504],true)||$tries>=2)break;usleep(250000*(2**$tries));$tries++;}while(true);
 if(!$last['ok']&&$last['error']==='')$last['error']=(string)($last['data']['errorList']['error'][0]['errorMessage']??'Alma request failed (HTTP '.$last['status'].').');return $last;
}
/** Run independent Alma GETs concurrently while preserving input order and response shape. */
function alma_requests_parallel(array $requests): array {
 $requests=array_values($requests);$results=array_fill(0,count($requests),['ok'=>false,'status'=>0,'data'=>null,'error'=>'Alma request failed.']);if(!$requests)return $results;
 $pending=[];foreach($requests as $index=>$request){if(alma_key((string)($request['slug']??''))==='')$results[$index]['error']='Alma API is not configured for this member.';else $pending[]=$index;}
 // Keep concurrent lookup fast while avoiding a large burst against Alma's
 // per-key limits. Retry transient failures together instead of serially.
 for($round=0;$pending&&$round<3;$round++){$retry=[];foreach(array_chunk($pending,8) as $batch){$multi=curl_multi_init();$handles=[];
   foreach($batch as $index){$request=$requests[$index];$slug=(string)$request['slug'];$path=(string)$request['path'];$key=alma_key($slug);$url=rtrim(envv('ALMA_BASE_URL','https://api-na.hosted.exlibrisgroup.com/almaws/v1'),'/').$path.(str_contains($path,'?')?'&':'?').'apikey='.rawurlencode($key);$ch=curl_init($url);curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_HTTPHEADER=>['Accept: application/json'],CURLOPT_FOLLOWLOCATION=>true,CURLOPT_MAXREDIRS=>5]);$handles[$index]=$ch;curl_multi_add_handle($multi,$ch);}
   do{$status=curl_multi_exec($multi,$running);if($running)curl_multi_select($multi,0.2);}while($running&&$status===CURLM_OK);
   foreach($handles as $index=>$ch){$body=curl_multi_getcontent($ch);$err=curl_error($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$results[$index]=['ok'=>$err===''&&$http>=200&&$http<300,'status'=>$http,'data'=>json_decode($body?:'',true),'error'=>$err];if(!$results[$index]['ok']&&$err==='')$results[$index]['error']=(string)($results[$index]['data']['errorList']['error'][0]['errorMessage']??'Alma request failed (HTTP '.$http.').');curl_multi_remove_handle($multi,$ch);curl_close($ch);if(!$results[$index]['ok']&&in_array($http,[408,429,500,502,503,504],true)&&$round<2)$retry[]=$index;}
   curl_multi_close($multi);
  }$pending=$retry;if($pending&&$round<2)usleep(250000*(2**$round));}
 return $results;
}
function alma_lookup_user(string $slug,string $id): array {
 $members=array_filter(array_map('trim',explode(',',envv('ALMA_MEMBERS'))));$ordered=[];if($slug!==''&&in_array($slug,$members,true))$ordered[]=$slug;foreach($members as $member)if(!in_array($member,$ordered,true))$ordered[]=$member;$last=['ok'=>false,'status'=>404,'data'=>null,'error'=>'User with identifier '.trim($id).' was not found.'];
 $requests=[];foreach($ordered as $member)$requests[]=['slug'=>$member,'path'=>'/users/'.rawurlencode($id).'?user_id_type=all_unique&view=full&expand=none'];$responses=alma_requests_parallel($requests);
 foreach($ordered as $index=>$member){$r=$responses[$index]??$last;if($r['ok']){if(is_array($r['data']))$r['data']['_alma_member']=$member;return $r;}$last=$r;}
 return ['ok'=>false,'status'=>$last['status']?:404,'data'=>null,'error'=>'User with identifier '.trim($id).' was not found.'];
}
function alma_lookup_item(string $slug,string $barcode): array {
 $input=trim($barcode);$variants=[$input];if(strtoupper(substr($input,-1))!=='X')$variants[]=$input.'X';$withoutX=preg_replace('/x$/i','',$input);if($withoutX!==''&&$withoutX!==$input)$variants[]=$withoutX;$variants=array_values(array_unique($variants));$members=array_filter(array_map('trim',explode(',',envv('ALMA_MEMBERS'))));$ordered=[];if($slug!==''&&in_array($slug,$members,true))$ordered[]=$slug;foreach($members as $member)if(!in_array($member,$ordered,true))$ordered[]=$member;$last=['ok'=>false,'status'=>404,'data'=>null,'error'=>'No items found for barcode '.$input.'.'];
 foreach($ordered as $member)foreach($variants as $candidate){$r=alma_request($member,'/items?item_barcode='.rawurlencode($candidate));if($r['ok']){if(is_array($r['data']))$r['data']['_alma_member']=$member;return $r;}$last=$r;}
 return ['ok'=>false,'status'=>$last['status']?:404,'data'=>null,'error'=>'No items found for barcode '.$input.'.'];
}
function alma_item_checkin_status(array $case,?array $lookup=null): array {
 $barcode=trim((string)($case['item_barcode']??''));if($barcode==='')return ['ok'=>false,'state'=>'unknown','label'=>'Unable to verify','message'=>'This case has no item barcode.'];
 $lookup=$lookup??alma_lookup_item((string)$case['institution_slug'],$barcode);if(!$lookup['ok'])return ['ok'=>false,'state'=>'unknown','label'=>'Unable to verify','message'=>'Alma item lookup failed: '.($lookup['error']??'unknown API error')];
 $item=$lookup['data']['item']??$lookup['data'];if(is_array($item)&&array_is_list($item))$item=$item[0]??[];$data=is_array($item)?($item['item_data']??$item):[];
 $value=static function(mixed $field): string { if(is_array($field))return trim((string)($field['desc']??$field['value']??''));return trim((string)$field); };
 $base=$value($data['base_status']??'');$process=$value($data['process_type']??'');$normalized=strtolower($base);$processNormalized=strtolower($process);$statusText=strtolower(str_replace(['_','-'], ' ', $base.' '.$process));
 $checkinDate='';foreach(['last_return_date','last_return_date_time','last_returned_date','last_checkin_date','last_checkin_date_time','last_check_in_date','checkin_date'] as $dateKey){$checkinDate=$value($data[$dateKey]??'');if($checkinDate!=='')break;}
 if(preg_match('/\\b(missing|lost)\\b/',$statusText))return ['ok'=>true,'state'=>'missing','label'=>'Reported missing','message'=>'Alma reports the item as missing.','base_status'=>$base,'process_type'=>$process,'checkin_date'=>'','member'=>$lookup['data']['_alma_member']??''];
 if(str_contains($processNormalized,'loan')){
  $barcode=strtolower(trim((string)($case['item_barcode']??'')));$caseUser=trim((string)($case['patron_primary_id']??''));
  $loan=alma_item_loan_for_status($lookup);$loanData=$loan['data']??null;
  if(!empty($loan['ok'])&&is_array($loanData)){
   $loanBarcode=strtolower(trim(alma_value($loanData['item_barcode']??$loanData['barcode']??$barcode)));$loanUser=trim(alma_value($loanData['user_id']??$loanData['primary_id']??''));
   if($loanBarcode===$barcode&&$loanUser!==''&&$caseUser!==''){
    if(hash_equals($caseUser,$loanUser))return ['ok'=>true,'state'=>'checked_out','label'=>'Still checked out to this patron','message'=>'Alma shows this item on the patron’s active account.','base_status'=>$base,'process_type'=>$process,'checkin_date'=>'','due_date'=>(string)($loanData['due_date']??''),'member'=>$loan['member']??''];
    return ['ok'=>true,'state'=>'checked_out_other_patron','label'=>'Associated with another patron','message'=>'Alma shows this item is associated with another patron, not the patron on this claim.','base_status'=>$base,'process_type'=>$process,'checkin_date'=>'','due_date'=>(string)($loanData['due_date']??''),'other_patron_id'=>$loanUser,'other_patron_member'=>(string)($loan['member']??'')];
   }
  }
  if($caseUser!=='')foreach(alma_lookup_account_loans($caseUser,(string)$case['institution_slug'],'Active',100) as $accountLoan){$accountBarcode=strtolower(trim((string)($accountLoan['item_barcode']??$accountLoan['barcode']??'')));if($accountBarcode===$barcode)return ['ok'=>true,'state'=>'checked_out','label'=>'Still checked out to this patron','message'=>'Alma shows this item on the patron’s active account.','base_status'=>$base,'process_type'=>$process,'checkin_date'=>'','due_date'=>(string)($accountLoan['due_date']??''),'member'=>$accountLoan['_alma_member']??''];}
  return ['ok'=>false,'state'=>'unknown','label'=>'Unable to verify patron','message'=>'Alma reports that the item is on loan but could not confirm which patron has it.','base_status'=>$base,'process_type'=>$process,'checkin_date'=>'','member'=>$lookup['data']['_alma_member']??''];
 }
 if(in_array(strtolower($base),['1','in place','item in place'],true))return ['ok'=>true,'state'=>'checked_in','label'=>'Checked in','message'=>'Alma reports the item is in place.','base_status'=>$base,'process_type'=>$process,'checkin_date'=>$checkinDate,'member'=>$lookup['data']['_alma_member']??''];
 if($base!==''||$process!=='')return ['ok'=>true,'state'=>'not_confirmed','label'=>'Not confirmed checked in','message'=>'Alma reports a status other than “Item in place”.','base_status'=>$base,'process_type'=>$process,'member'=>$lookup['data']['_alma_member']??''];
 return ['ok'=>false,'state'=>'unknown','label'=>'Unable to verify','message'=>'Alma returned the item record without a check-in status.'];
}
function alma_lookup_loans(string $patronId,string $preferredMember=''): array {
 $members=array_filter(array_map('trim',explode(',',envv('ALMA_MEMBERS'))));$ordered=[];if($preferredMember&&in_array($preferredMember,$members,true))$ordered[]=$preferredMember;foreach($members as $member)if(!in_array($member,$ordered,true))$ordered[]=$member;
 foreach($ordered as $member){$out=[];$total=null;for($offset=0;$offset<1000;$offset+=100){$r=alma_request($member,'/users/'.rawurlencode($patronId).'/loans?user_id_type=all_unique&limit=100&offset='.$offset.'&order_by=id&direction=ASC&loan_status=Active');if(!$r['ok']||!is_array($r['data']))break;$loans=$r['data']['item_loan']??[];if(isset($loans['loan_id']))$loans=[$loans];$page=(array)$loans;foreach($page as $loan)if(is_array($loan)){$loan['_alma_member']=$member;$out[]=$loan;}if($total===null&&isset($r['data']['total_record_count']))$total=(int)$r['data']['total_record_count'];if(count($page)<100||($total!==null&&$offset+count($page)>=$total))break;}if($out)return $out;}
 return [];
}
function alma_lookup_linked_accounts(array $patron,string $homeMember): array {
 $homeId=trim((string)($patron['primary_id']??''));if($homeId==='')return [];
 $accounts=[['institution'=>$homeMember,'primary_id'=>$homeId,'is_home'=>true]];
 $sourceLinkId=alma_value($patron['source_link_id']??$patron['linking_id']??'');
 if($sourceLinkId===''||$homeMember==='')return $accounts;
 $sourceCode=alma_value($patron['source_institution_code']??'');
 if($sourceCode===''){
  $q=db()->prepare('SELECT alma_code,name FROM institutions WHERE slug=? LIMIT 1');$q->execute([$homeMember]);$row=$q->fetch()?:[];
  $sourceCode=trim((string)($row['alma_code']??''));
  if($sourceCode===''||strcasecmp($sourceCode,$homeMember)===0||!str_contains(strtoupper($sourceCode),'WRLC')){
   $sourceCode=['au'=>'01WRLC_AMU','cua'=>'01WRLC_CAA','udc'=>'01WRLC_DOC','gallaudet'=>'01WRLC_GAL','gmu'=>'01WRLC_GML','georgetown'=>'01WRLC_GUNIV','gw'=>'01WRLC_GWA','howard'=>'01WRLC_HOW','marymount'=>'01WRLC_MAR','scf'=>'01WRLC_SCF'][$homeMember]??$sourceCode;
  }
 }
 if($sourceCode==='')return $accounts;
 $members=array_filter(array_map('trim',explode(',',envv('ALMA_MEMBERS'))));
 $lookupMembers=array_values(array_filter($members,static fn($member)=>$member!==$homeMember));$paths=[];foreach($lookupMembers as $member)$paths[]=['slug'=>$member,'path'=>'/users/'.rawurlencode($sourceLinkId).'?source_institution_code='.rawurlencode($sourceCode)];$linkedResults=alma_requests_parallel($paths);
 foreach($lookupMembers as $index=>$member){
  $result=$linkedResults[$index]??[];
  if(!$result['ok']||!is_array($result['data']))continue;
  $linked=$result['data'];$linkedId=trim((string)($linked['primary_id']??''));
  if($linkedId==='')continue;
  $linked['_alma_member']=$member;$linked['_alma_linked_from']=$homeMember;
  $accounts[]=['institution'=>$member,'primary_id'=>$linkedId,'is_home'=>false,'user'=>$linked];
 }
 return $accounts;
}
function alma_lookup_account_loans(string $patronId,string $member,string $loanStatus='Active',int $maxRows=1000): array {
 if($patronId===''||$member==='')return [];
 $loanStatus=in_array(strtolower($loanStatus),['active','complete'],true)?ucfirst(strtolower($loanStatus)):'Active';$maxRows=max(1,min(1000,$maxRows));
 $out=[];$total=null;
 for($offset=0;$offset<$maxRows;$offset+=100){
  $r=alma_request($member,'/users/'.rawurlencode($patronId).'/loans?user_id_type=all_unique&limit=100&offset='.$offset.'&order_by=id&direction='.($loanStatus==='Complete'?'DESC':'ASC').'&loan_status='.$loanStatus);
  if(!$r['ok']||!is_array($r['data']))break;
  $loans=$r['data']['item_loan']??[];if(isset($loans['loan_id']))$loans=[$loans];$page=(array)$loans;
  foreach($page as $loan)if(is_array($loan)){$loan['_alma_member']=$member;$loan['_alma_primary_id']=$patronId;$out[]=$loan;}
  if($total===null&&isset($r['data']['total_record_count']))$total=(int)$r['data']['total_record_count'];
  if(count($page)<100||($total!==null&&$offset+count($page)>=$total))break;
 }
 return $out;
}
function alma_lookup_patron_network_loans(array $patron,string $homeMember,string $loanStatus='Active',int $maxRows=1000): array {
 $accounts=alma_lookup_linked_accounts($patron,$homeMember);$requests=[];$maxRows=max(1,min(1000,$maxRows));$status=in_array(strtolower($loanStatus),['active','complete'],true)?ucfirst(strtolower($loanStatus)):'Active';
 $pageSize=min(100,$maxRows);foreach($accounts as $account)$requests[]=['slug'=>(string)$account['institution'],'path'=>'/users/'.rawurlencode((string)$account['primary_id']).'/loans?user_id_type=all_unique&limit='.$pageSize.'&offset=0&order_by=id&direction='.($status==='Complete'?'DESC':'ASC').'&loan_status='.$status];
 $responses=alma_requests_parallel($requests);$out=[];$totals=[];foreach($accounts as $index=>$account){$r=$responses[$index]??[];if(empty($r['ok'])||!is_array($r['data'])){$totals[$index]=0;continue;}$loans=$r['data']['item_loan']??[];if(isset($loans['loan_id']))$loans=[$loans];foreach((array)$loans as $loan)if(is_array($loan)){$loan['_alma_member']=$account['institution'];$loan['_alma_primary_id']=$account['primary_id'];$out[]=$loan;}$totals[$index]=min($maxRows,(int)($r['data']['total_record_count']??count((array)$loans)));}
 for($offset=$pageSize;$offset<$maxRows;$offset+=$pageSize){$more=[];$owners=[];foreach($accounts as $index=>$account)if($offset<$totals[$index]){$more[]=['slug'=>(string)$account['institution'],'path'=>'/users/'.rawurlencode((string)$account['primary_id']).'/loans?user_id_type=all_unique&limit='.$pageSize.'&offset='.$offset.'&order_by=id&direction='.($status==='Complete'?'DESC':'ASC').'&loan_status='.$status];$owners[]=$index;}if(!$more)break;$pages=alma_requests_parallel($more);foreach($owners as $i=>$owner){$r=$pages[$i]??[];if(empty($r['ok'])||!is_array($r['data']))continue;$loans=$r['data']['item_loan']??[];if(isset($loans['loan_id']))$loans=[$loans];$account=$accounts[$owner];foreach((array)$loans as $loan)if(is_array($loan)){$loan['_alma_member']=$account['institution'];$loan['_alma_primary_id']=$account['primary_id'];$out[]=$loan;}}}
 return $out;
}
function alma_item_loan_for_status(array $itemLookup): array {
 $item=$itemLookup['data']['item']??$itemLookup['data']??[];
 if(is_array($item)&&array_is_list($item))$item=$item[0]??[];
 if(!is_array($item))return ['ok'=>false,'data'=>null];
 $itemData=$item['item_data']??$item;
 $mmsId=trim((string)($item['bib_data']['mms_id']??$itemData['mms_id']??''));
 $holdingId=trim((string)($item['holding_data']['holding_id']??$itemData['holding_id']??''));
 $itemId=trim((string)($item['item_data']['pid']??$item['pid']??''));
 $member=(string)($itemLookup['data']['_alma_member']??'');
 if($mmsId===''||$holdingId===''||$itemId===''||$member==='')return ['ok'=>false,'data'=>null];
 $path='/bibs/'.rawurlencode($mmsId).'/holdings/'.rawurlencode($holdingId).'/items/'.rawurlencode($itemId).'/loans?limit=10&offset=0&loan_status=Active';
 $result=alma_request($member,$path);
 if(!$result['ok']||!is_array($result['data']))return ['ok'=>false,'data'=>null];
 $loans=$result['data']['item_loan']??$result['data']['loan']??$result['data'];
 if(isset($loans['loan_id'])||isset($loans['user_id']))$loans=[$loans];
 foreach((array)$loans as $loan)if(is_array($loan))return ['ok'=>true,'data'=>$loan,'member'=>$member];
 return ['ok'=>true,'data'=>null,'member'=>$member];
}
function alma_case_patron_item_status(array $case): array {
 $status=alma_item_checkin_status($case);
 return ['state'=>(string)($status['state']??'unknown'),'checkin_date'=>(string)($status['checkin_date']??''),'due_date'=>(string)($status['due_date']??''),'message'=>(string)($status['message']??'Alma could not confirm the item status.')];
}
function alma_value(mixed $value): string { if(is_array($value))return trim((string)($value['value']??$value['code']??$value['desc']??''));return trim((string)$value); }
function alma_case_item_field(array $record,array $names): mixed { foreach($record as $key=>$value)if(is_string($key)&&in_array(strtolower($key),$names,true))return $value;return null; }
function alma_case_field_text(mixed $value): string { if(is_array($value)){ $parts=[];foreach($value as $entry)$parts[]=alma_case_field_text($entry);return implode(' ',$parts); }return trim((string)$value); }
function alma_item_policy_location_text(array $item,array $loan=[]): string {
 $itemData=$item['item_data']??$item;$loanData=$loan['item_data']??$loan;
 $policy=alma_case_item_field(is_array($itemData)?$itemData:[],['policy','item_policy','policy_code']);if($policy===null)$policy=alma_case_item_field(is_array($loanData)?$loanData:[],['policy','item_policy','policy_code']);
 $location=alma_case_item_field(is_array($itemData)?$itemData:[],['location','location_code','item_location']);if($location===null)$location=alma_case_item_field(is_array($loanData)?$loanData:[],['location','location_code','item_location']);
 return strtolower(alma_case_field_text($policy).' '.alma_case_field_text($location));
}
function alma_item_case_type(array $item,array $loan=[]): ?string {
 $text=alma_item_policy_location_text($item,$loan);
 if(preg_match('/illiad|(?:^|[^a-z0-9])ill(?:$|[^a-z0-9])/i',$text))return 'ILL';
 if(preg_match('/suny|(?:^|[^a-z0-9])p2p(?:$|[^a-z0-9])/i',$text))return 'P2P';
 return null;
}
function alma_find_item_institution(mixed $record): string {
 if(!is_array($record))return '';
 foreach($record as $key=>$value)if(is_string($key)&&in_array(strtolower($key),['institution','institution_name','institution_code'],true)){
  if(is_array($value)){foreach(['name','desc','description','value','code'] as $part)if(isset($value[$part])&&!is_array($value[$part])&&trim((string)$value[$part])!=='')return trim((string)$value[$part]);}
  elseif(trim((string)$value)!=='')return trim((string)$value);
 }
 foreach($record as $value)if(is_array($value)){$found=alma_find_item_institution($value);if($found!=='')return $found;}
 return '';
}
function alma_item_partner_university(array $item,array $loan=[]): string {
 $records=[$item['item_data']??null,$item,$loan['item_data']??null,$loan];
 $value='';foreach($records as $record){$candidate=alma_find_item_institution($record);if($candidate!==''){$value=$candidate;break;}}
 if($value==='')return '';
 if(($directoryName=resource_sharing_directory_name($value))!==null)return $directoryName;
 $q=db()->prepare('SELECT name FROM institutions WHERE active=1 AND (LOWER(TRIM(name))=LOWER(TRIM(?)) OR LOWER(TRIM(slug))=LOWER(TRIM(?)) OR LOWER(TRIM(alma_code))=LOWER(TRIM(?))) LIMIT 1');$q->execute([$value,$value,$value]);$name=$q->fetchColumn();if($name){$contact=db()->prepare('SELECT university FROM resource_sharing_contacts WHERE LOWER(TRIM(university))=LOWER(TRIM(?)) ORDER BY id LIMIT 1');$contact->execute([(string)$name]);$contactName=$contact->fetchColumn();return $contactName?(string)$contactName:(string)$name;}
 $labels=['au'=>'American University','cua'=>'Catholic University of America','gallaudet'=>'Gallaudet University','gmu'=>'George Mason University','georgetown'=>'Georgetown University','gw'=>'George Washington University','howard'=>'Howard University','marymount'=>'Marymount University','trinitydc'=>'Trinity Washington University','udc'=>'University of the District of Columbia'];$aliases=['AU'=>'au','AU LAW'=>'au','CU'=>'cua','CU LAW'=>'cua','GA'=>'gallaudet','GM'=>'gmu','GT'=>'georgetown','GT LAW'=>'georgetown','GW'=>'gw','GW HIM'=>'gw','GW LAW'=>'gw','HU'=>'howard','HU LOUIS'=>'howard','HU LAW'=>'howard','MU'=>'marymount','TU'=>'trinitydc','UDC'=>'udc','UDC LAW'=>'udc'];$slug=$aliases[strtoupper($value)]??'';
 if($slug!==''){$q=db()->prepare('SELECT name FROM institutions WHERE active=1 AND LOWER(TRIM(slug))=LOWER(TRIM(?)) LIMIT 1');$q->execute([$slug]);$name=$q->fetchColumn();if($name)return (string)$name;}
 $q=db()->prepare('SELECT university FROM resource_sharing_contacts WHERE LOWER(TRIM(university))=LOWER(TRIM(?)) ORDER BY id LIMIT 1');$q->execute([$value]);$name=$q->fetchColumn();if($name)return (string)$name;
 if($slug!==''&&isset($labels[$slug])){$q->execute([$labels[$slug]]);$name=$q->fetchColumn();if($name)return (string)$name;return $labels[$slug];}
 return $value;
}
function alma_classify_loan_evidence(string $homeMember,string $itemMember,bool $requestIdPresent,bool $requestLookupOk,bool $hasResourceSharing,string $profileType): array {
 $profile=strtoupper(trim($profileType));$category=null;$reason='Alma did not provide enough information to confirm the loan category.';
 if($requestIdPresent&&!$requestLookupOk){if($homeMember!==''&&$itemMember!==''&&strcasecmp($homeMember,$itemMember)!==0)return ['category'=>'CLS','status'=>'confirmed','reason'=>'The loan is attached to a patron account at another configured WRLC institution.','is_resource_sharing'=>null];return ['category'=>null,'status'=>'unresolved','reason'=>'The related Alma request could not be verified.','is_resource_sharing'=>null];}
 if($hasResourceSharing){
  if($profile==='NCIP_P2P'){$category='P2P';$reason='The linked Alma Resource Sharing partner uses the NCIP P2P profile.';}
  elseif($profile==='FULFILLMENT_NETWORK'&&$homeMember!==''&&$itemMember!==''&&strcasecmp($homeMember,$itemMember)!==0){$category='CLS';$reason='The linked Alma request uses the Fulfillment Network profile and the item record belongs to another configured Alma institution.';}
  elseif(in_array($profile,['EMAIL','ART_EMAIL','BLDSS','RAPID','INNREACH'],true)){$category='ILL';$reason='The linked Alma Resource Sharing request uses a traditional external lending profile.';}
  else $reason='The linked Alma Resource Sharing workflow does not identify P2P, ILL, or CLS unambiguously.';
 }elseif($homeMember!==''&&$itemMember!==''){
  if(strcasecmp($homeMember,$itemMember)===0){$category='local';$reason='The loaned item is owned by the patron’s home Alma institution and no Resource Sharing request is linked.';}
  else{$category='CLS';$reason='The loan is attached to a patron account at another configured WRLC institution.';}
 }
 return ['category'=>$category,'status'=>$category===null?'unresolved':'confirmed','reason'=>$reason,'is_resource_sharing'=>$hasResourceSharing];
}
function alma_match_partner_institution(array $institutions,string $member='',array $partnerDetails=[]): ?array {
 $needles=[];foreach([$member,$partnerDetails['name']??''] as $candidate){$value=mb_strtolower(trim(alma_value($candidate)));if($value!=='')$needles[$value]=true;}
 foreach($institutions as $institution){$aliases=[(string)($institution['slug']??''),(string)($institution['alma_code']??''),(string)($institution['name']??'')];foreach($aliases as $alias){$normalized=mb_strtolower(trim($alias));if($normalized!==''&&isset($needles[$normalized]))return $institution;}}
 return null;
}
function alma_mapped_partner_institution(array $institutions,string $partnerCode): ?array {
 $mapping=json_decode(envv('ALMA_PARTNER_INSTITUTION_MAP','{}'),true);if(!is_array($mapping)||$partnerCode===''||!isset($mapping[$partnerCode]))return null;
 $slug=mb_strtolower(trim((string)$mapping[$partnerCode]));foreach($institutions as $institution)if(mb_strtolower(trim((string)($institution['slug']??'')))===$slug)return $institution;
 return null;
}
function alma_partner_contact_email(array $partner): string {
 $contacts=$partner['contact_info']['emails']['email']??[];if(isset($contacts['email_address'])||isset($contacts['email']))$contacts=[$contacts];$choices=[];
 foreach((array)$contacts as $contact){if(!is_array($contact))continue;$email=trim((string)($contact['email_address']??$contact['email']??''));if(!filter_var($email,FILTER_VALIDATE_EMAIL))continue;$type=strtolower(alma_value($contact['email_types']['email_type']??$contact['email_type']??''));$description=strtolower(trim((string)($contact['description']??'')));$score=(str_contains($type,'claim')||str_contains($description,'claim'))?0:((str_contains($type,'general')||str_contains($description,'resource sharing')||str_contains($description,'ill'))?1:2);$choices[]=[$score,$email];}
 if(!$choices)return '';
 usort($choices,static fn(array $a,array $b): int=>$a[0]<=>$b[0]);return $choices[0][1];
}
function alma_classify_selected_loan(string $patronId,string $homeMember,array $loan,array $item,string $loanMember='',string $loanPatronId='',?array $prefetchedRequest=null,?array $prefetchedPartner=null): array {
 $requestId=alma_value($loan['request_id']??'');$requestIdPresent=$requestId!=='';$requestOk=false;$hasResourceSharing=false;$request=[];$partner=[];$profile='';
 $requestMember=$loanMember?:$homeMember;$requestPatronId=$loanPatronId?:$patronId;
 if($requestIdPresent){$requestResult=$prefetchedRequest??alma_request($requestMember,'/users/'.rawurlencode($requestPatronId).'/requests/'.rawurlencode($requestId));$requestOk=$requestResult['ok']&&is_array($requestResult['data']);if($requestOk){$request=$requestResult['data'];$resourceSharing=$request['resource_sharing']??[];$hasResourceSharing=is_array($resourceSharing)?!empty($resourceSharing):trim((string)$resourceSharing)!=='';}}
 $resourceSharing=$request['resource_sharing']??[];$partnerCode=alma_value(is_array($resourceSharing)?($resourceSharing['partner']??''):'');
 if($hasResourceSharing&&$partnerCode!==''){$partnerResult=$prefetchedPartner??alma_request($requestMember,'/partners/'.rawurlencode($partnerCode));if($partnerResult['ok']&&is_array($partnerResult['data'])){$partner=$partnerResult['data']['partner']??$partnerResult['data'];$details=$partner['partner_details']??[];$profile=alma_value($details['profile_details']['profile_type']??'');}}
 $itemMember=(string)($item['_alma_member']??$item['item_data']['_alma_member']??'');
 $classification=alma_classify_loan_evidence($homeMember,$itemMember,$requestIdPresent,$requestOk,$hasResourceSharing,$profile);
 $configured=json_decode(envv('ALMA_PARTNER_CASE_TYPES','{}'),true);if(is_array($configured)&&$partnerCode!==''&&isset($configured[$partnerCode])){$mapped=strtoupper(trim((string)$configured[$partnerCode]));if(in_array($mapped,['LOCAL','CLS','P2P','ILL'],true)){$classification['category']=$mapped==='LOCAL'?'local':$mapped;$classification['status']='confirmed';$classification['reason']='The Alma partner has an explicit ALMA_PARTNER_CASE_TYPES configuration.';}}
 $itemType=alma_item_case_type($item,$loan);if($itemType!==null){$classification['category']=$itemType;$classification['status']='confirmed';$classification['reason']='The Alma item Policy or Location identifies this as '.$itemType.'.';}
 $itemInstitution=alma_item_partner_university($item,$loan);
 $institutions=db()->query('SELECT id,slug,name,alma_code,partner_email FROM institutions WHERE active=1')->fetchAll();$details=$partner['partner_details']??[];$partnerMatchDetails=$details;
 $matched=null;
 if($classification['category']!=='local'){
  if($classification['category']==='CLS'){$matched=alma_match_partner_institution($institutions,$itemMember,[]);if(!$matched)$matched=alma_mapped_partner_institution($institutions,$partnerCode);if(!$matched)$matched=alma_match_partner_institution($institutions,'',$partnerMatchDetails);}
  else $matched=alma_match_partner_institution($institutions,'',$partnerMatchDetails);
  if(!$matched)$matched=alma_mapped_partner_institution($institutions,$partnerCode);
  if(!$matched&&$itemMember!==''&&strcasecmp($itemMember,$homeMember)!==0)$matched=alma_match_partner_institution($institutions,$itemMember,[]);
 }
 if($matched&&strcasecmp((string)$matched['slug'],$homeMember)===0)$matched=null;
 $partnerEmail=$matched?trim((string)($matched['partner_email']??'')):'';if(!filter_var($partnerEmail,FILTER_VALIDATE_EMAIL))$partnerEmail=$matched?alma_partner_contact_email($partner):'';
 $partnerName=$matched?(string)$matched['name']:'';
 if($classification['category']==='ILL')$partnerName=$itemInstitution!==''?$itemInstitution:'ILL';
 elseif($classification['category']==='P2P')$partnerName=$itemInstitution!==''?$itemInstitution:(str_contains(alma_item_policy_location_text($item,$loan),'suny')?'SUNY':'P2P');
 $resourceSharingEmail=resource_sharing_contact_email($partnerName,(string)($classification['category']??''));if($resourceSharingEmail!=='')$partnerEmail=$resourceSharingEmail;
 $itemInstitutionMatched=false;if($itemInstitution!==''){$q=db()->prepare('SELECT 1 FROM institutions WHERE active=1 AND LOWER(TRIM(name))=LOWER(TRIM(?)) UNION ALL SELECT 1 FROM resource_sharing_contacts WHERE LOWER(TRIM(university))=LOWER(TRIM(?)) LIMIT 1');$q->execute([$itemInstitution,$itemInstitution]);$itemInstitutionMatched=resource_sharing_directory_name($itemInstitution)!==null||(bool)$q->fetchColumn();}
 $lendingIdentifier=$itemMember!==''?$itemMember:$partnerCode;
 if($classification['category']!==null&&$classification['category']!=='local'&&!$matched&&!$itemInstitutionMatched)$classification['reason'].=' The lending institution could not be matched to an active Partner Library.';
 return ['category'=>$classification['category'],'status'=>$classification['status'],'reason'=>$classification['reason'],'is_resource_sharing'=>$classification['is_resource_sharing'],'lending_identifier'=>$lendingIdentifier,'partner_code'=>$partnerCode,'partner_name'=>$partnerName,'partner_email'=>$partnerEmail,'partner_matched'=>(bool)$matched||$itemInstitutionMatched];
}
function alma_classify_patron_loans(array $patron,string $homeMember,array $loans): array {
 $homeId=trim((string)($patron['primary_id']??''));$itemRequests=[];$requestRequests=[];$requestOwners=[];$itemOwners=[];$items=[];$requestResults=[];
 // Item and request calls depend only on each loan, so submit the whole set
 // together. This removes the per-loan network round trips from the form wait.
 foreach($loans as $index=>$loan){if(!is_array($loan))continue;$loanMember=(string)($loan['_alma_member']??$homeMember);$loanId=(string)($loan['_alma_primary_id']??$homeId);$barcode=trim((string)($loan['item_barcode']??''));$item=['_alma_member'=>$loanMember];
  $items[$index]=['item'=>$item,'member'=>$loanMember,'barcode'=>$barcode];
  if($barcode!==''&&$loanMember!==''){$itemOwners[$index]=count($itemRequests);$itemRequests[]=['slug'=>$loanMember,'path'=>'/items?item_barcode='.rawurlencode($barcode)];}
  $requestId=alma_value($loan['request_id']??'');if($requestId!==''){$requestOwners[]=$index;$requestRequests[]=['slug'=>$loanMember?:$homeMember,'path'=>'/users/'.rawurlencode($loanId).'/requests/'.rawurlencode($requestId)];}
 }
 $allResults=alma_requests_parallel(array_merge($itemRequests,$requestRequests));$requestOffset=count($itemRequests);$fallbackRequests=[];$fallbackOwners=[];$fallbackMembers=[];$configuredMembers=array_values(array_filter(array_map('trim',explode(',',envv('ALMA_MEMBERS')))));
 foreach($items as $index=>$meta){$item=$meta['item'];if(isset($itemOwners[$index])){$result=$allResults[$itemOwners[$index]]??[];if(!empty($result['ok'])&&is_array($result['data'])){$data=$result['data']['item']??$result['data'];if(is_array($data)&&array_is_list($data))$data=$data[0]??[];if(!is_array($data))$data=[];$data['_alma_member']=$meta['member'];$item=$data;}else{$orderedMembers=[];if(in_array($meta['member'],$configuredMembers,true))$orderedMembers[]=$meta['member'];foreach($configuredMembers as $member)if(!in_array($member,$orderedMembers,true))$orderedMembers[]=$member;$variants=[$meta['barcode']];if(strtoupper(substr($meta['barcode'],-1))!=='X')$variants[]=$meta['barcode'].'X';$withoutX=preg_replace('/x$/i','',$meta['barcode']);if($withoutX!==''&&$withoutX!==$meta['barcode'])$variants[]=$withoutX;$variants=array_values(array_unique($variants));foreach($orderedMembers as $member)foreach($variants as $candidate){if($member===$meta['member']&&$candidate===$meta['barcode'])continue;$fallbackOwners[]= $index;$fallbackMembers[]=$member;$fallbackRequests[]=['slug'=>$member,'path'=>'/items?item_barcode='.rawurlencode($candidate)];}}}$items[$index]['resolved']=$item;}
 $fallbackResults=alma_requests_parallel($fallbackRequests);$resolvedFallback=[];foreach($fallbackOwners as $position=>$owner){if(isset($resolvedFallback[$owner]))continue;$result=$fallbackResults[$position]??[];if(empty($result['ok'])||!is_array($result['data']))continue;$item=$result['data']['item']??$result['data'];if(is_array($item)&&array_is_list($item))$item=$item[0]??[];if(!is_array($item))$item=[];$item['_alma_member']=$fallbackMembers[$position];$resolvedFallback[$owner]=$item;}
 foreach($resolvedFallback as $owner=>$item)$items[$owner]['resolved']=$item;
 foreach($requestOwners as $position=>$owner)$requestResults[$owner]=$allResults[$requestOffset+$position]??['ok'=>false,'data'=>null];
 $partnerRequests=[];$partnerOwners=[];foreach($requestResults as $owner=>$result){if(empty($result['ok'])||!is_array($result['data']))continue;$resourceSharing=$result['data']['resource_sharing']??[];$partnerCode=alma_value(is_array($resourceSharing)?($resourceSharing['partner']??''):'');if($partnerCode==='')continue;$loan=$loans[$owner];$member=(string)($loan['_alma_member']??$homeMember);$partnerRequests[]=['slug'=>$member,'path'=>'/partners/'.rawurlencode($partnerCode)];$partnerOwners[]=$owner;}
 $partnerResults=alma_requests_parallel($partnerRequests);$partners=[];foreach($partnerOwners as $position=>$owner)$partners[$owner]=$partnerResults[$position]??['ok'=>false,'data'=>null];
 foreach($loans as $index=>$loan){if(!is_array($loan))continue;$loanMember=(string)($loan['_alma_member']??$homeMember);$loanId=(string)($loan['_alma_primary_id']??$homeId);$item=$items[$index]['resolved']??['_alma_member'=>$loanMember];
  $classification=alma_classify_selected_loan($homeId,$homeMember,$loan,$item,$loanMember,$loanId,$requestResults[$index]??null,$partners[$index]??null);
  $category=$classification['category'];
  if($loanMember!==''&&$homeMember!==''&&strcasecmp($loanMember,$homeMember)!==0&&!in_array($category,['P2P','ILL'],true))$category='CLS';
  $classification['category']=$category;
  $partnerName=(string)($classification['partner_name']??'');$contactEmail=resource_sharing_contact_email($partnerName,(string)($category??''));
  $loans[$index]['_claims_case_type']=$category??'unconfirmed';
  $loans[$index]['_claims_classification_status']=$category!==null?'confirmed':($classification['status']??'unresolved');
  $loans[$index]['_claims_partner_name']=$partnerName;
  $loans[$index]['_claims_partner_email']=$contactEmail!==''?$contactEmail:(string)($classification['partner_email']??'');
  $loans[$index]['_claims_case_reason']=(string)($classification['reason']??'');
  $loans[$index]['_claims_lending_identifier']=(string)($classification['lending_identifier']??'');
  $loans[$index]['_claims_partner_code']=(string)($classification['partner_code']??'');
  $loans[$index]['_claims_partner_matched']=(bool)($classification['partner_matched']??false);
  $itemData=$item['item_data']??$item;$bibData=$item['bib_data']??[];
  $loans[$index]['_claims_item_title']=(string)($bibData['title']??$itemData['title']??$loan['title']??'');
  $loans[$index]['_claims_item_author']=(string)($bibData['author']??$itemData['author']??$loan['author']??'');
  $loans[$index]['_claims_item_mms_id']=(string)($bibData['mms_id']??$itemData['mms_id']??'');
 }
 return $loans;
}
function alma_lookup_loan(string $patronId,string $barcode,string $preferredMember='',string $loanMember='',string $loanPrimaryId=''): ?array {
 $loans=$loanMember!==''&&$loanPrimaryId!==''?alma_lookup_account_loans($loanPrimaryId,$loanMember):alma_lookup_loans($patronId,$preferredMember);
 foreach($loans as $loan)if(strcasecmp((string)($loan['item_barcode']??''),trim($barcode))===0)return $loan;
 return null;
}
function alma_append_claim_note(array $case,string $note): array { return case_receipt_alma_note($case,$note); }
function alma_append_claim_note_untracked(array $case,string $note): array {
 if(!filter_var(envv('ALMA_ENABLE_NOTE_UPDATES','false'),FILTER_VALIDATE_BOOLEAN))return ['ok'=>false,'skipped'=>true,'error'=>'Alma note updates are disabled by configuration.'];
 $note=mb_substr($note,0,2000);$path='/users/'.rawurlencode((string)$case['patron_primary_id']).'?user_id_type=all_unique&view=full&expand=none';$slug=(string)$case['institution_slug'];
 $got=alma_request($slug,$path);if(!$got['ok']||!is_array($got['data']))return ['ok'=>false,'error'=>'Could not read the full Alma user record before updating the note: '.($got['error']??'unknown API error')];
 $record=$got['data'];$notes=$record['user_note']??$record['user_notes']['user_note']??[];if(isset($notes['note_text']))$notes=[$notes];if(!is_array($notes))$notes=[];
 foreach($notes as $existing)if(is_array($existing)&&($existing['note_text']??null)===$note)return ['ok'=>true,'already_present'=>true];
 $notes[]=['note_type'=>['value'=>envv('ALMA_CLAIMS_NOTE_TYPE','OTHER')],'note_text'=>$note,'user_viewable'=>false,'popup_note'=>false,'segment_type'=>'Internal'];$record['user_note']=$notes;unset($record['user_notes']);
 $saved=alma_request($slug,$path,'PUT',$record);if(!$saved['ok'])return ['ok'=>false,'error'=>'Alma rejected the user note update: '.($saved['error']??'unknown API error')];
 $verify=alma_request($slug,$path);if(!$verify['ok']||!is_array($verify['data']))return ['ok'=>false,'error'=>'Alma accepted the update but the note could not be verified: '.($verify['error']??'unknown API error')];
 $savedNotes=$verify['data']['user_note']??$verify['data']['user_notes']['user_note']??[];if(isset($savedNotes['note_text']))$savedNotes=[$savedNotes];foreach((array)$savedNotes as $savedNote)if(is_array($savedNote)&&($savedNote['note_text']??null)===$note)return ['ok'=>true];
 return ['ok'=>false,'error'=>'Alma accepted the update, but the requested note was not present when the patron record was read back.'];
}
function alma_delete_user_note(string $slug,string $patronId,array $record,string $noteKey): array {
 if(!filter_var(envv('ALMA_ENABLE_NOTE_UPDATES','false'),FILTER_VALIDATE_BOOLEAN))return ['ok'=>false,'error'=>'Alma note updates are disabled by configuration.'];
 $notes=$record['user_note']??$record['user_notes']['user_note']??[];if(isset($notes['note_text']))$notes=[$notes];if(!is_array($notes))$notes=[];
 $target=null;$matchingCount=0;foreach($notes as $index=>$note)if(is_array($note)&&hash('sha256',json_encode($note,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE))===$noteKey){$matchingCount++;if($target===null)$target=$index;}
 if($target===null)return ['ok'=>false,'error'=>'That patron note has changed or was already deleted. Reload the patron record and try again.'];
 unset($notes[$target]);$notes=array_values($notes);$path='/users/'.rawurlencode($patronId).'?user_id_type=all_unique&view=full&expand=none';unset($record['_alma_member']);$record['user_note']=$notes;unset($record['user_notes']);
 $saved=alma_request($slug,$path,'PUT',$record);if(!$saved['ok'])return ['ok'=>false,'error'=>'Alma rejected the note deletion: '.($saved['error']??'unknown API error')];
 $verify=alma_request($slug,$path);if(!$verify['ok']||!is_array($verify['data']))return ['ok'=>false,'error'=>'Alma accepted the update, but the patron record could not be verified: '.($verify['error']??'unknown API error')];
 $remaining=$verify['data']['user_note']??$verify['data']['user_notes']['user_note']??[];if(isset($remaining['note_text']))$remaining=[$remaining];$remainingCount=0;foreach((array)$remaining as $note)if(is_array($note)&&hash('sha256',json_encode($note,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE))===$noteKey)$remainingCount++;if($remainingCount!==$matchingCount-1)return ['ok'=>false,'error'=>'Alma accepted the update, but the requested note deletion could not be verified.'];
 return ['ok'=>true];
}
function save_notification(int $cid,string $channel,string $recipient,string $template,bool $ok,string $error=''): array { $q=db()->prepare('INSERT INTO notification_log(case_id,channel,recipient,template_key,status,error_text) VALUES(?,?,?,?,?,?)');$q->execute([$cid,$channel,$recipient,$template,$ok?'sent':'failed',$error?:null]);$kind=str_starts_with($template,'partner_')?'partner email':'email';event($cid,'notification_'.$channel,($ok?'Sent ':'Failed ').$kind.' to '.$recipient,['template'=>$template,'recipient'=>$recipient,'error'=>$error]);return ['channel'=>$channel,'ok'=>$ok,'error'=>$error]; }
function email_only_preference(array $case): string {
 $preference=(string)($case['patron_notice_channel']??'email');
 if(in_array($preference,['email','none'],true))return $preference;
 return trim((string)($case['patron_email']??''))!==''?'email':'none';
}
function app_mail(string $recipient,string $subject,string $body,array $headers=[]): bool {
 $from=trim(str_replace(["\r","\n"],'',envv('MAIL_FROM','claims@wrlc.org')));
 if(!filter_var($from,FILTER_VALIDATE_EMAIL))$from='claims@wrlc.org';
 $fromName=trim(str_replace(["\r","\n"],'',envv('MAIL_FROM_NAME','WRLC Claims Tracker')));
 $mailHeaders=array_merge(['From: '.$fromName.' <'.$from.'>','Content-Type: text/plain; charset=UTF-8'],$headers);
 return @mail($recipient,$subject,$body,implode("\r\n",$mailHeaders),'-f'.escapeshellarg($from));
}
function notify_case(array $c,string $template,string $subject,string $body,?string $email=null): array {
 $channel=str_starts_with($template,'partner_')?'partner':email_only_preference($c);if($channel==='none')return [];
 if($channel==='partner'&&(int)($c['partner_notify_email']??0)!==1&&!in_array($template,['partner_case_closed','partner_request_withdrawn'],true))return [];
 $to=$channel==='partner'?$c['partner_email']:($email?:$c['patron_email']);if(!trim((string)$to)){case_receipt_missing_recipient($c,$template);return [];}
 $recipients=$channel==='partner'?email_addresses((string)$to):[(string)$to];$results=[];$seen=[];
 foreach($recipients as $recipient){$address=strtolower($recipient);if(isset($seen[$address]))continue;$seen[$address]=true;$results[]=case_receipt_email($c,$template,$recipient,$subject,$body);}
 return $results;
}
function partner_notification_body(array $case,string $reason,?string $partnerLink=null,string $caseEvent='updated',?array $staff=null): string {
 $action=in_array($caseEvent,['opened','updated','reopened'],true)?$caseEvent:'updated';
 $stage=(string)($case['stage']??'');
 if(str_starts_with($stage,'search_'))$searchStatus='Search '.substr($stage,7);
 elseif(($case['resolution']??'')==='complete')$searchStatus='Item found';
 elseif(($case['resolution']??'')==='not_found')$searchStatus='Item not found';
 else $searchStatus=ucfirst(str_replace('_',' ',$stage?:'In progress'));
 $nextAction=trim((string)($case['next_action_at']??''));$nextAction=$nextAction!==''?app_format_datetime($nextAction,'M j, Y'):'Not scheduled';
 $body="Hello ".(trim((string)($case['partner_name']??''))?:'partner library')." team,\n\n";
 $body.="You are receiving this message because this Claims Returned case was {$action} in WRLC Claims Tracker.\n\n";
 $body.="Your address is listed in the Partner email field for this case. Partner email notifications are enabled.\n\n";
 $body.="Reason for this email: {$reason}\n\nCase details\n";
 $body.="Item: ".(trim((string)($case['item_title']??''))?:'Not provided')."\n";
 $body.="Author: ".(trim((string)($case['item_author']??''))?:'Not provided')."\n";
 $body.="Barcode: ".(trim((string)($case['item_barcode']??''))?:'Not provided')."\n";
 $body.="MMS ID: ".(trim((string)($case['item_mms_id']??''))?:'Not provided')."\n";
 $body.="Case type: ".case_type_label((string)($case['loan_type']??''))."\n";
 $body.="Search status: {$searchStatus}\nNext search date: {$nextAction}\n\nAssigned contact\n";
 $body.=partner_staff_contact($staff);
 if($partnerLink!==null)$body.="\n\nThis link is for tracking purposes. No account is needed to view the case:\n{$partnerLink}";
 $body.="\n\nCase reference: ".(string)($case['public_id']??'');
 return $body;
}
function notify_partner_update(array $case,string $subject,string $message,string $caseEvent='updated',?array $confirmedRecipients=null): array {
 if($confirmedRecipients===[]||($confirmedRecipients===null&&((int)($case['partner_notify_email']??0)!==1||trim((string)($case['partner_email']??''))==='')))return [];
 $staff=null;if(!empty($case['assigned_to'])){$q=db()->prepare('SELECT u.display_name,u.email,i.name institution_name FROM users u JOIN institutions i ON i.id=u.institution_id WHERE u.id=?');$q->execute([(int)$case['assigned_to']]);$staff=$q->fetch()?:null;}
 $body=partner_notification_body($case,$message,null,$caseEvent,$staff);
 if($confirmedRecipients!==null)return array_map(static fn(string $recipient): array=>case_receipt_email($case,'partner_update',$recipient,$subject,$body),$confirmedRecipients);
 return notify_case($case,'partner_update',$subject,$body,(string)$case['partner_email']);
}
function notify_partner_request_withdrawn(array $case,string $message,array $mailboxes): array {
 $staff=null;if(!empty($case['assigned_to'])){$q=db()->prepare('SELECT u.display_name,u.email,i.name institution_name FROM users u JOIN institutions i ON i.id=u.institution_id WHERE u.id=?');$q->execute([(int)$case['assigned_to']]);$staff=$q->fetch()?:null;}
 $body=partner_notification_body($case,$message,null,'updated',$staff);
 return array_map(static fn(string $mailbox): array=>case_receipt_email($case,'partner_request_withdrawn',$mailbox,'Partner search request withdrawn: '.(string)($case['item_title']??'Case'),$body),$mailboxes);
}
function case_has_partner_correspondence(array $case): bool {
 $q=db()->prepare("SELECT 1 FROM case_events WHERE case_id=? AND event_type IN ('partner_handoff_sent','partner_handoff_result','partner_handoff_delivery') LIMIT 1");
 $q->execute([(int)$case['id']]);if($q->fetchColumn())return true;
 $q=db()->prepare("SELECT 1 FROM notification_log WHERE case_id=? AND channel='email' AND status='sent' AND template_key LIKE 'partner_%' LIMIT 1");
 $q->execute([(int)$case['id']]);return (bool)$q->fetchColumn();
}
function notify_partner_case_closed(array $case,array $confirmedRecipients): array {
 if(!$confirmedRecipients)return [];
 $outcome=match((string)($case['resolution']??'')){'complete'=>'Item found','not_found'=>'Item not found',default=>'Case closed'};
 $body="Hello ".(trim((string)($case['partner_name']??''))?:'partner library')." team,\n\n";
 $body.="This Claims Returned case is now closed. The recorded outcome is: {$outcome}.\n\n";
 $body.="Thank you for your assistance with the search. Your help is appreciated.\n\n";
 $body.="Item: ".(trim((string)($case['item_title']??''))?:'Not provided')."\n";
 $body.="Barcode: ".(trim((string)($case['item_barcode']??''))?:'Not provided')."\n";
 $body.="Case reference: ".(string)($case['public_id']??'');
 $subject='Claims Returned case closed: '.(string)($case['item_title']??'Case');
 return array_map(static fn(string $recipient): array=>case_receipt_email($case,'partner_case_closed',$recipient,$subject,$body),$confirmedRecipients);
}
function notify_case_assignee(array $case,array $assignee): array {
 $to=trim((string)($assignee['email']??''));
 $url=app_url().'/case.php?id='.(int)$case['id'];
 $body="Hello {$assignee['display_name']},\n\nA Claims Returned case has been assigned to you.\n\nCase: {$case['public_id']}\nPatron: {$case['patron_name']} ({$case['patron_primary_id']})\nItem: {$case['item_title']}\nBarcode: ".($case['item_barcode']?:'Not available')."\nNext search date: ".($case['next_action_at']?:'Not set')."\n\nView the case: {$url}";
 return case_receipt_email($case,'staff_assignment',$to,'Claims Returned case assigned: '.$case['item_title'],$body,false);
}
function send_password_reset_link(string $email): bool {
 $q=db()->prepare('SELECT id,email,display_name FROM users WHERE email=? AND active=1 LIMIT 1');$q->execute([strtolower(trim($email))]);$account=$q->fetch();
 if(!$account)return false;
 $token=bin2hex(random_bytes(32));$tokenHash=hash('sha256',$token);$pdo=db();
 $pdo->beginTransaction();
 try{
  $pdo->exec('DELETE FROM password_reset_tokens WHERE expires_at<=UTC_TIMESTAMP() OR used_at IS NOT NULL');
  $remove=$pdo->prepare('DELETE FROM password_reset_tokens WHERE user_id=?');$remove->execute([(int)$account['id']]);
  $save=$pdo->prepare('INSERT INTO password_reset_tokens(user_id,token_hash,expires_at) VALUES(?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 HOUR))');$save->execute([(int)$account['id'],$tokenHash]);
  $pdo->commit();
 }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
 $displayName=trim(str_replace(["\r","\n"],' ',(string)$account['display_name']));
 $url=app_url().'/reset-password.php?token='.rawurlencode($token);
 $body="Hello {$displayName},\n\nSomeone requested a password reset for your WRLC Claims Tracker account. Verify your email address and choose a new password using this one-time link:\n\n{$url}\n\nThe link expires in one hour. If you did not request this, you can ignore this message; your password will not change.";
 if(app_mail((string)$account['email'],'Reset your WRLC Claims Tracker password',$body))return true;
 $removeToken=$pdo->prepare('DELETE FROM password_reset_tokens WHERE token_hash=?');$removeToken->execute([$tokenHash]);
 return false;
}
function send_account_verification_link(int $userId): bool {
 $q=db()->prepare('SELECT email,display_name FROM users WHERE id=? AND active=0 LIMIT 1');$q->execute([$userId]);$account=$q->fetch();if(!$account)return false;
 $token=bin2hex(random_bytes(32));$tokenHash=hash('sha256',$token);$pdo=db();
 $remove=$pdo->prepare('DELETE FROM account_verification_tokens WHERE user_id=?');$remove->execute([$userId]);
 $save=$pdo->prepare('INSERT INTO account_verification_tokens(user_id,token_hash,expires_at) VALUES(?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 24 HOUR))');$save->execute([$userId,$tokenHash]);
 $displayName=trim(str_replace(["\r","\n"],' ',(string)$account['display_name']));
 $url=app_url().'/verify-account.php?token='.rawurlencode($token);$body="Hello {$displayName},\n\nYour WRLC Claims Tracker account has been created. Verify your email address and choose a password using this one-time link:\n\n{$url}\n\nThe link expires in 24 hours. If you did not expect this account, you can ignore this message.";
 if(app_mail((string)$account['email'],'Verify your WRLC Claims Tracker account',$body))return true;
 $remove=db()->prepare('DELETE FROM account_verification_tokens WHERE token_hash=?');$remove->execute([$tokenHash]);return false;
}
function alma_note_email_statuses(array $notes,string $patronId): array {
 $references=[];$noteKinds=[];
 foreach($notes as $index=>$note){
  $text=(string)($note['text']??$note['note_text']??'');
  $normalizedText=mb_strtolower(trim($text),'UTF-8');
  if(str_starts_with($normalizedText,'we have opened a claims returned search')||str_starts_with($normalizedText,'thank you for letting us know you’re having trouble locating this item'))$noteKinds[$index]='opening';
  elseif(str_starts_with($normalizedText,'the item was found during search')||str_starts_with($normalizedText,'the item was not found after four searches')||str_starts_with($normalizedText,'good news—we found your item')||str_starts_with($normalizedText,'thank you for your patience while we searched for your item'))$noteKinds[$index]='closure';
  elseif(str_starts_with($normalizedText,'the claims returned case has been reopened'))$noteKinds[$index]='reopened';
  else continue;
  if(preg_match('/Case:\\s*([A-Z0-9]{12})/i',$text,$match))$references[$index]=strtoupper($match[1]);
 }
 $emailsByNote=[];
 if($references){
  $publicIds=array_values(array_unique(array_values($references)));$marks=implode(',',array_fill(0,count($publicIds),'?'));
  $q=db()->prepare("SELECT c.public_id,n.template_key,n.status,n.recipient,n.created_at FROM claims_cases c JOIN notification_log n ON n.case_id=c.id WHERE c.patron_primary_id=? AND c.public_id IN ($marks) AND n.template_key IN ('milestone','partner_request') ORDER BY n.created_at");
  $q->execute(array_merge([$patronId],$publicIds));
  foreach($q->fetchAll() as $email){
   $candidates=[];$emailTime=strtotime((string)($email['created_at']??''));
   foreach($references as $index=>$publicId){
    if($publicId!==(string)$email['public_id'])continue;
    if($email['template_key']==='partner_request'&&$noteKinds[$index]!=='opening')continue;
    $noteTime=strtotime((string)($notes[$index]['created_date']??''));
    $distance=($emailTime!==false&&$noteTime!==false)?abs($emailTime-$noteTime):null;
    if($distance!==null&&$distance>86400)continue;
    $candidates[$index]=$distance;
   }
   if(!$candidates)continue;
   uasort($candidates,static function(?int $a,?int $b): int {
    if($a===null)return $b===null?0:1;
    if($b===null)return -1;
    return $a<=>$b;
   });
   $index=(int)array_key_first($candidates);
   $emailsByNote[$index][]=$email;
  }
 }
 $statuses=[];
 foreach($notes as $index=>$note){
  $sent=[];$failed=[];
  foreach($emailsByNote[$index]??[] as $email){
   $recipient=trim((string)$email['recipient']);$kind=$email['template_key']==='partner_request'?'partner':'patron';
   $label=$kind==='partner'?'Emailed to partner email':'Emailed to patron';$entry=$label.($recipient!==''?': '.$recipient:'');
   if($email['status']==='sent')$sent[$kind][$recipient]=$entry;
   else $failed[$kind][$recipient]=($kind==='partner'?'Partner email failed':'Patron email failed').($recipient!==''?': '.$recipient:'');
  }
  $lines=[];foreach(['patron','partner'] as $kind)foreach($sent[$kind]??[] as $entry)$lines[]=$entry;
  if(!$lines)$lines[]='Internal update — no emails sent';
  foreach(['patron','partner'] as $kind)foreach($failed[$kind]??[] as $entry)$lines[]=$entry;
  $statuses[$index]=$lines;
 }
 return $statuses;
}
function patron_notice_text(array $c,string $text): string { $details="Item details:\nTitle: {$c['item_title']}\nBarcode: ".($c['item_barcode']?:'Not available')."\nAuthor: ".($c['item_author']?:'Not available')."\nMMS ID: ".($c['item_mms_id']?:'Not available');return $text."\n\n{$details}\nCase: {$c['public_id']}"; }
function notice_message(array $c,string $text): array { $body="Hello {$c['patron_name']},\n\n".patron_notice_text($c,$text)."\n\nPlease contact your library if you have questions.";return notify_case($c,'milestone','Claims Returned update: '.$c['item_title'],$body); }
function render_start(string $title,string $mainClass=''): void { $f=take_flash();$u=user();echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.h($title).' · WRLC Claims Tracker</title><link rel="icon" type="image/png" href="assets/brand/wrlc-logo-8.png"><link rel="apple-touch-icon" href="assets/brand/wrlc-logo-8.png"><link rel="stylesheet" href="assets/app.css?v=flash-autodismiss-20261209"><script src="assets/flash-notifications.js?v=20261209" defer></script><script src="assets/patron-notes.js" defer></script><script src="assets/patron-lookup-progress.js?v=20261117g" defer></script></head><body><header><a class="brand" href="index.php"><img class="brand-logo" src="assets/brand/wrlc-logo-8-white.png" alt="WRLC"><span>WRLC Claims Tracker</span></a><nav><a class="header-nav-button" href="about.php">About</a>';if(logged_in()){echo '<a class="header-nav-button" href="tutorial.php">Tutorial</a><a class="header-nav-button" href="admin.php?section=resource-sharing">Resource Sharing Contact List</a>';if(is_super_user())echo '<a class="header-nav-button" href="admin.php">Institution accounts</a>';echo '<span>'.h($u['display_name']).' · '.h(institution_label((string)$u['institution_name'])).'</span>';if(can_manage_accounts())echo '<a class="header-nav-button" href="admin.php">Admin</a>';echo '<a class="header-nav-button header-signout" href="logout.php">Sign out</a>';}echo '</nav></header><main'.($mainClass!==''?' class="'.h($mainClass).'"':'').'>';if($f)echo '<div class="flash '.h($f[1]).'" role="status" aria-live="polite">'.h($f[0]).'</div>'; }
function render_end(): void {
 echo '</main><svg class="ui-icon-definitions" aria-hidden="true" focusable="false"><symbol id="ui-icon-info" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 11v5m0-8h.01"/></symbol><symbol id="ui-icon-contacts" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="15" rx="2"/><path d="M7 5V3h10v2M7 10h.01M11 10h6M7 15h.01M11 15h6"/></symbol><symbol id="ui-icon-users" viewBox="0 0 24 24"><path d="M16 20v-1.5a4.5 4.5 0 0 0-4.5-4.5h-4A4.5 4.5 0 0 0 3 18.5V20m6.5-9a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm7-7.7a4 4 0 0 1 0 7.7m1 3h.5a4 4 0 0 1 4 4V20"/></symbol><symbol id="ui-icon-logout" viewBox="0 0 24 24"><path d="M10 17l5-5-5-5m5 5H3m9-9h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7"/></symbol><symbol id="ui-icon-user" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></symbol><symbol id="ui-icon-mail" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 7 8 6 8-6"/></symbol><symbol id="ui-icon-lock" viewBox="0 0 24 24"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3m-4 5v2"/></symbol><symbol id="ui-icon-building" viewBox="0 0 24 24"><path d="M3 21h18M5 21V5l7-3 7 3v16M9 9h1m4 0h1m-6 4h1m4 0h1m-5 8v-4h4v4"/></symbol><symbol id="ui-icon-book" viewBox="0 0 24 24"><path d="M4 4.5A2.5 2.5 0 0 1 6.5 2H20v18H6.5A2.5 2.5 0 0 0 4 22zM4 4.5v15A2.5 2.5 0 0 1 6.5 17H20"/></symbol><symbol id="ui-icon-search" viewBox="0 0 24 24"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/></symbol><symbol id="ui-icon-calendar" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18m-13 4h.01M12 14h.01M16 14h.01M8 18h.01M12 18h.01"/></symbol><symbol id="ui-icon-note" viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6M8 13h8m-8 4h8"/></symbol><symbol id="ui-icon-check" viewBox="0 0 24 24"><path d="m5 12 4 4L19 6"/></symbol><symbol id="ui-icon-network" viewBox="0 0 24 24"><circle cx="6" cy="12" r="3"/><circle cx="18" cy="6" r="3"/><circle cx="18" cy="18" r="3"/><path d="m8.7 10.7 6.6-3.4m-6.6 6 6.6 3.4"/></symbol><symbol id="ui-icon-plus" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></symbol><symbol id="ui-icon-edit" viewBox="0 0 24 24"><path d="m15 5 4 4M4 20l4.5-1 11-11a2.8 2.8 0 0 0-4-4l-11 11z"/></symbol><symbol id="ui-icon-trash" viewBox="0 0 24 24"><path d="M4 7h16m-10 0V4h4v3m4 0-1 14H7L6 7m3 4v6m6-6v6"/></symbol><symbol id="ui-icon-upload" viewBox="0 0 24 24"><path d="M12 16V3m-5 5 5-5 5 5M4 15v5h16v-5"/></symbol><symbol id="ui-icon-save" viewBox="0 0 24 24"><path d="M4 3h14l3 3v15H3V4a1 1 0 0 1 1-1Zm3 0v6h10V3m-9 18v-8h9v8"/></symbol><symbol id="ui-icon-shield" viewBox="0 0 24 24"><path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><path d="m9 12 2 2 4-4"/></symbol><symbol id="ui-icon-arrow" viewBox="0 0 24 24"><path d="M19 12H5m7 7-7-7 7-7"/></symbol><symbol id="ui-icon-location" viewBox="0 0 24 24"><path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.5"/></symbol></svg><script>
(()=>{
 const svgNs="http://www.w3.org/2000/svg";
 const addIcon=(element,name,extra="")=>{if(!name||element.querySelector(":scope > .ui-icon"))return;const icon=document.createElementNS(svgNs,"svg");icon.setAttribute("class",`ui-icon ${extra}`.trim());icon.setAttribute("viewBox","0 0 24 24");icon.setAttribute("aria-hidden","true");icon.setAttribute("focusable","false");const use=document.createElementNS(svgNs,"use");use.setAttribute("href",`#ui-icon-${name}`);icon.append(use);element.prepend(icon);element.classList.add("has-ui-icon");};
 const identify=text=>{const value=String(text||"").trim().toLowerCase();if(/case type/.test(value))return"location";if(/sign out|log out/.test(value))return"logout";if(/resource sharing|partner contact/.test(value))return"contacts";if(/institution|university/.test(value))return"building";if(/password/.test(value))return"lock";if(/email/.test(value))return"mail";if(/patron|user account|full name|assigned staff|staff contact/.test(value))return"user";if(/partner|library/.test(value))return"network";if(/item|barcode|author/.test(value))return"book";if(/search|look up|lookup|find accounts/.test(value))return"search";if(/due date|next action|date/.test(value))return"calendar";if(/note|activity|history|resolution/.test(value))return"note";if(/case|workflow/.test(value))return"check";if(/access|role|admin|institution accounts/.test(value))return"shield";if(/about/.test(value))return"info";if(/csv|import|upload/.test(value))return"upload";return"";};
 const actionIcon=text=>{const value=String(text||"").trim().toLowerCase();if(/active cases/.test(value))return"book";if(/sign out|log out/.test(value))return"logout";if(/delete|remove/.test(value))return"trash";if(/edit/.test(value))return"edit";if(/save|update/.test(value))return"save";if(/add|new case|create/.test(value))return"plus";if(/import|upload/.test(value))return"upload";if(/search|look up|lookup|find accounts/.test(value))return"search";if(/return|back to/.test(value))return"arrow";if(/close|complete|confirm|found/.test(value))return"check";if(/sign in|account|admin/.test(value))return"user";if(/view|patron/.test(value))return"user";return"";};
 document.querySelectorAll("label:not(.checkbox-label)").forEach(label=>addIcon(label,identify(label.textContent),"field-icon"));
 document.querySelectorAll("h1,h2,h3").forEach(heading=>addIcon(heading,identify(heading.textContent),"heading-icon"));
 document.querySelectorAll("header nav a,.page-title>a,.button,button").forEach(action=>addIcon(action,actionIcon(action.textContent),"action-icon"));
})();
</script><footer>WRLC Claims Tracker · Consortium case tracking</footer></body></html>'; }
