-- AI-002 migration: add attempt_id and 1:N uniqueness on kc_ai_reservation
-- Target engines: PostgreSQL, MariaDB, SQLite
-- Policy: preserve all existing rows; backfill attempt_id deterministically
-- from reservation_id so pre-existing rows remain unique per (tenant_id, invocation_id).
-- Status: NOT_RUN against live PostgreSQL/MariaDB in the offline review environment.

-- Step 1: Add nullable column without rewriting existing values.
ALTER TABLE kc_ai_reservation
    ADD COLUMN attempt_id VARCHAR(128);

-- Step 2: Backfill existing rows deterministically.
-- Every legacy row has a unique (tenant_id, reservation_id), so using
-- reservation_id guarantees zero collisions with UNIQUE (tenant_id, invocation_id, attempt_id).
UPDATE kc_ai_reservation
SET attempt_id = reservation_id
WHERE attempt_id IS NULL;

-- Step 3: Enforce NOT NULL (engine-specific DDL):
--   PostgreSQL:
--     ALTER TABLE kc_ai_reservation ALTER COLUMN attempt_id SET NOT NULL;
--   MariaDB:
--     ALTER TABLE kc_ai_reservation MODIFY attempt_id VARCHAR(128) NOT NULL;
--   SQLite (no direct ALTER COLUMN SET NOT NULL):
--     Recreate kc_ai_reservation with the updated schema from resources/database/budget.sql
--     inside a transaction, copy all rows including attempt_id, and swap tables.

-- Step 4: Enforce 1:N invocation-attempt uniqueness:
CREATE UNIQUE INDEX uq_kc_ai_reservation_attempt
    ON kc_ai_reservation (tenant_id, invocation_id, attempt_id);
