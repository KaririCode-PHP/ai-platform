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

function migratedBudget(PDO $db): void
{
    $dir = dirname(__DIR__) . '/resources/database/migrations/';
    $db->exec(file_get_contents(__DIR__ . '/ci/budget-legacy.sql'));
    $db->exec("INSERT INTO kc_ai_budget (tenant_id,currency,price_revision,limit_micros,reserved_micros) VALUES ('legacy','USD','one',100,40)");
    $db->exec("INSERT INTO kc_ai_reservation VALUES ('legacy','r1','inv','USD','one',40,'reserved',NULL)");
    $db->exec(file_get_contents($dir . '20261227_add_reservation_attempt_id.mariadb.sql'));
    $db->exec(file_get_contents($dir . '20261227_add_invocation_budget.mariadb.sql'));
    verifyBudget(0 === $db->exec("UPDATE kc_ai_budget SET blocked = blocked WHERE tenant_id = 'legacy'"), 'expected changed-row semantics');
    verifyBudget('r1' === $db->query("SELECT attempt_id FROM kc_ai_reservation WHERE reservation_id = 'r1'")->fetchColumn(), 'attempt backfill');
    $db->exec("INSERT INTO kc_ai_invocation_budget VALUES ('legacy','inv','USD','one',80)");
    $sql = "INSERT INTO kc_ai_reservation (tenant_id,reservation_id,invocation_id,currency,price_revision,ceiling_micros,state,attempt_id) VALUES ('legacy','r2','inv','USD','one',40,'reserved',?)";
    foreach (['r1', null] as $invalid) {
        try {
            $db->prepare($sql)->execute([$invalid]);
            throw new LogicException('Invalid attempt accepted.');
        } catch (PDOException $failure) {
            verifyBudget('23000' === $failure->getCode(), 'expected integrity constraint');
        }
    }
    $db->prepare($sql)->execute(['a2']);
    verifyBudget(80 === (int) $db->query('SELECT SUM(ceiling_micros) FROM kc_ai_reservation')->fetchColumn(), 'multiple attempts');
    $db->exec("UPDATE kc_ai_budget SET reserved_micros = 80 WHERE tenant_id = 'legacy'");
    echo "PASS migration, backfill, unique and non-null attempts, changed-row semantics\n";
}

function budgetRequest(string $tenant, string $id): Reservation
{
    return Reservation::create(scope: new BudgetScope(tenant: $tenant, currency: 'USD', priceRevision: 'one'), key: new ReservationKey(id: $id, invocation: 'call-' . $id, attempt: 'attempt-1'), ceiling: 60);
}

