-- Migration 006: Phase 05 Case Bundle Registration, Bundle QR, Numbering, Custody & Initial Workflow

-- 1. Configurable Case Categories
CREATE TABLE IF NOT EXISTS case_categories (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    category_code VARCHAR(40) NOT NULL,
    category_name VARCHAR(120) NOT NULL,
    description TEXT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_case_categories_code UNIQUE (category_code),
    CONSTRAINT chk_case_categories_code_not_blank CHECK (btrim(category_code) <> ''),
    CONSTRAINT chk_case_categories_name_not_blank CHECK (btrim(category_name) <> '')
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_case_categories_code_upper
    ON case_categories (upper(btrim(category_code)));

-- 2. Configurable Case Types
CREATE TABLE IF NOT EXISTS case_types (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    category_id BIGINT NOT NULL REFERENCES case_categories(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    type_code VARCHAR(40) NOT NULL,
    type_name VARCHAR(150) NOT NULL,
    description TEXT NULL,
    party_roles_json JSONB NOT NULL DEFAULT '["Petitioner","Respondent"]'::jsonb,
    requires_two_parties BOOLEAN NOT NULL DEFAULT FALSE,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_case_types_code UNIQUE (type_code),
    CONSTRAINT chk_case_types_code_not_blank CHECK (btrim(type_code) <> ''),
    CONSTRAINT chk_case_types_name_not_blank CHECK (btrim(type_name) <> '')
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_case_types_code_upper
    ON case_types (upper(btrim(type_code)));

CREATE INDEX IF NOT EXISTS idx_case_types_category_active
    ON case_types (category_id, is_active);

-- 3. Configurable Temporary & Permanent Numbering Policies
CREATE TABLE IF NOT EXISTS case_number_policies (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    policy_scope VARCHAR(20) NOT NULL,
    court_id BIGINT NULL REFERENCES courts(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    case_type_id BIGINT NULL REFERENCES case_types(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    generation_mode VARCHAR(20) NOT NULL,
    prefix VARCHAR(30) NULL,
    include_year BOOLEAN NOT NULL DEFAULT TRUE,
    pad_length INTEGER NOT NULL DEFAULT 6,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_case_number_policies_scope CHECK (policy_scope IN ('TEMPORARY', 'PERMANENT')),
    CONSTRAINT chk_case_number_policies_mode CHECK (generation_mode IN ('AUTO_SEQUENCE', 'MANUAL_ENTRY')),
    CONSTRAINT chk_case_number_policies_pad CHECK (pad_length BETWEEN 3 AND 12)
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_case_number_policies_active_scope
    ON case_number_policies (policy_scope, COALESCE(court_id, 0), COALESCE(case_type_id, 0))
    WHERE is_active = TRUE;

-- 4. Transactionally Locked Number Sequences
CREATE TABLE IF NOT EXISTS case_number_sequences (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    sequence_key VARCHAR(160) NOT NULL,
    policy_scope VARCHAR(20) NOT NULL,
    court_id BIGINT NULL REFERENCES courts(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    case_type_id BIGINT NULL REFERENCES case_types(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    sequence_year INTEGER NOT NULL,
    last_value BIGINT NOT NULL DEFAULT 0,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_case_number_sequences_key UNIQUE (sequence_key),
    CONSTRAINT chk_case_number_sequences_scope CHECK (policy_scope IN ('TEMPORARY', 'PERMANENT')),
    CONSTRAINT chk_case_number_sequences_val CHECK (last_value >= 0)
);

-- Native sequences for immutable internal references
CREATE SEQUENCE IF NOT EXISTS seq_internal_case_ref START WITH 1 INCREMENT BY 1;
CREATE SEQUENCE IF NOT EXISTS seq_bundle_ref START WITH 1 INCREMENT BY 1;
CREATE SEQUENCE IF NOT EXISTS seq_movement_ref START WITH 1 INCREMENT BY 1;

-- 5. Cases
CREATE TABLE IF NOT EXISTS cases (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    internal_case_reference VARCHAR(60) NOT NULL,
    temporary_case_number VARCHAR(80) NOT NULL,
    permanent_case_number VARCHAR(80) NULL,
    permanent_number_year INTEGER NULL,
    numbering_court_id BIGINT NULL REFERENCES courts(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    case_category_id BIGINT NOT NULL REFERENCES case_categories(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    case_type_id BIGINT NOT NULL REFERENCES case_types(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    filing_date DATE NOT NULL,
    registration_timestamp TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    original_assigned_court_id BIGINT NOT NULL REFERENCES courts(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    current_responsible_court_id BIGINT NOT NULL REFERENCES courts(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    case_subject VARCHAR(255) NULL,
    case_status VARCHAR(40) NOT NULL DEFAULT 'ACTIVE_PENDING',
    registration_stage VARCHAR(40) NOT NULL DEFAULT 'REGISTERED',
    registered_by BIGINT NOT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    registered_section_id BIGINT NOT NULL REFERENCES sections(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    registered_table_id BIGINT NULL REFERENCES section_tables(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    registered_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    permanent_number_assigned_by BIGINT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    permanent_number_assigned_at TIMESTAMPTZ NULL,
    remarks TEXT NULL,
    idempotency_key VARCHAR(80) NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_cases_internal_ref UNIQUE (internal_case_reference),
    CONSTRAINT uq_cases_idempotency_key UNIQUE (idempotency_key),
    CONSTRAINT chk_cases_temp_not_blank CHECK (btrim(temporary_case_number) <> ''),
    CONSTRAINT chk_cases_status_valid CHECK (case_status IN ('ACTIVE_PENDING')),
    CONSTRAINT chk_cases_stage_valid CHECK (
        registration_stage IN (
            'REGISTERED',
            'AWAITING_SEALING',
            'SEALING_COMPLETED',
            'AWAITING_SCRUTINY',
            'SCRUTINY_IN_PROGRESS',
            'DEFICIENCIES_IDENTIFIED',
            'SCRUTINY_VERIFIED',
            'PERMANENT_NUMBER_ASSIGNED',
            'INITIAL_REGISTRATION_COMPLETE'
        )
    )
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_cases_temp_number_upper
    ON cases (upper(btrim(temporary_case_number)));

CREATE UNIQUE INDEX IF NOT EXISTS uq_cases_perm_court_type_year
    ON cases (
        numbering_court_id,
        case_type_id,
        COALESCE(permanent_number_year, EXTRACT(YEAR FROM filing_date)::INTEGER),
        upper(btrim(permanent_case_number))
    )
    WHERE permanent_case_number IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_cases_court_stage
    ON cases (current_responsible_court_id, registration_stage, filing_date DESC);

CREATE INDEX IF NOT EXISTS idx_cases_filing_date
    ON cases (filing_date DESC, id DESC);

-- 6. Case Parties
CREATE TABLE IF NOT EXISTS case_parties (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    case_id BIGINT NOT NULL REFERENCES cases(id) ON UPDATE CASCADE ON DELETE CASCADE,
    party_role VARCHAR(60) NOT NULL,
    party_name VARCHAR(180) NOT NULL,
    display_order INTEGER NOT NULL DEFAULT 1,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_case_parties_role_not_blank CHECK (btrim(party_role) <> ''),
    CONSTRAINT chk_case_parties_name_not_blank CHECK (btrim(party_name) <> ''),
    CONSTRAINT chk_case_parties_order_pos CHECK (display_order >= 1)
);

CREATE INDEX IF NOT EXISTS idx_case_parties_case_order
    ON case_parties (case_id, display_order, id);

-- 7. Primary Physical Case Bundles & Immutable QR Tokens
CREATE TABLE IF NOT EXISTS case_bundles (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    case_id BIGINT NOT NULL REFERENCES cases(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    bundle_reference VARCHAR(60) NOT NULL,
    qr_token VARCHAR(128) NOT NULL,
    declared_document_count INTEGER NOT NULL,
    declared_page_count INTEGER NULL,
    custody_status VARCHAR(40) NOT NULL DEFAULT 'IN_CUSTODY',
    current_court_id BIGINT NULL REFERENCES courts(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    current_section_id BIGINT NOT NULL REFERENCES sections(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    current_table_id BIGINT NULL REFERENCES section_tables(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    current_custodian_user_id BIGINT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    last_verified_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    registered_by BIGINT NOT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_case_bundles_case_id UNIQUE (case_id),
    CONSTRAINT uq_case_bundles_reference UNIQUE (bundle_reference),
    CONSTRAINT uq_case_bundles_qr_token UNIQUE (qr_token),
    CONSTRAINT chk_case_bundles_doc_count CHECK (declared_document_count >= 1),
    CONSTRAINT chk_case_bundles_page_count CHECK (declared_page_count IS NULL OR declared_page_count >= 1),
    CONSTRAINT chk_case_bundles_custody_status CHECK (
        custody_status IN ('IN_CUSTODY', 'IN_TRANSIT', 'RECEIPT_DISCREPANCY')
    )
);

CREATE INDEX IF NOT EXISTS idx_case_bundles_custody
    ON case_bundles (current_court_id, current_section_id, current_table_id, custody_status);

-- 8. Append-Only Case Number History
CREATE TABLE IF NOT EXISTS case_number_history (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    case_id BIGINT NOT NULL REFERENCES cases(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    number_type VARCHAR(20) NOT NULL,
    case_number VARCHAR(80) NOT NULL,
    issuing_court_id BIGINT NULL REFERENCES courts(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    assigned_by BIGINT NOT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    assigned_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    remarks TEXT NULL,
    CONSTRAINT chk_case_number_history_type CHECK (number_type IN ('TEMPORARY', 'PERMANENT')),
    CONSTRAINT chk_case_number_history_num_not_blank CHECK (btrim(case_number) <> '')
);

CREATE INDEX IF NOT EXISTS idx_case_number_history_case
    ON case_number_history (case_id, assigned_at ASC, id ASC);

-- 9. Reusable Bundle Movements Foundation
CREATE TABLE IF NOT EXISTS bundle_movements (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    movement_reference VARCHAR(60) NOT NULL,
    case_id BIGINT NOT NULL REFERENCES cases(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    bundle_id BIGINT NOT NULL REFERENCES case_bundles(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    origin_court_id BIGINT NULL REFERENCES courts(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    origin_section_id BIGINT NOT NULL REFERENCES sections(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    origin_table_id BIGINT NULL REFERENCES section_tables(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    destination_court_id BIGINT NOT NULL REFERENCES courts(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    destination_section_id BIGINT NOT NULL REFERENCES sections(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    destination_table_id BIGINT NULL REFERENCES section_tables(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    movement_purpose VARCHAR(60) NOT NULL,
    movement_status VARCHAR(40) NOT NULL DEFAULT 'DISPATCHED',
    dispatched_by BIGINT NOT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    dispatched_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    dispatch_remarks TEXT NULL,
    received_by BIGINT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    received_at TIMESTAMPTZ NULL,
    receipt_remarks TEXT NULL,
    discrepancy_details TEXT NULL,
    discrepancy_reported_by BIGINT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    discrepancy_reported_at TIMESTAMPTZ NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_bundle_movements_ref UNIQUE (movement_reference),
    CONSTRAINT chk_bundle_movements_purpose CHECK (
        movement_purpose IN (
            'INITIAL_DISPATCH_TO_SEALING',
            'SEALING_TO_SCRUTINY',
            'SCRUTINY_TO_BENCH_CLERK'
        )
    ),
    CONSTRAINT chk_bundle_movements_status CHECK (
        movement_status IN ('DISPATCHED', 'RECEIVED', 'EXCEPTION_PENDING_REVIEW')
    )
);

-- Enforce at most ONE unresolved active movement per bundle
CREATE UNIQUE INDEX IF NOT EXISTS uq_bundle_movements_single_active
    ON bundle_movements (bundle_id)
    WHERE movement_status IN ('DISPATCHED', 'EXCEPTION_PENDING_REVIEW');

CREATE INDEX IF NOT EXISTS idx_bundle_movements_dest_status
    ON bundle_movements (destination_court_id, destination_section_id, destination_table_id, movement_status);

CREATE INDEX IF NOT EXISTS idx_bundle_movements_origin_status
    ON bundle_movements (origin_court_id, origin_section_id, movement_status);

CREATE INDEX IF NOT EXISTS idx_bundle_movements_case
    ON bundle_movements (case_id, dispatched_at DESC);

-- 10. Append-Only Movement Events
CREATE TABLE IF NOT EXISTS bundle_movement_events (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    movement_id BIGINT NULL REFERENCES bundle_movements(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    case_id BIGINT NOT NULL REFERENCES cases(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    bundle_id BIGINT NOT NULL REFERENCES case_bundles(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    event_type VARCHAR(40) NOT NULL,
    from_status VARCHAR(40) NULL,
    to_status VARCHAR(40) NOT NULL,
    actor_user_id BIGINT NOT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    court_id BIGINT NULL REFERENCES courts(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    section_id BIGINT NOT NULL REFERENCES sections(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    table_id BIGINT NULL REFERENCES section_tables(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    remarks TEXT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_bundle_movement_events_type CHECK (
        event_type IN (
            'REGISTERED_CUSTODY',
            'DISPATCHED',
            'RECEIVED',
            'DISCREPANCY_REPORTED',
            'DISCREPANCY_RESOLVED'
        )
    )
);

CREATE INDEX IF NOT EXISTS idx_bundle_movement_events_case
    ON bundle_movement_events (case_id, created_at ASC, id ASC);

-- 11. Sealing Records
CREATE TABLE IF NOT EXISTS bundle_sealing_records (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    case_id BIGINT NOT NULL REFERENCES cases(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    bundle_id BIGINT NOT NULL REFERENCES case_bundles(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    seal_status VARCHAR(30) NOT NULL DEFAULT 'SEALED',
    seal_reference VARCHAR(80) NULL,
    sealed_by BIGINT NOT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    sealed_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    physical_condition_remarks TEXT NOT NULL,
    section_id BIGINT NOT NULL REFERENCES sections(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    table_id BIGINT NULL REFERENCES section_tables(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_bundle_sealing_status CHECK (seal_status IN ('SEALED')),
    CONSTRAINT chk_bundle_sealing_remarks_not_blank CHECK (btrim(physical_condition_remarks) <> '')
);

CREATE INDEX IF NOT EXISTS idx_bundle_sealing_bundle
    ON bundle_sealing_records (bundle_id, sealed_at DESC);

-- 12. Scrutiny Records
CREATE TABLE IF NOT EXISTS case_scrutiny_records (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    case_id BIGINT NOT NULL REFERENCES cases(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    bundle_id BIGINT NOT NULL REFERENCES case_bundles(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    scrutiny_status VARCHAR(40) NOT NULL,
    declared_document_count INTEGER NOT NULL,
    observed_document_count INTEGER NOT NULL,
    verification_remarks TEXT NULL,
    deficiency_details TEXT NULL,
    verified_by BIGINT NOT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    verified_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    section_id BIGINT NOT NULL REFERENCES sections(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    table_id BIGINT NULL REFERENCES section_tables(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_case_scrutiny_status CHECK (
        scrutiny_status IN ('IN_PROGRESS', 'DEFICIENCIES_IDENTIFIED', 'VERIFIED')
    ),
    CONSTRAINT chk_case_scrutiny_obs_count CHECK (observed_document_count >= 0)
);

CREATE INDEX IF NOT EXISTS idx_case_scrutiny_case
    ON case_scrutiny_records (case_id, verified_at DESC, id DESC);

-- 13. Custody Scope Consistency & Append-Only Triggers + updated_at Triggers
CREATE OR REPLACE FUNCTION jt_validate_bundle_custody()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
DECLARE
    v_sec_court_id BIGINT;
    v_sec_is_common BOOLEAN;
    v_tbl_sec_id BIGINT;
BEGIN
    SELECT court_id, is_common INTO v_sec_court_id, v_sec_is_common
    FROM sections
    WHERE id = NEW.current_section_id;

    IF v_sec_is_common IS NULL THEN
        RAISE EXCEPTION 'Invalid current_section_id (%) on case_bundles.', NEW.current_section_id;
    END IF;

    IF NEW.current_court_id IS NULL THEN
        IF v_sec_is_common IS NOT TRUE THEN
            RAISE EXCEPTION 'NULL current_court_id requires the district Common Filing Section.';
        END IF;
    ELSE
        IF v_sec_is_common IS TRUE OR v_sec_court_id IS DISTINCT FROM NEW.current_court_id THEN
            RAISE EXCEPTION 'case_bundles current_section_id (%) does not belong to current_court_id (%).', NEW.current_section_id, NEW.current_court_id;
        END IF;
    END IF;

    IF NEW.current_table_id IS NOT NULL THEN
        SELECT section_id INTO v_tbl_sec_id
        FROM section_tables
        WHERE id = NEW.current_table_id;

        IF v_tbl_sec_id IS DISTINCT FROM NEW.current_section_id THEN
            RAISE EXCEPTION 'case_bundles current_table_id (%) does not belong to current_section_id (%).', NEW.current_table_id, NEW.current_section_id;
        END IF;
    END IF;

    RETURN NEW;
END;
$$;

DROP TRIGGER IF EXISTS trg_validate_bundle_custody ON case_bundles;
CREATE TRIGGER trg_validate_bundle_custody
    BEFORE INSERT OR UPDATE ON case_bundles
    FOR EACH ROW EXECUTE FUNCTION jt_validate_bundle_custody();

CREATE OR REPLACE FUNCTION jt_prevent_history_mutation()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
BEGIN
    RAISE EXCEPTION 'Historical workflow table % is append-only; UPDATE and DELETE are prohibited.', TG_TABLE_NAME;
END;
$$;

DROP TRIGGER IF EXISTS trg_case_number_history_immutable ON case_number_history;
CREATE TRIGGER trg_case_number_history_immutable
    BEFORE UPDATE OR DELETE ON case_number_history
    FOR EACH ROW EXECUTE FUNCTION jt_prevent_history_mutation();

DROP TRIGGER IF EXISTS trg_bundle_movement_events_immutable ON bundle_movement_events;
CREATE TRIGGER trg_bundle_movement_events_immutable
    BEFORE UPDATE OR DELETE ON bundle_movement_events
    FOR EACH ROW EXECUTE FUNCTION jt_prevent_history_mutation();

DROP TRIGGER IF EXISTS trg_case_categories_updated_at ON case_categories;
CREATE TRIGGER trg_case_categories_updated_at
    BEFORE UPDATE ON case_categories
    FOR EACH ROW EXECUTE FUNCTION jt_set_updated_at();

DROP TRIGGER IF EXISTS trg_case_types_updated_at ON case_types;
CREATE TRIGGER trg_case_types_updated_at
    BEFORE UPDATE ON case_types
    FOR EACH ROW EXECUTE FUNCTION jt_set_updated_at();

DROP TRIGGER IF EXISTS trg_case_number_policies_updated_at ON case_number_policies;
CREATE TRIGGER trg_case_number_policies_updated_at
    BEFORE UPDATE ON case_number_policies
    FOR EACH ROW EXECUTE FUNCTION jt_set_updated_at();

DROP TRIGGER IF EXISTS trg_cases_updated_at ON cases;
CREATE TRIGGER trg_cases_updated_at
    BEFORE UPDATE ON cases
    FOR EACH ROW EXECUTE FUNCTION jt_set_updated_at();

DROP TRIGGER IF EXISTS trg_case_bundles_updated_at ON case_bundles;
CREATE TRIGGER trg_case_bundles_updated_at
    BEFORE UPDATE ON case_bundles
    FOR EACH ROW EXECUTE FUNCTION jt_set_updated_at();

DROP TRIGGER IF EXISTS trg_bundle_movements_updated_at ON bundle_movements;
CREATE TRIGGER trg_bundle_movements_updated_at
    BEFORE UPDATE ON bundle_movements
    FOR EACH ROW EXECUTE FUNCTION jt_set_updated_at();
