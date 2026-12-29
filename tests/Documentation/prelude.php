<?php

declare(strict_types=1);

/*
 * The first lines of docs/how-to/run-the-budget.md, which the other examples of that page go on from.
 * kcode docs:examples:run runs every example of the documentation in a fresh process after this file.
 */

use KaririCode\AI\Platform\Enum\ChatCapability;
use KaririCode\AI\Platform\Integration\Database\DatabaseBudgetStore;
use KaririCode\AI\Platform\ValueObject\BudgetScope;
use KaririCode\AI\Platform\ValueObject\ChatRequest;
use KaririCode\AI\Platform\ValueObject\ObjectSchema;
use KaririCode\AI\Platform\ValueObject\RequestDigest;
use KaririCode\AI\Platform\ValueObject\Reservation;
use KaririCode\AI\Platform\ValueObject\ReservationKey;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\ValueObject\ConnectionParams;

$db = (new ConnectionFactory())->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
$tables = \dirname(__DIR__, 2) . '/resources/database/';
$db->executeStatement((string) file_get_contents($tables . 'budget.sql'));
$db->executeStatement((string) file_get_contents($tables . 'charge-receipts.sql'));
$db->executeStatement(
    'INSERT INTO kc_ai_budget (tenant_id, currency, price_revision, limit_micros) VALUES (?, ?, ?, ?)',
    ['acme', 'USD', '2026-12', 1_000_000],
);

$store = new DatabaseBudgetStore($db, static fn(): DateTimeImmutable => new DateTimeImmutable('2026-12-29 10:00 UTC'));
$store->reserve(
    authenticatedTenant: 'acme',
    reservation: new Reservation(
        scope: new BudgetScope(tenant: 'acme', currency: 'USD', priceRevision: '2026-12'),
        key: new ReservationKey(id: 'question-7-attempt-1', invocation: 'question-7', attempt: 'attempt-1'),
        ceiling: 5_000,
    ),
    request: RequestDigest::of(new ChatRequest('Is invoice 42 paid?', ChatCapability::StructuredResponse, new ObjectSchema([]))),
);
