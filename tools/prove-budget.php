<?php

declare(strict_types=1);

/*
 * Proves the budget store on a real database: 4 and then 16 processes compete for one account, and a write that
 * breaks off leaves nothing behind.
 *
 *     php tools/prove-budget.php sqlite|pgsql|mariadb|mysql
 *
 * It creates the tables, so give it an empty database named budget_proof that nobody else uses:
 *
 * - sqlite: a temporary file.
 * - pgsql: the server of PGHOST and the user of USER.
 * - mariadb and mysql: 127.0.0.1, the port of KC_BUDGET_PROOF_PORT (13306 without it), the user "agent" and the
 *   password of MARIADB_PASSWORD. KC_BUDGET_PROOF_MARIA=1 confirms that this server is there for the proof.
 */

use KaririCode\AI\Platform\Contract\ChargeAuthority;
use KaririCode\AI\Platform\Core\ChargeReceiptJson;
use KaririCode\AI\Platform\Enum\BudgetDecision;
use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Exception\BudgetStorageException;
use KaririCode\AI\Platform\Integration\Database\DatabaseBudgetStore;
use KaririCode\AI\Platform\Integration\Database\DatabaseChargeAuthority;
use KaririCode\AI\Platform\ValueObject\BudgetEntry;
use KaririCode\AI\Platform\ValueObject\BudgetScope;
use KaririCode\AI\Platform\ValueObject\ChargeReceipt;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\RequestDigest;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\AI\Platform\ValueObject\ReservationKey;
use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\ValueObject\ConnectionParams;

require dirname(__DIR__) . '/vendor/autoload.php';

function verify(bool $condition, string $case): void
{
    if (!$condition) {
        throw new LogicException($case);
    }
}

function verifyAnswer(string $expected, string $answer, string $case): void
{
    verify($expected === $answer, "{$case}: {$answer} instead of {$expected}");
}

function verifyBalance(string $dsn, string $tenant, int $spent, int $reserved): void
{
    $query = administrator($dsn)->prepare('SELECT admission_spent, reserved_micros FROM kc_ai_budget WHERE tenant_id = ?');
    $query->execute([$tenant]);
    $balance = $query->fetch(PDO::FETCH_NUM);
    verify([$spent, $reserved] === $balance, "balance of {$tenant}: " . json_encode($balance));
}

function mariaPassword(): string
{
    $password = getenv('MARIADB_PASSWORD');
    verify('1' === getenv('KC_BUDGET_PROOF_MARIA') && is_string($password) && '' !== $password, 'KC_BUDGET_PROOF_MARIA=1 and MARIADB_PASSWORD are required');

    return $password;
}

function mariaPort(): int
{
    return (int) (getenv('KC_BUDGET_PROOF_PORT') ?: 13306);
}

/** A plain connection for the tables and for looking at the result. */
function administrator(string $dsn): PDO
{
    [$user, $password] = str_starts_with($dsn, 'mysql:') ? ['agent', mariaPassword()] : [null, null];
    $db = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec(waitingForLocks($db->getAttribute(PDO::ATTR_DRIVER_NAME)));

    return $db;
}

/** A connection of its own, as another process has it. */
function writer(string $dsn): Connection
{
    $params = match (true) {
        str_starts_with($dsn, 'sqlite:') => new ConnectionParams(driver: 'pdo_sqlite', database: substr($dsn, 7), driverOptions: [PDO::ATTR_TIMEOUT => 15]),
        str_starts_with($dsn, 'mysql:') => new ConnectionParams(driver: 'pdo_mysql', host: '127.0.0.1', port: mariaPort(), database: 'budget_proof', username: 'agent', password: mariaPassword()),
        default => new ConnectionParams(driver: 'pdo_pgsql', host: getenv('PGHOST') ?: 'localhost', port: 5432, database: 'budget_proof', username: getenv('USER') ?: ''),
    };
    $db = (new ConnectionFactory())->createConnection($params);
    $db->executeStatement(waitingForLocks(substr($params->driver, 4)));

    return $db;
}

function waitingForLocks(string $driver): string
{
    return match ($driver) {
        'sqlite' => 'PRAGMA busy_timeout = 15000',
        'mysql' => 'SET SESSION innodb_lock_wait_timeout = 15',
        default => "SET lock_timeout = '15s'",
    };
}

function openAccount(string $dsn, string $tenant, int $limit = 100): void
{
    administrator($dsn)->prepare('INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros) VALUES (?, ?, ?, ?)')->execute([$tenant, 'USD', 'one', $limit]);
}

