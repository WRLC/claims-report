<?php
declare(strict_types=1);

/** Directory identities are separate from login institutions and Alma memberships. */
function resource_sharing_directory_names(): array {
    return ['AU Law', 'CU Law', 'GW Law', 'GW HS', 'GT Law', 'HU Law', 'HU HS', 'Trinity Washington University'];
}

function resource_sharing_university_key(string $name): string {
    return mb_strtolower(trim($name), 'UTF-8');
}

function resource_sharing_directory_name(string $value): ?string {
    $key = resource_sharing_university_key($value);
    foreach (resource_sharing_directory_names() as $name) {
        if (resource_sharing_university_key($name) === $key) return $name;
    }
    return null;
}

function resource_sharing_university_options(array $institutionNames, array $savedNames = [], bool $includeDirectory = true): array {
    $options = [];
    foreach (array_merge($includeDirectory ? resource_sharing_directory_names() : [], $institutionNames, $savedNames) as $value) {
        $name = trim((string)$value);
        if ($name !== '') $options[resource_sharing_university_key($name)] ??= $name;
    }
    $names = array_values($options);
    sort($names, SORT_NATURAL | SORT_FLAG_CASE);
    return $names;
}

function resource_sharing_resolve_university(string $value, array $institutions, array $options): ?string {
    $value = trim($value);
    if ($value === '') return null;
    $key = resource_sharing_university_key($value);

    // An actual option (including a separate school) must keep its own identity.
    // Short legacy codes are only fallbacks when no direct directory name matched.
    foreach ($options as $name) {
        if (resource_sharing_university_key((string)$name) === $key) return (string)$name;
    }

    $aliases = ['AU'=>'au', 'CU'=>'cua', 'GA'=>'gallaudet', 'GM'=>'gmu', 'GT'=>'georgetown',
        'GW'=>'gw', 'GW HIM'=>'gw', 'HU'=>'howard', 'HU LOUIS'=>'howard', 'MU'=>'marymount',
        'TU'=>'trinitydc', 'UDC'=>'udc', 'UDC LAW'=>'udc', 'SCF'=>'scf', 'WRLC'=>'scf'];
    $slug = $aliases[strtoupper($value)] ?? '';
    foreach ($institutions as $institution) {
        $name = (string)$institution['name'];
        if (($slug !== '' && strcasecmp((string)$institution['slug'], $slug) === 0)
            || resource_sharing_university_key($name) === $key
            || resource_sharing_university_key((string)$institution['slug']) === $key
            || resource_sharing_university_key((string)($institution['alma_code'] ?? '')) === $key) {
            return $name;
        }
    }
    if ($slug === 'trinitydc' && in_array('Trinity Washington University', $options, true)) return 'Trinity Washington University';
    return null;
}

function resource_sharing_email_key(string $caseType): string {
    return match (strtolower(trim($caseType))) {
        'local', 'cls' => 'cls_email', // An explicitly selected local search team uses its circulation contact.
        'p2p' => 'p2p_email',
        'ill' => 'ill_email',
        default => '',
    };
}

function resource_sharing_contact_address_list(array $values): string {
    $addresses = [];
    foreach ($values as $value) {
        foreach (explode(',', (string)$value) as $part) {
            $email = trim($part);
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) $addresses[strtolower($email)] ??= $email;
        }
    }
    return implode(', ', array_values($addresses));
}
