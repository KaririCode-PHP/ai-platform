<?php

declare(strict_types=1);

// Standalone transaction proof only. Use a disposable, isolated database.
use KaririCode\AI\Platform\Budget\BudgetDecision;
use KaririCode\AI\Platform\Budget\BudgetEntry;
use KaririCode\AI\Platform\Budget\BudgetLedger;
use KaririCode\AI\Platform\Budget\BudgetScope;
use KaririCode\AI\Platform\Budget\BudgetState;
use KaririCode\AI\Platform\Budget\Reservation;

require dirname(__DIR__) . '/vendor/autoload.php';

function verifyBudget(bool $condition, string $case): void
{
    if (!$condition) {
        throw new LogicException($case);
    }
}

function connectBudget(string $dsn): PDO
{
    $db = new PDO($dsn, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    if ('sqlite' === $db->getAttribute(PDO::ATTR_DRIVER_NAME)) {
        $db->exec('PRAGMA busy_timeout = 15000');
    } else {
        $db->exec("SET lock_timeout = '15s'");
    }

    return $db;
}

function budgetRequest(string $tenant, string $id): Reservation
{
    return Reservation::create(scope: new BudgetScope(tenant: $tenant, currency: 'USD', priceRevision: 'one'), id: $id, invocation: 'call-' . $id, ceiling: 60);
}

function budgetWrite(string $dsn, BudgetEntry $next, bool $abort = false): BudgetDecision
{
    $db = connectBudget($dsn);
    $request = $next->reservation;
    $key = [$request->scope->tenant, $request->id];
    $db->beginTransaction();

    try {
        // Acquire the account lock before reading any reservation, including a missing one.
        $lock = $db->prepare('UPDATE proof_account SET blocked=blocked WHERE tenant=?');
        $lock->execute([$request->scope->tenant]);
        verifyBudget(1 === $lock->rowCount(), 'missing tenant');
        $account = $db->prepare('SELECT spent, reserved, blocked FROM proof_account WHERE tenant=?');
        $account->execute([$request->scope->tenant]);
        [$spent, $reserved, $blocked] = $account->fetch(PDO::FETCH_NUM);
        $ledger = new BudgetLedger(scope: new BudgetScope(tenant: $request->scope->tenant, currency: 'USD', priceRevision: 'one'), limit: 100, spent: (int) $spent, reserved: (int) $reserved, blocked: (bool) $blocked);
        $read = $db->prepare('SELECT * FROM proof_entry WHERE tenant=? AND id=?');
        $read->execute($key);
        $row = $read->fetch(PDO::FETCH_ASSOC);
        $current = null;
        if (false !== $row) {
            $stored = Reservation::create(scope: new BudgetScope(tenant: $row['tenant'], currency: $row['currency'], priceRevision: $row['price']), id: $row['id'], invocation: $row['invocation'], ceiling: (int) $row['ceiling']);
            $current = match (BudgetState::from($row['state'])) {
                BudgetState::Reserved => BudgetEntry::reserve($stored),
                BudgetState::HeldUnknown => BudgetEntry::hold($stored),
                BudgetState::Released => BudgetEntry::release($stored),
                BudgetState::Committed => BudgetEntry::commit($stored, (int) $row['actual']),
            };
        }
        $decision = $ledger->decide($next, $current);
        if (BudgetDecision::Apply === $decision) {
            if (null === $current) {
                $db->prepare('INSERT INTO proof_entry VALUES (?,?,?,?,?,?,?,NULL)')->execute([
                    ...$key, $request->invocation, $request->scope->currency, $request->scope->priceRevision, $request->ceiling, $next->state->value,
                ]);
            } else {
                $db->prepare('UPDATE proof_entry SET state=?, actual=? WHERE tenant=? AND id=?')->execute([$next->state->value, $next->actual, ...$key]);
            }
            if ($abort) {
                throw new RuntimeException('synthetic interruption');
            }
            $delta = match ($next->state) {
                BudgetState::Reserved => $request->ceiling,
                BudgetState::HeldUnknown => 0,
                BudgetState::Released, BudgetState::Committed => -$request->ceiling,
            };
            $db->prepare('UPDATE proof_account SET spent=spent+?, reserved=reserved+?, blocked=? WHERE tenant=?')
                ->execute([$next->actual ?? 0, $delta, (int) ($blocked || $next->overrun()), $request->scope->tenant]);
        }
        $db->commit();

        return $decision;
    } catch (Throwable $error) {
        $db->rollBack();

        throw $error;
    }
}

function budgetRace(string $dsn, int $workers, bool $same): void
{
    $tenant = 'tenant-' . $workers . ($same ? '-same' : '-different');
    connectBudget($dsn)->prepare('INSERT INTO proof_account VALUES (?,0,0,0)')->execute([$tenant]);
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
            $decision = budgetWrite($dsn, BudgetEntry::reserve($request));
            exit(BudgetDecision::Apply === $decision ? 0 : ($decision === ($same ? BudgetDecision::Replay : BudgetDecision::Denied) ? 1 : 2));
        }
        $children[] = $pid;
    }
    fclose($reader);
    fwrite($writer, str_repeat('x', $workers));
    fclose($writer);
    $winners = 0;
    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
        verifyBudget(pcntl_wifexited($status) && pcntl_wexitstatus($status) <= 1, 'worker failed');
        $winners += (int) (0 === pcntl_wexitstatus($status));
    }
    verifyBudget(1 === $winners, 'multiple or missing dispatch permits');
    $db = connectBudget($dsn);
    $check = $db->prepare('SELECT count(*) FROM proof_entry e JOIN proof_account a ON a.tenant=e.tenant WHERE a.tenant=? AND a.reserved=60 AND a.spent=0');
    $check->execute([$tenant]);
    verifyBudget(1 === (int) $check->fetchColumn(), 'inconsistent account');
    echo "PASS $tenant one reservation and one dispatch permit\n";
}

