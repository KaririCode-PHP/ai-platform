-- The signed charges of kariricode/ai-platform. Install budget.sql first.
--
-- A row is evidence, and nothing changes it afterwards. Give only the billing process the right to write here. The
-- library checks the signature again each time it reads a row.
CREATE TABLE kc_ai_charge_receipt (
    tenant_id VARCHAR(128) NOT NULL,
    reservation_id VARCHAR(255) NOT NULL,
    source_key CHAR(64) NOT NULL,
    receipt_id VARCHAR(255) NOT NULL,
    receipt_key CHAR(64) NOT NULL,
    outcome VARCHAR(16) NOT NULL,
    amount_micros BIGINT,
    signature_hex CHAR(128) NOT NULL,
    PRIMARY KEY (tenant_id, reservation_id),
    UNIQUE (source_key, receipt_key),
    FOREIGN KEY (tenant_id, reservation_id) REFERENCES kc_ai_reservation (tenant_id, reservation_id),
    CHECK ((outcome = 'committed' AND amount_micros IS NOT NULL AND amount_micros >= 0)
        OR (outcome = 'released' AND amount_micros IS NULL))
);
