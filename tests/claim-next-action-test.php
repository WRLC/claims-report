<?php
declare(strict_types=1);
require __DIR__.'/../src/claim-next-action.php';

function user(): array { return ['id'=>1]; }
function claims_queue_action(array $case,string $today): array { return ['Search due','','']; }
function claims_queue_today(): string { return '2026-12-07'; }
function partner_handoff_can_manage(array $case): bool { return true; }
function csrf_token(): string { return 'synthetic-test-token'; }
function h(mixed $value): string { return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function can_edit(): bool { return true; }
function expect_case_next(bool $ok,string $name): void { if(!$ok)throw new RuntimeException($name); }

$case=['id'=>1,'assigned_to'=>1,'stage'=>'search_2','search_2_result'=>'Returns & shelves','search_2_status'=>'partner_requested'];
$active=render_claim_next_action($case,'index.php',false,true,['key'=>'not_found','visible'=>true]);
expect_case_next(str_contains($active,'>Returns &amp; shelves</textarea>'),'Handoff outcome form prefills and escapes saved search notes.');

$closed=render_claim_next_action(array_replace($case,[
    'stage'=>'closed','resolution'=>'not_found','resolution_note'=>"Second review: <no item>\nDisposition recorded.",
]),'index.php',false);
expect_case_next(str_contains($closed,'Resolution notes')&&str_contains($closed,"Second review: &lt;no item&gt;\nDisposition recorded."),'Closed summary displays the escaped final resolution notes.');
expect_case_next(!str_contains($closed,'<no item>'),'Resolution notes are rendered as text.');

$initial=render_claim_next_action(array_replace($case,['stage'=>'search_1']),'index.php',false,true);
expect_case_next(str_contains($initial,'value="partner_handoff_send">Request Partner Library Search')&&!str_contains($initial,'<option value="partner_requested">'),'The request opens through its own button, not the outcome menu.');
expect_case_next(!str_contains($active,'Request Partner Library Search'),'A step with partner correspondence uses its tracker instead of a second request entry point.');
echo "Case next-action and direct request checks passed.\n";