$engine = $argv[1] ?? 'sqlite';
verifyBudget(\in_array($engine, ['sqlite', 'pgsql'], true), 'unsupported engine');
$file = 'sqlite' === $engine ? tempnam(sys_get_temp_dir(), 'budget-') : null;
$dsn = null === $file ? 'pgsql:dbname=budget_proof' : 'sqlite:' . $file;
$db = connectBudget($dsn);
$db->exec('CREATE TABLE proof_account (tenant TEXT PRIMARY KEY, spent BIGINT NOT NULL, reserved BIGINT NOT NULL, blocked INTEGER NOT NULL)');
$db->exec('CREATE TABLE proof_entry (tenant TEXT, id TEXT, invocation TEXT, currency TEXT, price TEXT, ceiling BIGINT, state TEXT, actual BIGINT, PRIMARY KEY(tenant,id))');
echo $engine . ' ' . $db->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n";
unset($db);

foreach ([4, 16] as $workers) {
    budgetRace($dsn, $workers, true);
    budgetRace($dsn, $workers, false);
}

connectBudget($dsn)->exec("INSERT INTO proof_account VALUES ('rollback',0,0,0)");
$request = budgetRequest('rollback', 'shared');
$reserve = BudgetEntry::reserve($request);
try {
    budgetWrite(dsn: $dsn, next: $reserve, abort: true);
    throw new LogicException('missing interruption');
} catch (RuntimeException $error) {
    verifyBudget('synthetic interruption' === $error->getMessage(), 'unexpected failure');
}
verifyBudget(BudgetDecision::Apply === budgetWrite($dsn, $reserve), 'rollback');
verifyBudget(BudgetDecision::Apply === budgetWrite($dsn, BudgetEntry::hold($request)), 'hold');
$other = BudgetEntry::reserve(budgetRequest('rollback', 'other'));
verifyBudget(BudgetDecision::Denied === budgetWrite($dsn, $other), 'held ceiling');
$charge = BudgetEntry::commit($request, 61);
verifyBudget(BudgetDecision::Apply === budgetWrite($dsn, $charge), 'settle overrun');
verifyBudget(BudgetDecision::Replay === budgetWrite($dsn, $charge), 'duplicate charge');
verifyBudget(BudgetDecision::Conflict === budgetWrite($dsn, BudgetEntry::release($request)), 'release after commit');
$db = connectBudget($dsn);
verifyBudget(1 === (int) $db->query("SELECT count(*) FROM proof_account WHERE tenant='rollback' AND blocked=1 AND spent=61 AND reserved=0")->fetchColumn(), 'overrun retained');
echo "PASS interruption, rollback, retained ceiling, overrun and replay\n";
if (null !== $file) {
    unset($db);
    unlink($file);
}
