<?php

declare(strict_types=1);

/*
 * Proves the budget store on a real database: 4 and then 16 processes compete for one account, a process dies, names
 * differ only in case, a person changes an account while a call is open, and a write breaks off.
 *
 *     php tools/prove-budget.php sqlite|pgsql|mariadb|mysql
 *
 * tools/ci/prove-budget-on.sh starts a server in a container and runs this on it. To take a server of your own, give it
 * an empty database named budget_proof that nobody else uses. This creates the tables and changes its settings:
 *
 * - sqlite: a temporary file.
 * - pgsql: the server of PGHOST, the user of USER and the password of PGPASSWORD.
 * - mariadb and mysql: the server of KC_BUDGET_PROOF_HOST (127.0.0.1 without it), the port of KC_BUDGET_PROOF_PORT
 *   (13306 without it), the user "agent" and the password of MARIADB_PASSWORD. KC_BUDGET_PROOF_MARIA=1 confirms that
 *   this server is there for the proof.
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

function mariaHost(): string
{
    return getenv('KC_BUDGET_PROOF_HOST') ?: '127.0.0.1';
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
    if (str_starts_with($dsn, 'sqlite:')) {
        $db->exec('PRAGMA foreign_keys = ON');
    }

    return $db;
}

/** A connection of its own, as another process has it. */
function writer(string $dsn): Connection
{
    $params = match (true) {
        str_starts_with($dsn, 'sqlite:') => new ConnectionParams(driver: 'pdo_sqlite', database: substr($dsn, 7), driverOptions: [PDO::ATTR_TIMEOUT => 15]),
        str_starts_with($dsn, 'mysql:') => new ConnectionParams(driver: 'pdo_mysql', host: mariaHost(), port: mariaPort(), database: 'budget_proof', username: 'agent', password: mariaPassword()),
        default => new ConnectionParams(driver: 'pdo_pgsql', host: getenv('PGHOST') ?: 'localhost', port: 5432, database: 'budget_proof', username: getenv('USER') ?: '', password: getenv('PGPASSWORD') ?: ''),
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

function store(string $dsn): DatabaseBudgetStore
{
    return new DatabaseBudgetStore(writer($dsn), static fn(): DateTimeImmutable => new DateTimeImmutable());
}

function openAccount(string $dsn, string $tenant, int $limit = 100): void
{
    administrator($dsn)->prepare('INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros) VALUES (?, ?, ?, ?)')->execute([$tenant, 'USD', 'one', $limit]);
}

function reservation(string $tenant, string $name, string $invocation = ''): Reservation
{
    return new Reservation(
        scope: new BudgetScope(tenant: $tenant, currency: 'USD', priceRevision: 'one'),
        key: new ReservationKey(id: 'reservation-of-' . $name, invocation: $invocation ?: 'call-' . $name, attempt: 'attempt-' . $name),
        ceiling: 60,
    );
}

function reserve(string $dsn, Reservation $r, string $question = 'Is invoice 42 paid?', ?string $tenant = null): string
{
    $request = RequestDigest::of(new ChatRequest($question, ChatCapability::StructuredResponse, new ObjectSchema([])));

    return store($dsn)->reserve($tenant ?? $r->scope->tenant, $r, $request)->name;
}

function hold(string $dsn, Reservation $r): string
{
    return store($dsn)->hold($r->scope->tenant, $r)->name;
}

/** The state that the account has afterwards, or the refusal. */
function settle(string $dsn, Reservation $r, ChargeAuthority $authority): string
{
    $settled = store($dsn)->settle($r->scope->tenant, $r, $authority);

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

/** A worker that dies right after its reservation. Its connection breaks, and nobody is told. */
function dieAfterReserving(string $dsn, Reservation $r): void
{
    $pid = pcntl_fork();
    verify($pid >= 0, 'fork');
    if (0 === $pid) {
        try {
            verifyAnswer('Apply', reserve($dsn, $r), 'reserve before the crash');
            posix_kill(posix_getpid(), SIGKILL);
        } catch (Throwable $error) {
            fwrite(STDERR, "worker: {$error->getMessage()}\n");
        }
        exit(1);
    }
    verify(pcntl_waitpid($pid, $status) === $pid && pcntl_wifsignaled($status) && SIGKILL === pcntl_wtermsig($status), 'the worker has not died');
}

/** @return list<string> the ids of the open reservations of a tenant */
function unresolved(string $dsn, string $tenant): array
{
    return array_map(static fn(Reservation $r): string => $r->key->id, store($dsn)->unresolved($tenant, new DateTimeImmutable('+1 second'), 10));
}

function proveSignedCharge(string $dsn): void
{
    $tenant = 'signed-charge';
    openAccount($dsn, $tenant);
    $r = reservation($tenant, 'late');
    $pair = sodium_crypto_sign_keypair();
    $authority = static fn(): DatabaseChargeAuthority => new DatabaseChargeAuthority(connection: writer($dsn), source: 'fixture', publicKey: sodium_crypto_sign_publickey($pair));
    $receipt = ChargeReceipt::forEntry(BudgetEntry::commit($r, 17), 'bill-42');
    $signature = sodium_crypto_sign_detached(ChargeReceiptJson::write($receipt, 'fixture'), sodium_crypto_sign_secretkey($pair));

    dieAfterReserving($dsn, $r);
    verify([$r->key->id] === unresolved($dsn, $tenant), 'the reservation of the dead worker is found');
    verifyAnswer('Replay', reserve($dsn, $r), 'the same job in another worker');
    verifyAnswer('Reserved', settle($dsn, $r, $authority()), 'settle without a receipt');
    verifyAnswer('Denied', settle($dsn, $r, evidence(BudgetEntry::release($r))), 'release while the call may run');
    verifyAnswer('Apply', $authority()->record($tenant, $receipt, $signature)->name, 'receipt');
    verifyAnswer('Replay', $authority()->record($tenant, $receipt, $signature)->name, 'same receipt again');
    verifyAnswer('Committed', settle($dsn, $r, $authority()), 'settle with the receipt');
    verifyAnswer('Committed', settle($dsn, $r, $authority()), 'settle again');
    verify([] === unresolved($dsn, $tenant), 'nothing is open any more');
    verifyBalance($dsn, $tenant, 17, 0);
    echo "PASS the call of a dead process is found, and a signed receipt settles it, once\n";
}

/** PostgreSQL can start every transaction on a stricter level. An error is fine there, a second call is not. */
function proveStricterIsolation(string $dsn, int $workers): void
{
    $orFailed = static function (Closure $step): string {
        try {
            return $step();
        } catch (BudgetStorageException) {
            return 'Failed';
        }
    };
    foreach (['repeatable read', 'serializable'] as $level) {
        administrator($dsn)->exec("ALTER DATABASE budget_proof SET default_transaction_isolation = '{$level}'");
        verify($level === writer($dsn)->executeQuery('SHOW transaction_isolation')->fetchOne(), $level);
        $races = [
            'one reservation' => static fn(string $tenant, int $index): Reservation => reservation($tenant, 'shared'),
            'own invocations' => static fn(string $tenant, int $index): Reservation => reservation($tenant, (string) $index),
            'own attempts' => static fn(string $tenant, int $index): Reservation => reservation($tenant, (string) $index, 'one-question'),
        ];
        foreach ($races as $name => $of) {
            $tenant = "{$level}, {$name}";
            openAccount($dsn, $tenant);
            $answers = race($workers, static fn(int $index): string => $orFailed(static fn(): string => reserve($dsn, $of($tenant, $index))));
            verify(1 === (array_count_values($answers)['Apply'] ?? 0), "{$tenant}: " . json_encode($answers));
            verifyBalance($dsn, $tenant, 0, 60);
            $r = $of($tenant, (int) array_search('Apply', $answers, true));
            $answers = race($workers, static fn(): string => $orFailed(static fn(): string => settle($dsn, $r, evidence(BudgetEntry::commit($r, 27)))));
            verify([] === array_diff($answers, ['Committed', 'Failed']) && in_array('Committed', $answers, true), "{$tenant}: " . json_encode($answers));
            verifyBalance($dsn, $tenant, 27, 0);
        }
        echo "PASS {$workers} workers with \"{$level}\" as the default: one may call, and its charge is booked once\n";
    }
    administrator($dsn)->exec('ALTER DATABASE budget_proof RESET default_transaction_isolation');
}

/** MySQL and MariaDB take these names for one name, unless the collation of the database is a binary one. */
function proveSimilarNames(string $dsn, bool $apart): void
{
    $answer = static fn(string $whenApart, string $refusal): string => $apart ? $whenApart : $refusal;
    openAccount($dsn, 'Acme', limit: 200);
    $r = reservation('Acme', 'shared');
    verifyAnswer('Apply', reserve($dsn, $r), 'reservation of Acme');
    foreach (['ACME', 'Acmé'] as $tenant) {
        try {
            openAccount($dsn, $tenant);
            verify($apart, "{$tenant} has got an account beside Acme");
        } catch (PDOException) {
            verify(!$apart, "{$tenant} has got no account");
        }
        $similar = reservation($tenant, 'shared');
        verifyAnswer('Denied', settle($dsn, $similar, evidence(BudgetEntry::commit($similar, 27))), "charge of {$tenant}");
        verify([] === unresolved($dsn, $tenant), "{$tenant} sees the reservation of Acme");
        verifyAnswer($answer('Apply', 'Denied'), reserve($dsn, reservation($tenant, 'own')), "reservation of {$tenant}");
    }
    verify([$r->key->id] === unresolved($dsn, 'Acme'), 'the reservation of Acme is still open');
    verifyBalance($dsn, 'Acme', 0, 60);

    $loud = new Reservation($r->scope, new ReservationKey(id: strtoupper($r->key->id), invocation: 'another', attempt: 'another'), ceiling: 60);
    verifyAnswer($answer('Apply', 'Conflict'), reserve($dsn, $loud), 'the same id in capital letters');
    verifyBalance($dsn, 'Acme', 0, $apart ? 120 : 60);
    verifyAnswer($answer('Apply', 'Conflict'), reserve($dsn, reservation('Acme', 'third', strtoupper($r->key->invocation))), 'the same invocation in capital letters');
    echo 'PASS names that differ only in case or accent ' . ($apart ? "are different names\n" : "are refused, and nothing is mixed up\n");
}

function proveNoOrphans(string $dsn): void
{
    $db = administrator($dsn);
    foreach ([
        'kc_ai_reservation' => "(tenant_id, reservation_id, invocation_id, attempt_id, request_digest, currency, price_revision, ceiling_micros, state, reserved_at) VALUES ('nobody', 'r', 'i', 'a', 'd', 'USD', 'one', 1, 'reserved', 1)",
        'kc_ai_invocation_budget' => "(tenant_id, invocation_id, currency, price_revision, limit_micros) VALUES ('nobody', 'i', 'USD', 'one', 1)",
        'kc_ai_charge_receipt' => "(tenant_id, reservation_id, source_key, receipt_id, receipt_key, outcome, amount_micros, signature_hex) VALUES ('nobody', 'r', 's', 'r', 'k', 'committed', 1, 'x')",
    ] as $table => $row) {
        try {
            $db->exec("INSERT INTO {$table} {$row}");
        } catch (PDOException) {
            continue;
        }
        throw new LogicException("{$table} has a row that belongs to nothing");
    }
    echo "PASS no table takes a row that belongs to nothing\n";
}

function installTables(PDO $db): void
{
    foreach (['budget', 'charge-receipts'] as $name) {
        $db->exec(file_get_contents(dirname(__DIR__) . "/resources/database/{$name}.sql"));
    }
}

function proveLongestNames(string $dsn): void
{
    $name = str_repeat('é', 128);
    openAccount($dsn, $name);
    $r = new Reservation(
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

/** The statements of docs/how-to/run-the-budget.md, on an account with an open call. */
function proveAccountStatements(string $dsn): void
{
    $tenant = 'changed-account';
    $run = static fn(string $sql, mixed ...$values): bool => administrator($dsn)->prepare($sql)->execute([...$values, $tenant]);
    openAccount($dsn, $tenant);
    [$first, $second] = [reservation($tenant, 'first'), reservation($tenant, 'second')];
    verifyAnswer('Apply', reserve($dsn, $first), 'first call');
    verifyAnswer('Denied', reserve($dsn, $second), 'no room for a second call');
    $run('UPDATE kc_ai_budget SET limit_micros = ? WHERE tenant_id = ?', 120);
    verifyAnswer('Apply', reserve($dsn, $second), 'a higher limit makes room');
    $run('UPDATE kc_ai_budget SET price_revision = ? WHERE tenant_id = ?', 'two');
    verifyAnswer('Committed', settle($dsn, $first, evidence(BudgetEntry::commit($first, 121))), 'a charge at the old prices, above the ceiling');
    verifyAnswer('Denied', reserve($dsn, reservation($tenant, 'third')), 'the account is blocked');
    try {
        $run('UPDATE kc_ai_budget SET blocked = 0 WHERE tenant_id = ?');
        throw new LogicException('an account is open that has spent more than its limit');
    } catch (PDOException) {
        verifyBalance($dsn, $tenant, 121, 60);
    }
    $run('UPDATE kc_ai_budget SET blocked = 0, admission_spent = 0 WHERE tenant_id = ?');
    verifyBalance($dsn, $tenant, 0, 60);
    $third = new Reservation(new BudgetScope(tenant: $tenant, currency: 'USD', priceRevision: 'two'), new ReservationKey(id: 'reservation-of-third', invocation: 'third', attempt: 'third'), ceiling: 60);
    verifyAnswer('Apply', reserve($dsn, $third), 'a call at the new prices');
    verifyBalance($dsn, $tenant, 0, 120);
    echo "PASS an account gets a new limit, new prices and a new period while a call is open, and opens again after an overrun\n";
}

$engine = $argv[1] ?? 'sqlite';
verify(\in_array($engine, ['sqlite', 'pgsql', 'mariadb', 'mysql'], true), 'unknown engine');
$file = 'sqlite' === $engine ? tempnam(sys_get_temp_dir(), 'budget-') : null;
$dsn = match ($engine) {
    'mariadb', 'mysql' => 'mysql:host=' . mariaHost() . ';port=' . mariaPort() . ';dbname=budget_proof;charset=utf8mb4',
    'pgsql' => 'pgsql:dbname=budget_proof',
    default => 'sqlite:' . $file,
};

try {
    $db = administrator($dsn);
    if ('sqlite' === $engine) {
        // The workers open connections of their own at the same moment, so the mode is set before.
        verify('wal' === $db->query('PRAGMA journal_mode=WAL')->fetchColumn(), 'WAL');
    }
    echo $engine . ' ' . $db->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n";
    if (str_starts_with($dsn, 'mysql:')) {
        // First as the server makes a database by itself, then as resources/database/budget.sql asks for it.
        installTables($db);
        proveSimilarNames($dsn, apart: false);
        $db->exec('DROP TABLE kc_ai_charge_receipt, kc_ai_invocation_budget, kc_ai_reservation, kc_ai_budget');
        $db->exec('ALTER DATABASE budget_proof CHARACTER SET utf8mb4 COLLATE utf8mb4_bin');
    }
    installTables($db);
    unset($db);

    foreach ([4, 16] as $workers) {
        proveOneReservation($dsn, $workers);
        proveOneRequest($dsn, $workers);
        proveLimitOfTheAccount($dsn, $workers);
        proveOneOpenAttempt($dsn, $workers);
        proveOneSettlement($dsn, $workers);
    }
    if ('pgsql' === $engine) {
        proveStricterIsolation($dsn, 16);
    }
    proveSimilarNames($dsn, apart: true);
    proveNoOrphans($dsn);
    proveLongestNames($dsn);
    proveSignedCharge($dsn);
    proveAccountStatements($dsn);
    proveInterruption($dsn, $engine);
} finally {
    if (null !== $file) {
        array_map(unlink(...), glob($file . '*'));
    }
}
