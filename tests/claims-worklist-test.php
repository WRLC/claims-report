<?php
require __DIR__.'/../src/claims-worklist.php';

function check_worklist(bool $expected, string $message): void {
    if(!$expected) throw new RuntimeException($message);
}
function user(): array {return ['institution_name'=>'SCF','id'=>41];}
function tenant_id(): int {return 3;}
function can_manage_all_submissions(): bool {return $GLOBALS['all_tenants']??false;}
function can_edit(): bool {return true;}
function institution_label(string $institution): string {return $institution==='SCF'?'WRLC':$institution;}
class QueueFixtureStatement {
    function __construct(public string $sql) {}
    function execute(array $values): void {
        $GLOBALS['statement']=['sql'=>$this->sql,'values'=>$values];
    }
    function fetchColumn(): int {return 5;}
}
class QueueFixtureDatabase {
    function prepare(string $sql): QueueFixtureStatement {return new QueueFixtureStatement($sql);}
}
function db(): QueueFixtureDatabase {return new QueueFixtureDatabase();}

$filters=claims_queue_filters(['view'=>'mine','q'=>'  high%_!  ','institution_id'=>'1']);
check_worklist($filters===['show'=>'active','view'=>'mine','q'=>'high%_!','institution_id'=>1],'filters normalize known values');
[$sql,$parameters]=claims_queue_where($filters,'2026-12-07');
check_worklist(str_contains($sql,"c.stage<>'closed'")&&str_contains($sql,"c.loan_type='CLS'")&&str_contains($sql,"c.assigned_to=?"),'ordinary user scope survives search and own-case filtering');
check_worklist($parameters===[3,'SCF','WRLC','%high!%!_!!%','%high!%!_!!%','%high!%!_!!%',41],'literal parameter binding for tenant and search');
check_worklist(!str_contains($sql,'high%_!'),'the search value is not embedded in SQL');

foreach (['https://example.invalid','//example.invalid','index.php/other','INDEX.PHP','index.php?q=ok#fragment',null,[]] as $invalid) {
    check_worklist(claims_queue_return_path($invalid)==='index.php','noncanonical relative return targets are rejected');
}
check_worklist(claims_queue_return_path('index.php?view=partner&q=call%20number&unrelated=1')==='index.php?view=partner&q=call%20number','retains view/search but drops unknown parameters');
check_worklist(claims_queue_return_path('index.php?show=closed&view=mine&q[]=x')==='index.php?show=closed','closed mode does not inherit active-only filters or array search');
check_worklist(claims_queue_return_path('index.php?view=unassigned&institution_id=2')==='index.php?view=unassigned&institution_id=2','returns to the selected worklist');

[$sql,$parameters]=claims_queue_where(claims_queue_filters(['view'=>'due']),'2026-12-07');
check_worklist(str_contains($sql,'DATE_ADD(?, INTERVAL 1 DAY)')&&str_contains($sql,"c.stage='resolution'")&&end($parameters)==='2026-12-07','due includes today and ready final resolutions');
[$sql,$parameters]=claims_queue_where(claims_queue_filters(['view'=>'partner']),'2026-12-07');
check_worklist(str_contains($sql,"c.partner_status IN ('requested','in_progress')"),'waiting view excludes completed partner work');
[$sql,$parameters]=claims_queue_where(claims_queue_filters(['view'=>'unassigned']),'2026-12-07');
check_worklist(str_contains($sql,'c.assigned_to IS NULL'),'unassigned view is scoped');
check_worklist(claims_queue_next_due_id(12,'index.php?view=mine')===5,'next due returns the query result');
check_worklist(str_contains($GLOBALS['statement']['sql'],'c.id<>?')&&$GLOBALS['statement']['values'][3]===41&&end($GLOBALS['statement']['values'])===3,'next due respects filters, excludes current record, and stays inside the ordinary user institution');
check_worklist(claims_queue_next_due_id(12,'index.php?show=closed')===null,'no due shortcut within closed cases');

$GLOBALS['all_tenants']=true;
check_worklist(claims_queue_scope(9)===['c.institution_id=?',[9]],'authorized user can apply an institution filter');
check_worklist(claims_queue_action(['stage'=>'search_2','next_action_at'=>'2026-12-06 00:00:00'],'2026-12-07')===['Search 2 overdue','overdue','2026-12-06'],'overdue task uses the visible stage and day');
check_worklist(claims_queue_action(['stage'=>'search_2','next_action_at'=>'2026-12-07 00:00:00'],'2026-12-07')===['Search 2 due today','due-today','2026-12-07'],'due today cutoff');
check_worklist(claims_queue_action(['stage'=>'resolution'],'2026-12-07')===['Final resolution ready','due-today',''],'ready before a due date is set');
check_worklist(claims_queue_action(['stage'=>'closed'],'2026-12-07')===['—','',''],'closed case is not actionable');
echo "Worklist tests passed.\n";
