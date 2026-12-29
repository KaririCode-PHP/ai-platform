<?php

declare(strict_types=1);

// Standalone transaction proof only. Use a disposable, isolated database.
use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Budget\BudgetEntry;
use KaririCode\AI\Platform\Budget\BudgetScope;
use KaririCode\AI\Platform\Budget\ChargeReceipt;
use KaririCode\AI\Platform\Budget\Reservation;
use KaririCode\AI\Platform\Budget\ReservationKey;
use KaririCode\AI\Platform\Exception\BudgetStorageException;
use KaririCode\AI\Platform\Integration\Database\DatabaseBudgetStore;
use KaririCode\AI\Platform\Integration\Database\DatabaseChargeAuthority;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\ValueObject\ConnectionParams;

require dirname(__DIR__) . '/vendor/autoload.php';

function verifyBudget(bool $condition, string $case): void
{
    if (!$condition) {
        throw new LogicException($case);
    }
}

function connectBudget(string $dsn): PDO
{
    if (str_starts_with($dsn, 'mysql:')) {
        $db = new PDO($dsn, 'agent', mariaPassword(), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('SET SESSION innodb_lock_wait_timeout = 15');

        return $db;
    }

    $db = new PDO($dsn, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    if ('sqlite' === $db->getAttribute(PDO::ATTR_DRIVER_NAME)) {
        $db->exec('PRAGMA busy_timeout = 15000');
    } else {
        $db->exec("SET lock_timeout = '15s'");
    }

    return $db;
}

function mariaPassword(): string
{
    $password = getenv('MARIADB_PASSWORD');
    verifyBudget('1' === getenv('KC_BUDGET_PROOF_MARIA') && is_string($password) && '' !== $password, 'isolated MariaDB opt-in');

    return $password;
}

/** MySQL is reached in the same way as MariaDB. */
function mariaPort(): int
{
    return (int) (getenv('KC_BUDGET_PROOF_PORT') ?: 13306);
}

function budgetRequest(string $tenant, string $id): Reservation
{
    return budgetAttempt(tenant: $tenant, id: $id, invocation: 'call-' . $id);
}

function budgetAttempt(string $tenant, string $id, string $invocation): Reservation
{
    return Reservation::create(scope: new BudgetScope(tenant: $tenant, currency: 'USD', priceRevision: 'one'), key: new ReservationKey(id: $id, invocation: $invocation, attempt: 'attempt-' . $id), ceiling: 60);
}

function budgetWriter(string $dsn): Connection
{
    $params = match (true) {
        str_starts_with($dsn, 'sqlite:') => new ConnectionParams(driver: 'pdo_sqlite', database: substr($dsn, 7), driverOptions: [PDO::ATTR_TIMEOUT => 15]),
        str_starts_with($dsn, 'mysql:') => new ConnectionParams(driver: 'pdo_mysql', host: '127.0.0.1', port: mariaPort(), database: 'budget_proof', username: 'agent', password: mariaPassword()),
        default => new ConnectionParams(driver: 'pdo_pgsql', host: getenv('PGHOST') ?: 'localhost', port: 5432, database: 'budget_proof', username: getenv('USER') ?: ''),
    };
    $db = (new ConnectionFactory())->createConnection($params);
    $db->executeStatement(match ($params->driver) {
        'pdo_sqlite' => 'PRAGMA busy_timeout = 15000',
        'pdo_mysql' => 'SET SESSION innodb_lock_wait_timeout = 15',
        default => "SET lock_timeout = '15s'",
    });

    return $db;
}

function budgetWrite(string $dsn, string $tenant, BudgetEntry $next): BudgetDecision
{
    return (new DatabaseBudgetStore(budgetWriter($dsn)))->apply($tenant, $next);
}

function verifyLateReceipt(string $dsn): void
{
    $tenant = 'signed-evidence';
    provisionBudget($dsn, $tenant);
    $r = budgetRequest($tenant, 'late');
    verifyBudget(BudgetDecision::Apply === budgetWrite($dsn, $tenant, BudgetEntry::reserve($r)), 'reserve for evidence');
    verifyBudget(BudgetDecision::Apply === budgetWrite($dsn, $tenant, BudgetEntry::hold($r)), 'hold for evidence');
    $pair = sodium_crypto_sign_keypair();
    $key = sodium_crypto_sign_publickey($pair);
    $receipt = ChargeReceipt::forEntry(BudgetEntry::commit($r, 17), 'synthetic-42');
    $signature = sodium_crypto_sign_detached($receipt->message('fixture'), sodium_crypto_sign_secretkey($pair));
    $authority = new DatabaseChargeAuthority(writer: budgetWriter($dsn), source: 'fixture', publicKey: $key);
    verifyBudget(BudgetDecision::Apply === $authority->record($tenant, $receipt, $signature), 'durable receipt');
    unset($authority, $pair);
    $writer = budgetWriter($dsn);
    $fresh = new DatabaseChargeAuthority(writer: $writer, source: 'fixture', publicKey: $key);
    $ledger = new DatabaseBudgetStore($writer);
    verifyBudget(BudgetDecision::Replay === $fresh->record($tenant, $receipt, $signature), 'identical receipt replay');
    verifyBudget(BudgetDecision::Apply === $ledger->reconcile($tenant, $r, $fresh), 'late settlement');
    verifyBudget(BudgetDecision::Replay === $ledger->reconcile($tenant, $r, $fresh), 'duplicate settlement');
    $row = $writer->executeQuery('SELECT admission_spent, reserved_micros FROM kc_ai_budget WHERE tenant_id = ?', [$tenant])->fetchNumeric();
    verifyBudget([17, 0] === $row, 'single confirmed charge');
    echo "PASS signed receipt, fresh connection, single late settlement and replay\n";
}

function provisionBudget(string $dsn, string $tenant, int $limit = 100): void
{
    connectBudget($dsn)->prepare('INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros) VALUES (?, ?, ?, ?)')->execute([$tenant, 'USD', 'one', $limit]);
}

/** @return array{int, int} spent and reserved */
function budgetBalance(string $dsn, string $tenant): array
{
    $query = connectBudget($dsn)->prepare('SELECT admission_spent, reserved_micros FROM kc_ai_budget WHERE tenant_id = ?');
    $query->execute([$tenant]);

    return $query->fetch(PDO::FETCH_NUM);
}

/**
 * Starts the workers, lets all of them go at once, and returns the decision that each one got.
 *
 * @param Closure(int): BudgetDecision $work
 *
 * @return array<int, string> name of the decision by number of the worker
 */
function budgetRace(int $workers, Closure $work): array
{
    [$inside, $outside] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    $children = [];
    for ($index = 0; $index < $workers; ++$index) {
        $pid = pcntl_fork();
        verifyBudget($pid >= 0, 'fork');
        if (0 === $pid) {
            fclose($outside);
            stream_set_read_buffer($inside, 0);
            verifyBudget('x' === stream_socket_recvfrom($inside, 1), 'barrier');
            fwrite($inside, $index . ' ' . $work($index)->name . "\n");
            exit(0);
        }
        $children[] = $pid;
    }
    fclose($inside);
    fwrite($outside, str_repeat('x', $workers));
    $decisions = [];
    while (2 === fscanf($outside, '%d %s', $index, $name)) {
        $decisions[$index] = $name;
    }
    foreach ($children as $pid) {
        verifyBudget(pcntl_waitpid($pid, $status) === $pid && pcntl_wifexited($status) && 0 === pcntl_wexitstatus($status), 'worker failed');
    }
    ksort($decisions);

    return $decisions;
}

/** @param array<string, int> $expected */
function verifyDecisions(array $expected, array $decisions, string $case): void
{
    $counted = array_count_values($decisions);
    ksort($expected);
    ksort($counted);
    verifyBudget($expected === $counted, $case . ': ' . json_encode($counted));
}

function proveOneReservation(string $dsn, int $workers): void
{
    $tenant = "same-reservation-{$workers}";
    provisionBudget($dsn, $tenant);
    $decisions = budgetRace($workers, static fn(): BudgetDecision => budgetWrite($dsn, $tenant, BudgetEntry::reserve(budgetRequest($tenant, 'shared'))));
    verifyDecisions(['Apply' => 1, 'Replay' => $workers - 1], $decisions, $tenant);
    verifyBudget([0, 60] === budgetBalance($dsn, $tenant), 'one ceiling');
    echo "PASS {$workers} workers with one reservation: one may call, the others replay\n";
}

function proveLimitOfTheAccount(string $dsn, int $workers): void
{
    $tenant = "own-invocations-{$workers}";
    provisionBudget($dsn, $tenant);
    $decisions = budgetRace($workers, static fn(int $index): BudgetDecision => budgetWrite($dsn, $tenant, BudgetEntry::reserve(budgetRequest($tenant, "r{$index}"))));
    verifyDecisions(['Apply' => 1, 'Denied' => $workers - 1], $decisions, $tenant);
    verifyBudget([0, 60] === budgetBalance($dsn, $tenant), 'one ceiling');
    echo "PASS {$workers} workers with own invocations: the account has room for one\n";
}

function proveOneOpenAttempt(string $dsn, int $workers): void
{
    $tenant = "own-attempts-{$workers}";
    provisionBudget($dsn, $tenant, limit: 60 * ($workers + 1));
    $attempt = static fn(int $index): Reservation => budgetAttempt(tenant: $tenant, id: "r{$index}", invocation: 'one-question');
    $decisions = budgetRace($workers, static fn(int $index): BudgetDecision => budgetWrite($dsn, $tenant, BudgetEntry::reserve($attempt($index))));
    verifyDecisions(['Apply' => 1, 'Conflict' => $workers - 1], $decisions, $tenant);
    verifyBudget([0, 60] === budgetBalance($dsn, $tenant), 'one open attempt');
    $open = $attempt(array_search('Apply', $decisions, true));
    verifyBudget(BudgetDecision::Apply === budgetWrite($dsn, $tenant, BudgetEntry::commit($open, 27)), 'charge of the open attempt');
    verifyBudget(BudgetDecision::Apply === budgetWrite($dsn, $tenant, BudgetEntry::reserve($attempt($workers))), 'next attempt');
    verifyBudget([27, 60] === budgetBalance($dsn, $tenant), 'one charge and one open attempt');
    echo "PASS {$workers} workers with own attempts of one invocation: one may call, the next after its charge\n";
}

function proveOneSettlement(string $dsn, int $workers): void
{
    $tenant = "settlement-{$workers}";
    provisionBudget($dsn, $tenant);
    $r = budgetRequest($tenant, 'shared');
    verifyBudget(BudgetDecision::Apply === budgetWrite($dsn, $tenant, BudgetEntry::reserve($r)), 'reserve before settlement');
    verifyBudget(BudgetDecision::Apply === budgetWrite($dsn, $tenant, BudgetEntry::hold($r)), 'hold before settlement');
    $decisions = budgetRace($workers, static fn(int $index): BudgetDecision => budgetWrite($dsn, $tenant, 0 === $index % 2 ? BudgetEntry::commit($r, 27) : BudgetEntry::release($r)));
    verifyDecisions(['Apply' => 1, 'Replay' => intdiv($workers, 2) - 1, 'Conflict' => intdiv($workers, 2)], $decisions, $tenant);
    $charged = 0 === array_search('Apply', $decisions, true) % 2;
    verifyBudget([$charged ? 27 : 0, 0] === budgetBalance($dsn, $tenant), 'settlement and balance disagree');
    echo "PASS {$workers} workers with a charge or a release: the first one counts, once\n";
}

$engine = $argv[1] ?? 'sqlite';
verifyBudget(\in_array($engine, ['sqlite', 'pgsql', 'mariadb', 'mysql'], true), 'unsupported engine');
$file = 'sqlite' === $engine ? tempnam(sys_get_temp_dir(), 'budget-') : null;
$dsn = match ($engine) {
    'mariadb', 'mysql' => 'mysql:host=127.0.0.1;port=' . mariaPort() . ';dbname=budget_proof;charset=utf8mb4',
    'pgsql' => 'pgsql:dbname=budget_proof',
    default => 'sqlite:' . $file,
};
$db = connectBudget($dsn);
if ('sqlite' === $engine) {
    // Establish WAL before the workers start opening independent connections.
    // The driver also sets journal_mode at connect time, before any later PRAGMA.
    verifyBudget('wal' === $db->query('PRAGMA journal_mode=WAL')->fetchColumn(), 'WAL initialization');
}
$db->exec(file_get_contents(dirname(__DIR__) . '/resources/database/budget.sql'));
$db->exec(file_get_contents(dirname(__DIR__) . '/resources/database/charge-receipts.sql'));
verifyLateReceipt($dsn);
echo $engine . ' ' . $db->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n";
unset($db);

foreach ([4, 16] as $workers) {
    proveOneReservation($dsn, $workers);
    proveLimitOfTheAccount($dsn, $workers);
    proveOneOpenAttempt($dsn, $workers);
    proveOneSettlement($dsn, $workers);
}

provisionBudget($dsn, 'rollback');
provisionBudget($dsn, 'foreign');
$request = budgetRequest('rollback', 'shared');
$reserve = BudgetEntry::reserve($request);
verifyBudget(BudgetDecision::Denied === budgetWrite($dsn, 'foreign', $reserve), 'forged tenant');
verifyBudget(BudgetDecision::Apply === budgetWrite($dsn, 'foreign', BudgetEntry::reserve(budgetRequest('foreign', 'shared'))), 'independent tenant');
$db = connectBudget($dsn);
$db->exec('sqlite' === $engine
    ? "CREATE TRIGGER interrupt_write BEFORE UPDATE OF reserved_micros ON kc_ai_budget BEGIN SELECT RAISE(ABORT, 'interrupted'); END"
    : "ALTER TABLE kc_ai_budget ADD CONSTRAINT interrupt_write CHECK (tenant_id <> 'rollback' OR reserved_micros = 0)");
try {
    budgetWrite($dsn, 'rollback', $reserve);
    throw new LogicException('missing interruption');
} catch (BudgetStorageException $error) {
    verifyBudget(5705 === $error->getCode() && null === $error->getPrevious(), 'unsafe storage failure');
}
$db->exec('sqlite' === $engine ? 'DROP TRIGGER interrupt_write' : 'ALTER TABLE kc_ai_budget DROP CONSTRAINT interrupt_write');
verifyBudget(0 === (int) $db->query("SELECT count(*) FROM kc_ai_reservation WHERE tenant_id='rollback'")->fetchColumn(), 'partial insert');
verifyBudget(BudgetDecision::Apply === budgetWrite($dsn, 'rollback', $reserve), 'rollback');
verifyBudget(BudgetDecision::Apply === budgetWrite($dsn, 'rollback', BudgetEntry::hold($request)), 'hold');
$other = BudgetEntry::reserve(budgetRequest('rollback', 'other'));
verifyBudget(BudgetDecision::Denied === budgetWrite($dsn, 'rollback', $other), 'held ceiling');
$charge = BudgetEntry::commit($request, 61);
verifyBudget(BudgetDecision::Apply === budgetWrite($dsn, 'rollback', $charge), 'settle overrun');
verifyBudget(BudgetDecision::Replay === budgetWrite($dsn, 'rollback', $charge), 'duplicate charge');
verifyBudget(BudgetDecision::Conflict === budgetWrite($dsn, 'rollback', BudgetEntry::release($request)), 'release after commit');
$db = connectBudget($dsn);
verifyBudget(1 === (int) $db->query("SELECT count(*) FROM kc_ai_budget WHERE tenant_id='rollback' AND blocked=1 AND admission_spent=61 AND reserved_micros=0")->fetchColumn(), 'overrun retained');
echo "PASS interruption, rollback, retained ceiling, overrun and replay\n";
if (null !== $file) {
    unset($db);
    unlink($file);
}
