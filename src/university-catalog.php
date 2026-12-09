<?php
declare(strict_types=1);

require_once __DIR__.'/resource-sharing-directory.php';

/** NULL means the optional migration has not been run. Other DB errors are not hidden. */
function university_catalog_rows(): ?array {
    static $loaded = false, $rows = null;
    if (!$loaded) {
        try {
            $rows = db()->query('SELECT university_key, display_name, active FROM university_catalog ORDER BY university_key')->fetchAll();
        } catch (PDOException $e) {
            if ((string)$e->getCode() !== '42S02') throw $e;
        }
        $loaded = true;
    }
    return $rows;
}

function university_catalog_service(string $name): bool {
    return in_array(resource_sharing_university_key($name), ['cls','p2p','ill','suny'], true);
}

/** Stable option values preserve saved contacts, case routing and staff access. */
function university_catalog_entries(array $institutions, array $contacts, array $rows, bool $includeDirectory = true): array {
    $protected = array_fill_keys(array_map('resource_sharing_university_key', $institutions), true);
    $entries = [];
    foreach (resource_sharing_university_options($institutions, $contacts, $includeDirectory) as $name) {
        $key = resource_sharing_university_key($name);
        $entries[$key] = [
            'value'=>$name,
            'label'=>$key === 'scf' ? 'WRLC' : $name,
            'active'=>true,
            'protected'=>isset($protected[$key]),
            'stored'=>false,
        ];
    }
    foreach ($rows as $row) {
        $value = trim((string)$row['university_key']);
        $key = resource_sharing_university_key($value);
        if ($key === '' || university_catalog_service($value) || (!$includeDirectory && !isset($entries[$key]))) continue;
        $entries[$key] = [
            'value'=>$entries[$key]['value'] ?? $value,
            'label'=>(string)$row['display_name'],
            'active'=>isset($protected[$key]) || (bool)$row['active'],
            'protected'=>isset($protected[$key]),
            'stored'=>true,
        ];
    }
    uasort($entries, static fn(array $a, array $b): int => strnatcasecmp($a['label'],$b['label']) ?: strnatcasecmp($a['value'],$b['value']));
    return $entries;
}

function university_catalog_options(array $institutions, array $contacts = [], bool $includeDirectory = true): array {
    return array_filter(university_catalog_entries($institutions,$contacts,university_catalog_rows() ?? [],$includeDirectory), static fn(array $entry): bool => $entry['active']);
}

/** For labels only. Never use these editable names to check a user's institution access. */
function university_display_label(string $value): string {
    $key = resource_sharing_university_key($value);
    foreach (university_catalog_rows() ?? [] as $row) {
        if (resource_sharing_university_key((string)$row['university_key']) === $key) return (string)$row['display_name'];
    }
    return $key === 'scf' ? 'WRLC' : $value;
}

function university_catalog_choice(string $value, array $choices, array $institutions): ?string {
    $key = resource_sharing_university_key($value);
    if (isset($choices[$key])) return (string)$choices[$key]['value'];
    foreach ($choices as $choice) {
        if (resource_sharing_university_key($choice['label']) === $key) return (string)$choice['value'];
    }
    return resource_sharing_resolve_university($value,$institutions,array_column($choices,'value'));
}

function university_catalog_saved_choice(string $value): ?array {
    $key = resource_sharing_university_key($value);
    foreach (university_catalog_rows() ?? [] as $row) {
        if (resource_sharing_university_key((string)$row['university_key']) === $key) return $row;
    }
    return null;
}

/** An archived choice may stay on the one case that already uses it. */
function university_catalog_new_selection_allowed(string $value, string $existing = ''): bool {
    $key = resource_sharing_university_key($value);
    if ($key === '' || $key === resource_sharing_university_key($existing)) return true;
    $row = university_catalog_saved_choice($value);
    if (!$row || (bool)$row['active']) return true;
    $q = db()->prepare('SELECT 1 FROM institutions WHERE active=1 AND LOWER(TRIM(name))=LOWER(TRIM(?)) LIMIT 1');
    $q->execute([$value]);
    return (bool)$q->fetchColumn();
}

function university_catalog_label_error(string $label, array $entries, ?string $currentKey = null): ?string {
    if ($label === '' || !mb_check_encoding($label,'UTF-8') || mb_strlen($label,'UTF-8') > 160 || preg_match('/[\x00-\x1F\x7F]/u',$label)) return 'Enter a university name between 1 and 160 characters.';
    if (university_catalog_service($label)) return 'That name is reserved for a search service.';
    $key = resource_sharing_university_key($label);
    foreach ($entries as $entryKey=>$entry) {
        if ((string)$entryKey === $currentKey) continue;
        if ($key === (string)$entryKey || $key === resource_sharing_university_key($entry['label'])) {
            return $entry['active'] ? 'A university with that name already exists.' : 'That university was removed. Restore it instead.';
        }
    }
    return null;
}
