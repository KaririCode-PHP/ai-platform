CREATE TABLE kc_ai_budget (
    tenant_id VARCHAR(128) PRIMARY KEY NOT NULL,
    currency VARCHAR(3) NOT NULL,
    price_revision VARCHAR(128) NOT NULL,
    limit_micros BIGINT NOT NULL CHECK (limit_micros >= 0),
    admission_spent BIGINT NOT NULL DEFAULT 0 CHECK (admission_spent >= 0),
    reserved_micros BIGINT NOT NULL DEFAULT 0 CHECK (reserved_micros >= 0),
    blocked INTEGER NOT NULL DEFAULT 0 CHECK (blocked IN (0, 1)),
    CHECK (blocked = 1 OR admission_spent <= limit_micros - reserved_micros)
);

CREATE TABLE kc_ai_reservation (
    tenant_id VARCHAR(128) NOT NULL REFERENCES kc_ai_budget(tenant_id),
    reservation_id VARCHAR(128) NOT NULL,
    invocation_id VARCHAR(128) NOT NULL,
    attempt_id VARCHAR(128) NOT NULL,
    request_digest CHAR(64) NOT NULL,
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

CREATE TABLE kc_ai_invocation_budget (
    tenant_id VARCHAR(128) NOT NULL REFERENCES kc_ai_budget(tenant_id),
    invocation_id VARCHAR(128) NOT NULL,
    currency VARCHAR(3) NOT NULL,
    price_revision VARCHAR(128) NOT NULL,
    limit_micros BIGINT NOT NULL CHECK (limit_micros >= 0),
    PRIMARY KEY (tenant_id, invocation_id)
);