function reservation(string $tenant, string $name, string $invocation = ''): Reservation
{
    return Reservation::create(
        scope: new BudgetScope(tenant: $tenant, currency: 'USD', priceRevision: 'one'),
        key: new ReservationKey(id: 'reservation-of-' . $name, invocation: $invocation ?: 'call-' . $name, attempt: 'attempt-' . $name),
        ceiling: 60,
    );
}

function reserve(string $dsn, Reservation $r, string $question = 'Is invoice 42 paid?', ?string $tenant = null): string
{
    $request = RequestDigest::of(new ChatRequest($question, ChatCapability::StructuredResponse, new ObjectSchema([])));

    return (new DatabaseBudgetStore(writer($dsn)))->reserve($tenant ?? $r->scope->tenant, $r, $request)->name;
}

function hold(string $dsn, Reservation $r): string
{
    return (new DatabaseBudgetStore(writer($dsn)))->hold($r->scope->tenant, $r)->name;
}

/** The state that the account has afterwards, or the refusal. */
function settle(string $dsn, Reservation $r, ChargeAuthority $authority): string
{
    $settled = (new DatabaseBudgetStore(writer($dsn)))->settle($r->scope->tenant, $r, $authority);

    return $settled instanceof BudgetDecision ? $settled->name : $settled->state->name;
}

function evidence(BudgetEntry $entry): ChargeAuthority
{
    return new readonly class ($entry) implements ChargeAuthority {
        public function __construct(private BudgetEntry $entry) {}

        public function confirmed(Reservation $reservation): BudgetEntry
        {
            return $this->entry;
        }
    };
}

/**
 * Starts the workers, lets all of them go at once, and returns what each one got.
 *
 * @param Closure(int): string $work
 *
 * @return array<int, string> answer by number of the worker
 */
function race(int $workers, Closure $work): array
{
    [$inside, $outside] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    $children = [];
    for ($index = 0; $index < $workers; ++$index) {
        $pid = pcntl_fork();
        verify($pid >= 0, 'fork');
        if (0 === $pid) {
            try {
                fclose($outside);
                stream_set_read_buffer($inside, 0);
                verify('x' === stream_socket_recvfrom($inside, 1), 'barrier');
                fwrite($inside, $index . ' ' . $work($index) . "\n");
                exit(0);
            } catch (Throwable $error) {
                fwrite(STDERR, "worker {$index}: {$error->getMessage()}\n");
                exit(1);
            }
        }
        $children[] = $pid;
    }
    fclose($inside);
    fwrite($outside, str_repeat('x', $workers));
    $answers = [];
    while (2 === fscanf($outside, '%d %s', $index, $answer)) {
        $answers[$index] = $answer;
    }
    foreach ($children as $pid) {
        verify(pcntl_waitpid($pid, $status) === $pid && pcntl_wifexited($status) && 0 === pcntl_wexitstatus($status), 'worker failed');
    }

    return $answers;
}

/**
 * @param array<string, int> $expected how often each answer occurs
 * @param array<int, string> $answers
 */
function verifyAnswers(array $expected, array $answers, string $case): void
{
    $counted = array_count_values($answers);
    ksort($expected);
    ksort($counted);
    verify($expected === $counted, $case . ': ' . json_encode($counted));
}

function proveOneReservation(string $dsn, int $workers): void
{
    $tenant = "same-reservation-{$workers}";
    openAccount($dsn, $tenant);
    $answers = race($workers, static fn(): string => reserve($dsn, reservation($tenant, 'shared')));
    verifyAnswers(['Apply' => 1, 'Replay' => $workers - 1], $answers, $tenant);
    verifyBalance($dsn, $tenant, 0, 60);
    echo "PASS {$workers} workers with one reservation: one may call, the others replay\n";
}

function proveOneRequest(string $dsn, int $workers): void
{
    $tenant = "two-questions-{$workers}";
    openAccount($dsn, $tenant);
    $answers = race($workers, static fn(int $index): string => reserve($dsn, reservation($tenant, 'shared'), 0 === $index % 2 ? 'Is invoice 42 paid?' : 'Is invoice 43 paid?'));
    verifyAnswers(['Apply' => 1, 'Replay' => intdiv($workers, 2) - 1, 'Conflict' => intdiv($workers, 2)], $answers, $tenant);
    verifyBalance($dsn, $tenant, 0, 60);
    echo "PASS {$workers} workers with one reservation and two questions: one may call, the other question is a conflict\n";
}

