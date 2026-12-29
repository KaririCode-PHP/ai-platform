-- The budget of kariricode/ai-platform, for PostgreSQL, MySQL, MariaDB and SQLite.
--
-- MySQL and MariaDB need a database with the character set utf8mb4 and a binary collation, as this statement makes it:
--
--     CREATE DATABASE app CHARACTER SET utf8mb4 COLLATE utf8mb4_bin
--
-- Under another collation "Acme" and "acme" are one name. The library refuses the second one, so no money is mixed up,
-- but two such tenants cannot both have an account.
--
-- An amount is a number of micro-units, one millionth of a currency unit. A time is a number of microseconds since 1970
-- in UTC.

-- One account for each tenant. Your application writes these rows, and the library changes the last three columns.
CREATE TABLE kc_ai_budget (
    tenant_id VARCHAR(128) NOT NULL,
    currency VARCHAR(3) NOT NULL,
    price_revision VARCHAR(128) NOT NULL,
    limit_micros BIGINT NOT NULL CHECK (limit_micros >= 0),
    admission_spent BIGINT NOT NULL DEFAULT 0 CHECK (admission_spent >= 0),
    reserved_micros BIGINT NOT NULL DEFAULT 0 CHECK (reserved_micros >= 0),
    blocked INTEGER NOT NULL DEFAULT 0 CHECK (blocked IN (0, 1)),
    PRIMARY KEY (tenant_id),
    CHECK (blocked = 1 OR admission_spent <= limit_micros - reserved_micros)
);

-- One row for each call. Only the library writes here.
CREATE TABLE kc_ai_reservation (
    tenant_id VARCHAR(128) NOT NULL,
    reservation_id VARCHAR(255) NOT NULL,
    invocation_id VARCHAR(128) NOT NULL,
    attempt_id VARCHAR(128) NOT NULL,
    request_digest CHAR(64) NOT NULL,
    currency VARCHAR(3) NOT NULL,
    price_revision VARCHAR(128) NOT NULL,
    ceiling_micros BIGINT NOT NULL CHECK (ceiling_micros >= 0),
    state VARCHAR(16) NOT NULL CHECK (state IN ('reserved', 'held_unknown', 'committed', 'released')),
    actual_micros BIGINT,
    reserved_at BIGINT NOT NULL,
    PRIMARY KEY (tenant_id, reservation_id),
    UNIQUE (tenant_id, invocation_id, attempt_id),
    FOREIGN KEY (tenant_id) REFERENCES kc_ai_budget (tenant_id),
    CHECK ((state = 'committed' AND actual_micros IS NOT NULL AND actual_micros >= 0)
        OR (state <> 'committed' AND actual_micros IS NULL))
);

-- The way to the reservations whose cost is still open, the oldest first.
CREATE INDEX kc_ai_reservation_open ON kc_ai_reservation (tenant_id, state, reserved_at);

-- A limit for all attempts of one invocation together. Your application writes these rows, if it wants such a limit.
CREATE TABLE kc_ai_invocation_budget (
    tenant_id VARCHAR(128) NOT NULL,
    invocation_id VARCHAR(128) NOT NULL,
    currency VARCHAR(3) NOT NULL,
    price_revision VARCHAR(128) NOT NULL,
    limit_micros BIGINT NOT NULL CHECK (limit_micros >= 0),
    PRIMARY KEY (tenant_id, invocation_id),
    FOREIGN KEY (tenant_id) REFERENCES kc_ai_budget (tenant_id)
);
