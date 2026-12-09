<?php
declare(strict_types=1);
require_once __DIR__.'/../src/university-catalog.php';

function expect_university(mixed $expected,mixed $actual,string $description): void {
    if ($expected !== $actual) throw new RuntimeException($description.': '.var_export($actual,true));
}

$institutions=['George Washington University','American University'];
$contacts=['GW LAW','Legacy partner','SUNY'];
$stored=[
    ['university_key'=>'GW Law','display_name'=>'George Washington Law','active'=>1],
    ['university_key'=>'GW HS','display_name'=>'George Washington Health Sciences','active'=>0],
    ['university_key'=>'George Washington University','display_name'=>'GW Main','active'=>0],
    ['university_key'=>'Pine College','display_name'=>'Pine College','active'=>1],
];
$entries=university_catalog_entries($institutions,$contacts,$stored);
expect_university('GW Law',$entries['gw law']['value'],'Rename preserves the old option value');
expect_university('George Washington Law',$entries['gw law']['label'],'Rename changes the label');
expect_university(false,$entries['gw hs']['active'],'Removal hides a directory choice despite its built-in name');
expect_university(true,$entries['george washington university']['active'],'Active institutions cannot become inactive in the catalog');
expect_university('GW Main',$entries['george washington university']['label'],'Active institution label can change');
expect_university(true,$entries['george washington university']['protected'],'Real institution is protected');
expect_university('Legacy partner',$entries['legacy partner']['label'],'Legacy contact still available');
expect_university(true,$entries['pine college']['active'],'New directory entry is available without contact data');
expect_university('SUNY',$entries['suny']['value'],'Existing service contact is retained');
$choices=array_filter($entries,static fn(array $entry): bool=>$entry['active']);
expect_university('GW Law',university_catalog_choice('George Washington Law',$choices,[]),'CSV can use the renamed label');
expect_university(null,university_catalog_choice('GW HS',$choices,[]),'Removed school cannot be a new contact choice');
expect_university('A university with that name already exists.',university_catalog_label_error('GW Law',$entries),'Stable keys remain reserved');
expect_university('That university was removed. Restore it instead.',university_catalog_label_error('George Washington Health Sciences',$entries),'Restore archived names rather than duplicating');
expect_university('That name is reserved for a search service.',university_catalog_label_error('SUNY',$entries),'Services are not directory universities');
expect_university(null,university_catalog_label_error('George Washington Law',$entries,'gw law'),'The same label can be saved again');
$local=university_catalog_entries($institutions,[],$stored,false);
expect_university(false,isset($local['pine college']),'New directory labels never create a staff institution');
expect_university('GW Main',$local['george washington university']['label'],'Staff retain the correct institution with a renamed label');
echo "University catalog checks passed.\n";
