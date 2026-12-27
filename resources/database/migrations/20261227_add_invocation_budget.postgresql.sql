-- Add trusted invocation-level budget cap bound to (tenant_id, invocation_id).
-- Target engine: postgresql.
CREATE TABLE kc_ai_invocation_budget (
    tenant_id VARCHAR(128) NOT NULL REFERENCES kc_ai_budget(tenant_id),
    invocation_id VARCHAR(128) NOT NULL,
    currency VARCHAR(3) NOT NULL,
    price_revision VARCHAR(128) NOT NULL,
    limit_micros BIGINT NOT NULL CHECK (limit_micros >= 0),
    PRIMARY KEY (tenant_id, invocation_id)
);
