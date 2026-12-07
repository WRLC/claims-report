<?php
declare(strict_types=1);

/** Physical item facts only; never expose patron/loan identifiers in the search hint. */
function alma_search_hint(array $lookup, string $owningInstitution='', string $checkedAt='', string $expectedBarcode=''): array {
    $blank=['state'=>'unavailable','label'=>'Alma information unavailable','cue'=>'Use the case details to plan the search. Try refreshing Alma when it is available.', 'library'=>'','location'=>'','location_label'=>'Location','call_number'=>'','checked_at'=>$checkedAt];
    if(empty($lookup['ok'])||!is_array($lookup['data']??null))return $blank;
    $body=$lookup['data'];
    $item=$body['item']??$body;
    if(is_array($item)&&array_is_list($item))$item=$item[0]??[];
    if(!is_array($item))return $blank;
    $data=is_array($item['item_data']??null)?$item['item_data']:$item;
    $holding=is_array($item['holding_data']??null)?$item['holding_data']:[];
    $text=static function(mixed $value): string {
        if(is_array($value))$value=$value['desc']??$value['description']??$value['value']??'';
        return is_scalar($value)?mb_substr(trim((string)$value),0,220):'';
    };
    $first=static function(mixed ...$values) use($text): string {
        foreach($values as $value){$v=$text($value);if($v!=='')return $v;}
        return '';
    };
    $returnedBarcode=$first($data['barcode']??null,$item['barcode']??null);
    if($expectedBarcode!==''&&$returnedBarcode!==''&&strcasecmp(trim($expectedBarcode),$returnedBarcode)!==0)return $blank;
    $bool=$holding['in_temp_location']??$data['in_temp_location']??null;
    if(is_array($bool))$bool=$bool['value']??null;
    $temporary=is_scalar($bool)&&filter_var($bool,FILTER_VALIDATE_BOOLEAN);
    $homeLibrary=$first($data['library']??null,$holding['library']??null);
    $tempLibrary=$temporary?$first($holding['temp_library']??null,$data['temp_library']??null,$holding['temporary_library']??null,$data['temporary_library']??null):'';
    $tempLocation=$temporary?$first($holding['temp_location']??null,$data['temp_location']??null,$holding['temporary_location']??null,$data['temporary_location']??null):'';
    $ordinaryLocation=$first($data['location']??null,$holding['location']??null);
    $tempKnown=$temporary&&($tempLibrary!==''||$tempLocation!=='');
    $locParts=$temporary?[$tempLibrary,$tempLocation]:[$homeLibrary,$ordinaryLocation];
    $location=implode(' · ',array_unique(array_filter($locParts,static fn(string $a):bool=>$a!=='')));
    $callNumber=$temporary?$first($holding['temp_call_number']??null,$data['temp_call_number']??null,$holding['temporary_call_number']??null):'';
    $callNumber=$first($callNumber,$data['alternative_call_number']??null,$holding['call_number']??null,$data['call_number']??null);
    $process=$first($data['process_type']??null);
    $base=$first($data['base_status']??null);
    $code=$first(is_array($data['process_type']??null)?($data['process_type']['value']??null):null,$process);
    $status=strtolower(str_replace(['_','-'],' ',$process.' '.$code.' '.$base));
    if($base===''&&$process===''&&$location===''&&$callNumber==='')return $blank;
    [$state,$label,$cue]=match(true){
        str_contains($status,'transit')=>['transit','In transit','Check incoming transit bins before searching the stacks. Confirm the destination in Alma if it is not clear.'],
        str_contains($status,'hold shelf')||str_contains($status,'holdshelf')||str_contains($status,'on hold')=>['hold','On hold shelf','Check the hold shelf and ask the circulation desk.'],
        (bool)preg_match('/\b(missing|lost)\b/',$status)=>['missing','Reported missing in Alma','Check documented search locations and the circulation desk before treating the item as located.'],
        str_contains($status,'loan')||str_contains($status,'checked out')=>['loan','On loan in Alma','Verify the loan and recent return activity in Alma before starting a shelf search.'],
        in_array(strtolower($base),['1','in place','item in place'],true)&&($process===''||in_array(strtolower($process),['none','0','in place'],true))=>['shelf','In place in Alma',$tempKnown?'Start at the temporary shelving location. Alma status is not proof the item is physically there.':'Start at the shelving location, then check nearby shelves and reshelving carts. Alma status is not proof the item is physically there.'],
        default=>['review',$process!==''?$process:'Location reported by Alma','Use the location as a lead. Confirm the item’s route or exact shelf in Alma if needed.'],
    };
    $library=implode(' · ',array_unique(array_filter([$owningInstitution,$homeLibrary],static fn(string $a):bool=>$a!=='')));
    return ['state'=>$state,'label'=>$label,'cue'=>$cue,'library'=>$library,'location'=>$location,'location_label'=>$tempKnown?'Temporary shelving location':($temporary?'Temporary location not supplied':'Shelving location'),'call_number'=>$callNumber,'checked_at'=>$checkedAt];
}

function render_alma_search_hint(string $title='Where to look next'): string {
    return '<section class="card alma-search-hint" id="alma-search-hint" aria-labelledby="alma-search-hint-title" aria-busy="true">'
        .'<div class="alma-hint-head"><div><h2 id="alma-search-hint-title">'.h($title).'</h2><p class="muted">Alma item information</p></div><button class="secondary" type="button" data-alma-refresh>Refresh Alma</button></div>'
        .'<div class="alma-hint-guidance" data-alma-state="unavailable"><strong data-alma-label>Checking Alma…</strong><p data-alma-cue></p></div>'
        .'<dl class="alma-hint-facts"><div><dt>Owning library</dt><dd data-alma-library>—</dd></div><div><dt data-alma-location-label>Shelving location</dt><dd data-alma-location>—</dd></div><div><dt>Call number</dt><dd data-alma-call>—</dd></div></dl>'
        .'<div class="alma-hint-footer"><p class="muted" data-alma-time>No Alma check yet</p><button type="button" class="secondary" data-alma-copy hidden>Copy call number</button></div>'
        .'<p role="status" class="muted" data-alma-announcement></p><noscript><p>The live card needs JavaScript. Look up the item directly in Alma.</p></noscript></section>';
}
