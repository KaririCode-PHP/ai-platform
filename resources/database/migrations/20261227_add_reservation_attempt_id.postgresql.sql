-- Executable PostgreSQL migration for AI-002 (kc_ai_reservation.attempt_id)
-- Preserves all existing rows, enforces NOT NULL, and enforces 1:N uniqueness.
-- Status: NOT_RUN against live PostgreSQL in offline sandbox.

BEGIN;

ALTER TABLE kc_ai_reservation
    ADD COLUMN attempt_id VARCHAR(128);

UPDATE kc_ai_reservation
SET attempt_id = reservation_id
WHERE attempt_id IS NULL;

ALTER TABLE kc_ai_reservation
    ALTER COLUMN attempt_id SET NOT NULL;

CREATE UNIQUE INDEX uq_kc_ai_reservation_attempt
    ON kc_ai_reservation (tenant_id, invocation_id, attempt_id);

COMMIT;
