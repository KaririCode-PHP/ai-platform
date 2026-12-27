-- Executable SQLite migration for AI-002 (kc_ai_reservation.attempt_id)
-- Rebuilds table inside a transaction to enforce NOT NULL and UNIQUE constraint
-- while preserving all existing rows.

PRAGMA foreign_keys = OFF;
BEGIN;

CREATE TABLE kc_ai_reservation_next (
    tenant_id VARCHAR(128) NOT NULL REFERENCES kc_ai_budget(tenant_id),
    reservation_id VARCHAR(128) NOT NULL,
    invocation_id VARCHAR(128) NOT NULL,
    attempt_id VARCHAR(128) NOT NULL,
    currency VARCHAR(3) NOT NULL,
    price_revision VARCHAR(128) NOT NULL,
    ceiling_micros BIGINT NOT NULL CHECK (ceiling_micros >= 0),
    state VARCHAR(16) NOT NULL CHECK (state IN ('reserved', 'held_unknown', 'committed', 'released')),
    actual_micros BIGINT,
    PRIMARY KEY (tenant_id, reservation_id),
    UNIQUE (tenant_id, invocation_id, attempt_id),
    CHECK ((state = 'committed' AND actual_micros IS NOT NULL AND actual_micros >= 0)
        OR (state <> 'committed' AND actual_micros IS NULL))
);

INSERT INTO kc_ai_reservation_next (
    tenant_id, reservation_id, invocation_id, attempt_id,
    currency, price_revision, ceiling_micros, state, actual_micros
)
SELECT
    tenant_id, reservation_id, invocation_id, reservation_id,
    currency, price_revision, ceiling_micros, state, actual_micros
FROM kc_ai_reservation;

DROP TABLE kc_ai_reservation;
ALTER TABLE kc_ai_reservation_next RENAME TO kc_ai_reservation;

COMMIT;
PRAGMA foreign_keys = ON;