function proveLimitOfTheAccount(string $dsn, int $workers): void
{
    $tenant = "own-invocations-{$workers}";
    openAccount($dsn, $tenant);
    $answers = race($workers, static fn(int $index): string => reserve($dsn, reservation($tenant, (string) $index)));
    verifyAnswers(['Apply' => 1, 'Denied' => $workers - 1], $answers, $tenant);
    verifyBalance($dsn, $tenant, 0, 60);
    echo "PASS {$workers} workers with own invocations: the account has room for one\n";
}

function proveOneOpenAttempt(string $dsn, int $workers): void
{
    $tenant = "own-attempts-{$workers}";
    openAccount($dsn, $tenant, limit: 60 * ($workers + 1));
    $attempt = static fn(int $index): Reservation => reservation($tenant, (string) $index, 'one-question');
    $answers = race($workers, static fn(int $index): string => reserve($dsn, $attempt($index)));
    verifyAnswers(['Apply' => 1, 'Conflict' => $workers - 1], $answers, $tenant);
    verifyBalance($dsn, $tenant, 0, 60);
    $open = $attempt(array_search('Apply', $answers, true));
    verifyAnswer('Committed', settle($dsn, $open, evidence(BudgetEntry::commit($open, 27))), 'charge of the open attempt');
    verifyAnswer('Apply', reserve($dsn, $attempt($workers)), 'next attempt');
    verifyBalance($dsn, $tenant, 27, 60);
    echo "PASS {$workers} workers with own attempts of one invocation: one may call, the next after its charge\n";
}

function proveOneSettlement(string $dsn, int $workers): void
{
    $tenant = "settlement-{$workers}";
    openAccount($dsn, $tenant);
    $r = reservation($tenant, 'shared');
    verifyAnswer('Apply', reserve($dsn, $r), 'reserve before the settlement');
    verifyAnswer('Apply', hold($dsn, $r), 'hold before the settlement');
    $answers = race($workers, static fn(int $index): string => settle($dsn, $r, evidence(0 === $index % 2 ? BudgetEntry::commit($r, 27) : BudgetEntry::release($r))));
    $first = in_array('Committed', $answers, true) ? 'Committed' : 'Released';
    verifyAnswers([$first => intdiv($workers, 2), 'Conflict' => intdiv($workers, 2)], $answers, $tenant);
    verifyBalance($dsn, $tenant, 'Committed' === $first ? 27 : 0, 0);
    echo "PASS {$workers} workers with a charge or a release: the first evidence counts, once\n";
}

function proveSignedCharge(string $dsn): void
{
    $tenant = 'signed-charge';
    openAccount($dsn, $tenant);
    $r = reservation($tenant, 'late');
    $pair = sodium_crypto_sign_keypair();
    $authority = static fn(): DatabaseChargeAuthority => new DatabaseChargeAuthority(connection: writer($dsn), source: 'fixture', publicKey: sodium_crypto_sign_publickey($pair));
    $receipt = ChargeReceipt::forEntry(BudgetEntry::commit($r, 17), 'synthetic-42');
    $signature = sodium_crypto_sign_detached(ChargeReceiptJson::write($receipt, 'fixture'), sodium_crypto_sign_secretkey($pair));

    // The process that called the model has died, so the row is still reserved.
    verifyAnswer('Apply', reserve($dsn, $r), 'reserve before the receipt');
    verifyAnswer('Reserved', settle($dsn, $r, $authority()), 'settle without a receipt');
    verifyAnswer('Denied', settle($dsn, $r, evidence(BudgetEntry::release($r))), 'release while the call may run');
    verifyAnswer('Apply', $authority()->record($tenant, $receipt, $signature)->name, 'receipt');
    verifyAnswer('Replay', $authority()->record($tenant, $receipt, $signature)->name, 'same receipt again');
    verifyAnswer('Committed', settle($dsn, $r, $authority()), 'settle with the receipt');
    verifyAnswer('Committed', settle($dsn, $r, $authority()), 'settle again');
    verifyBalance($dsn, $tenant, 17, 0);
    echo "PASS a signed receipt settles a call whose process died, once\n";
}

function proveLongestNames(string $dsn): void
{
    $name = str_repeat('é', 128);
    openAccount($dsn, $name);
    $r = Reservation::create(
        scope: new BudgetScope(tenant: $name, currency: 'USD', priceRevision: 'one'),
        key: new ReservationKey(id: str_repeat('k', 255), invocation: $name, attempt: $name),
        ceiling: 60,
    );
    verifyAnswer('Apply', reserve($dsn, $r), 'longest names');
    verifyAnswer('Replay', reserve($dsn, $r), 'longest names again');
    verifyBalance($dsn, $name, 0, 60);
    echo "PASS the longest names are stored and found again\n";
}

