<?php
declare(strict_types=1);
require __DIR__.'/../src/alma-search-hint.php';
function check_hint(bool $ok,string $message):void {if(!$ok) throw new RuntimeException($message);}
$origin=['ok'=>true,'data'=>['item'=>[['item_data'=>['base_status'=>['value'=>'0'],'process_type'=>['value'=>'TRANSIT','desc'=>'Transit'],'library'=>['value'=>'MAIN','desc'=>'Main Library'],'location'=>['desc'=>'Third Floor'],'patron_id'=>'secret-fixture'],'holding_data'=>['call_number'=>'Z665 .C58 2021']]]]];
$hint=alma_search_hint($origin,'Example U','2026-12-07T16:00:00Z');
check_hint($hint['state']==='transit'&&str_contains($hint['cue'],'transit bins'),'Transit is a search lead, not a shelf assertion');
check_hint($hint['location']==='Main Library · Third Floor'&&$hint['location_label']==='Shelving location','Holdings location labeled accurately');
check_hint($hint['call_number']==='Z665 .C58 2021'&&$hint['library']==='Example U · Main Library','Call number and owner');
check_hint(!str_contains(json_encode($hint,JSON_THROW_ON_ERROR),'secret-fixture'),'Patron identifiers are excluded');
$other=$origin;
$other['data']['item'][0]['item_data']['barcode']='WRONG';
check_hint(alma_search_hint($other,'','','EXPECTED')['state']==='unavailable','An explicitly different barcode cannot produce search advice');
$temp=$origin;
$temp['data']['item'][0]['item_data']['process_type']=['value'=>''];
$temp['data']['item'][0]['item_data']['base_status']=['value'=>'1','desc'=>'Item in place'];
$temp['data']['item'][0]['holding_data']+=['in_temp_location'=>['value'=>true],'temp_location'=>['desc'=>'Course Reserves'],'temp_call_number'=>'RES 998'];
$hint=alma_search_hint($temp);
check_hint($hint['state']==='shelf'&&$hint['location']==='Course Reserves'&&$hint['call_number']==='RES 998','Temporary location takes precedence');
unset($temp['data']['item'][0]['holding_data']['temp_location']);
$hint=alma_search_hint($temp);
check_hint($hint['location']===''&&$hint['location_label']==='Temporary location not supplied','Missing temporary location cannot be replaced with home shelf');
$hint=alma_search_hint(['ok'=>false,'error'=>'internal detail']);
check_hint($hint['state']==='unavailable'&&!str_contains(json_encode($hint,JSON_THROW_ON_ERROR),'internal detail'),'Unavailable behavior does not expose error internals');
echo "Alma search hint tests passed.\n";
