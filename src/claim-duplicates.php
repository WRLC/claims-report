<?php
declare(strict_types=1);

/**
 * Serialize case intake changes for one institution. Keep Alma calls, email,
 * and rendering outside this transaction: staff in other institutions do not
 * share this lock. The institutions table is already InnoDB on every install.
 */
function claim_intake_with_institution_lock(PDO $pdo, int $institutionId, callable $write, bool $requireActive = false): mixed {
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT id FROM institutions WHERE id=?'.($requireActive ? ' AND active=1' : '').' FOR UPDATE');
        $lock->execute([$institutionId]);
        if (!$lock->fetchColumn()) throw new DomainException('Institution unavailable.');
        $result = $write($pdo);
        $pdo->commit();
        return $result;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

/** Match the physical copy, not a title or shared bibliographic MMS ID. */
function claim_intake_find_open(PDO $pdo, int $institutionId, string $barcode): ?array {
    $barcode = trim($barcode);
    if ($barcode === '') return null;
    $query = $pdo->prepare("SELECT id, public_id FROM claims_cases
        WHERE institution_id=? AND stage<>'closed' AND BINARY LOWER(TRIM(item_barcode))=BINARY LOWER(?)
        ORDER BY id DESC LIMIT 1 FOR UPDATE");
    $query->execute([$institutionId, $barcode]);
    return $query->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** A previously closed case is a review suggestion only for the same patron and copy. */
function claim_intake_find_prior(PDO $pdo, int $institutionId, string $barcode, string $patronId): ?array {
    $barcode = trim($barcode);
    $patronId = trim($patronId);
    if ($barcode === '' || $patronId === '') return null;
    $query = $pdo->prepare("SELECT id, public_id, closed_at, resolution FROM claims_cases
        WHERE institution_id=? AND stage='closed'
          AND BINARY LOWER(TRIM(item_barcode))=BINARY LOWER(?)
          AND BINARY TRIM(patron_primary_id)=BINARY ?
        ORDER BY closed_at DESC, id DESC LIMIT 1 FOR UPDATE");
    $query->execute([$institutionId, $barcode, $patronId]);
    return $query->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Same-form retries can be detected even when no physical barcode is available. */
function claim_intake_form_token(array &$session): string {
    $token = bin2hex(random_bytes(16));
    $session['claim_intake_forms'] ??= [];
    $session['claim_intake_forms'][$token] = 0;
    $session['claim_intake_forms'] = array_slice($session['claim_intake_forms'], -24, null, true);
    return $token;
}

function claim_intake_submitted_id(array $session, string $token): int {
    return (int)($session['claim_intake_forms'][$token] ?? 0);
}

function claim_intake_mark_submitted(array &$session, string $token, int $id): void {
    if (isset($session['claim_intake_forms'][$token])) $session['claim_intake_forms'][$token] = $id;
}