function budgetWriter(string $dsn): Connection
{
    $params = match (true) {
        str_starts_with($dsn, 'sqlite:') => new ConnectionParams(driver: 'pdo_sqlite', database: substr($dsn, 7), driverOptions: [PDO::ATTR_TIMEOUT => 15]),
        str_starts_with($dsn, 'mysql:') => new ConnectionParams(driver: 'pdo_mysql', host: '127.0.0.1', port: 13306, database: 'budget_proof', username: 'agent', password: mariaPassword()),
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

function provisionBudget(string $dsn, string $tenant): void
{
    connectBudget($dsn)->prepare('INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros) VALUES (?, ?, ?, ?)')->execute([$tenant, 'USD', 'one', 100]);
}

function budgetRace(string $dsn, int $workers, bool $same, bool $settle = false): void
{
    $tenant = 'tenant-' . $workers . ($same ? '-same' : '-different');
    if ($settle) {
        $tenant .= '-settlement';
    }
    provisionBudget($dsn, $tenant);
    if ($settle) {
        $r = budgetRequest($tenant, 'shared');
        verifyBudget(BudgetDecision::Apply === budgetWrite($dsn, $tenant, BudgetEntry::reserve($r)), 'reserve before settlement');
        verifyBudget(BudgetDecision::Apply === budgetWrite($dsn, $tenant, BudgetEntry::hold($r)), 'hold before settlement');
    }
    [$reader, $writer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    $children = [];
    for ($index = 0; $index < $workers; ++$index) {
        $pid = pcntl_fork();
        verifyBudget($pid >= 0, 'fork');
        if (0 === $pid) {
            fclose($writer);
            stream_set_read_buffer($reader, 0);
            verifyBudget('x' === stream_socket_recvfrom($reader, 1), 'barrier');
            $request = budgetRequest($tenant, $same ? 'shared' : 'id-' . $index);
            $entry = $settle
                ? (0 === $index % 2 ? BudgetEntry::commit($request, 27) : BudgetEntry::release($request))
                : BudgetEntry::reserve($request);
            $decision = budgetWrite($dsn, $tenant, $entry);
            exit(match ($decision) {
                BudgetDecision::Apply => 0,
                BudgetDecision::Replay => 10,
                BudgetDecision::Denied => 11,
                BudgetDecision::Conflict => 12,
            });
        }
        $children[] = $pid;
    }
    fclose($reader);
    fwrite($writer, str_repeat('x', $workers));
    fclose($writer);
    $outcomes = [];
    $winner = null;
    foreach ($children as $index => $pid) {
        verifyBudget(pcntl_waitpid($pid, $status) === $pid && pcntl_wifexited($status), 'worker failed');
        $code = pcntl_wexitstatus($status);
        $outcomes[] = $code;
        if (0 === $code) {
            $winner = $index;
        }
    }
    sort($outcomes);
    $expected = $settle
        ? [0, ...array_fill(0, intdiv($workers, 2) - 1, 10), ...array_fill(0, intdiv($workers, 2), 12)]
        : [0, ...array_fill(0, $workers - 1, $same ? 10 : 11)];
    verifyBudget($expected === $outcomes, 'unexpected transaction outcomes');
    $db = connectBudget($dsn);
    if ($settle) {
        $committed = 0 === $winner % 2;
        $query = $db->prepare('SELECT e.state, e.actual_micros, a.reserved_micros, a.admission_spent FROM kc_ai_reservation e JOIN kc_ai_budget a ON a.tenant_id=e.tenant_id WHERE a.tenant_id=?');
        $query->execute([$tenant]);
        $expectedRow = $committed ? ['committed', 27, 0, 27] : ['released', null, 0, 0];
        verifyBudget([$expectedRow] === $query->fetchAll(PDO::FETCH_NUM), 'settlement and balance disagree');
        echo "PASS $tenant one settlement, exact replays and conflicts\n";

        return;
    }
    $check = $db->prepare('SELECT count(*) FROM kc_ai_reservation e JOIN kc_ai_budget a ON a.tenant_id=e.tenant_id WHERE a.tenant_id=? AND a.reserved_micros=60 AND a.admission_spent=0');
    $check->execute([$tenant]);
    verifyBudget(1 === (int) $check->fetchColumn(), 'inconsistent account');
    echo "PASS $tenant one reservation and one dispatch permit\n";
}

$engine = $argv[1] ?? 'sqlite';
verifyBudget(\in_array($engine, ['sqlite', 'pgsql', 'mariadb'], true), 'unsupported engine');
$file = 'sqlite' === $engine ? tempnam(sys_get_temp_dir(), 'budget-') : null;
$dsn = match ($engine) {
    'mariadb' => 'mysql:host=127.0.0.1;port=13306;dbname=budget_proof;charset=utf8mb4',
    'pgsql' => 'pgsql:dbname=budget_proof',
    default => 'sqlite:' . $file,
};
$db = connectBudget($dsn);
if ('sqlite' === $engine) {
    // Establish WAL before the workers start opening independent connections.
    // The driver also sets journal_mode at connect time, before any later PRAGMA.
    verifyBudget('wal' === $db->query('PRAGMA journal_mode=WAL')->fetchColumn(), 'WAL initialization');
}
if ('mariadb' === $engine) {
    migratedBudget($db);
} else {
    $db->exec(file_get_contents(dirname(__DIR__) . '/resources/database/budget.sql'));
}
$db->exec(file_get_contents(dirname(__DIR__) . '/resources/database/charge-receipts.sql'));
verifyLateReceipt($dsn);
echo $engine . ' ' . $db->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n";
unset($db);

foreach ([4, 16] as $workers) {
    budgetRace($dsn, $workers, true);
    budgetRace($dsn, $workers, false);
    budgetRace(dsn: $dsn, workers: $workers, same: true, settle: true);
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