function proveInterruption(string $dsn, string $engine): void
{
    openAccount($dsn, 'rollback');
    openAccount($dsn, 'foreign');
    $r = reservation('rollback', 'shared');
    verifyAnswer('Denied', reserve($dsn, $r, tenant: 'foreign'), 'forged tenant');
    verifyAnswer('Apply', reserve($dsn, reservation('foreign', 'shared')), 'same key of another tenant');
    $db = administrator($dsn);
    $db->exec('sqlite' === $engine
        ? "CREATE TRIGGER interrupt_write BEFORE UPDATE OF reserved_micros ON kc_ai_budget BEGIN SELECT RAISE(ABORT, 'interrupted'); END"
        : "ALTER TABLE kc_ai_budget ADD CONSTRAINT interrupt_write CHECK (tenant_id <> 'rollback' OR reserved_micros = 0)");
    try {
        reserve($dsn, $r);
        throw new LogicException('missing interruption');
    } catch (BudgetStorageException $error) {
        verify('[AIP_5705] The transaction of the budget could not be confirmed.' === $error->getMessage() && null !== $error->getPrevious(), 'the failure has no cause');
    }
    $db->exec('sqlite' === $engine ? 'DROP TRIGGER interrupt_write' : 'ALTER TABLE kc_ai_budget DROP CONSTRAINT interrupt_write');
    verify(0 === (int) $db->query("SELECT count(*) FROM kc_ai_reservation WHERE tenant_id = 'rollback'")->fetchColumn(), 'partial insert');
    verifyAnswer('Apply', reserve($dsn, $r), 'reserve after the rollback');
    verifyAnswer('Apply', hold($dsn, $r), 'hold');
    verifyAnswer('Denied', reserve($dsn, reservation('rollback', 'other')), 'the held ceiling is still taken');
    verifyAnswer('Committed', settle($dsn, $r, evidence(BudgetEntry::commit($r, 61))), 'charge above the ceiling');
    verifyAnswer('Committed', settle($dsn, $r, evidence(BudgetEntry::commit($r, 61))), 'same charge again');
    verifyAnswer('Conflict', settle($dsn, $r, evidence(BudgetEntry::release($r))), 'release after the charge');
    verifyBalance($dsn, 'rollback', 61, 0);
    verify(1 === (int) $db->query("SELECT blocked FROM kc_ai_budget WHERE tenant_id = 'rollback'")->fetchColumn(), 'the overrun blocks the account');
    echo "PASS an interrupted write leaves nothing, a held ceiling stays, an overrun blocks the account\n";
}

$engine = $argv[1] ?? 'sqlite';
verify(\in_array($engine, ['sqlite', 'pgsql', 'mariadb', 'mysql'], true), 'unknown engine');
$file = 'sqlite' === $engine ? tempnam(sys_get_temp_dir(), 'budget-') : null;
$dsn = match ($engine) {
    'mariadb', 'mysql' => 'mysql:host=127.0.0.1;port=' . mariaPort() . ';dbname=budget_proof;charset=utf8mb4',
    'pgsql' => 'pgsql:dbname=budget_proof',
    default => 'sqlite:' . $file,
};

try {
    $db = administrator($dsn);
    if ('sqlite' === $engine) {
        // The workers open connections of their own at the same moment, so the mode is set before.
        verify('wal' === $db->query('PRAGMA journal_mode=WAL')->fetchColumn(), 'WAL');
    }
    foreach (['budget', 'charge-receipts'] as $name) {
        $db->exec(file_get_contents(dirname(__DIR__) . "/resources/database/{$name}.sql"));
    }
    echo $engine . ' ' . $db->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n";
    unset($db);

    foreach ([4, 16] as $workers) {
        proveOneReservation($dsn, $workers);
        proveOneRequest($dsn, $workers);
        proveLimitOfTheAccount($dsn, $workers);
        proveOneOpenAttempt($dsn, $workers);
        proveOneSettlement($dsn, $workers);
    }
    proveLongestNames($dsn);
    proveSignedCharge($dsn);
    proveInterruption($dsn, $engine);
} finally {
    if (null !== $file) {
        array_map(unlink(...), glob($file . '*'));
    }
}
