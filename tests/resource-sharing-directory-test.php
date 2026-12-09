<?php
declare(strict_types=1);
require_once __DIR__.'/../src/resource-sharing-directory.php';

function directory_expect(mixed $expected, mixed $actual, string $what): void {
    if ($actual !== $expected) throw new RuntimeException($what.': '.var_export($actual, true));
}

$institutions = [
    ['name'=>'American University', 'slug'=>'au', 'alma_code'=>'01WRLC_AU'],
    ['name'=>'Catholic University of America', 'slug'=>'cua', 'alma_code'=>'01WRLC_CUA'],
    ['name'=>'George Washington University', 'slug'=>'gw', 'alma_code'=>'01WRLC_GW'],
    ['name'=>'Georgetown University', 'slug'=>'georgetown', 'alma_code'=>'01WRLC_GT'],
    ['name'=>'Howard University', 'slug'=>'howard', 'alma_code'=>'01WRLC_HU'],
];
$schoolNames = ['AU Law', 'CU Law', 'GW Law', 'GW HS', 'GT Law', 'HU Law', 'HU HS'];
$mainNames = array_column($institutions, 'name');
$choices = resource_sharing_university_options($mainNames, ['  gw law ', 'A Legacy Partner']);
foreach ($schoolNames as $name) {
    directory_expect(true, in_array($name, $choices, true), "$name is offered even without a saved contact");
    directory_expect($name, resource_sharing_resolve_university(' '.strtoupper($name).' ', $institutions, $choices), "$name is not rewritten to its parent");
    directory_expect($name, resource_sharing_directory_name(strtolower($name)), "$name has a stable label for Alma matching");
}
directory_expect(false, in_array('gw law', $choices, true), 'Duplicate spelling is omitted');
directory_expect('A Legacy Partner', resource_sharing_resolve_university('a legacy partner', $institutions, $choices), 'Legacy custom directory label is retained');
directory_expect('George Washington University', resource_sharing_resolve_university('GW', $institutions, $choices), 'Main campus short code still works');
directory_expect('American University', resource_sharing_resolve_university('01wrlc_au', $institutions, $choices), 'Alma code still works');
directory_expect('Trinity Washington University', resource_sharing_resolve_university('TU', $institutions, $choices), 'Trinity short code still works');
directory_expect(null, resource_sharing_resolve_university('Not a known partner', $institutions, $choices), 'Reject unmatched input');
$localChoices = resource_sharing_university_options(['American University'], [], false);
directory_expect(null, resource_sharing_resolve_university('AU Law', [$institutions[0]], $localChoices), 'A parent tenant does not acquire a separate school identity');
directory_expect('cls_email', resource_sharing_email_key('Local'), 'A selected local team uses CLS contacts');
directory_expect('cls_email', resource_sharing_email_key('CLS'), 'CLS uses CLS contacts');
directory_expect('p2p_email', resource_sharing_email_key(' P2P '), 'P2P uses P2P contacts');
directory_expect('ill_email', resource_sharing_email_key('ILL'), 'ILL uses ILL contacts');
directory_expect('', resource_sharing_email_key(''), 'Unconfirmed case type has no default');
directory_expect('one@example.org, two@example.org', resource_sharing_contact_address_list(['one@example.org, invalid', 'ONE@example.org', 'two@example.org', null]), 'Only valid, distinct directory addresses are joined');
echo "Resource sharing directory tests passed.\n";
