-- Migration 011: Phase 07 Unified File Movement & Custody Engine (Module 3)
-- Extends existing Phase 05/06 movement tables non-destructively while preserving all live records.

-- 1. Add COURT_HALL organisational section type alongside existing confirmed section types
ALTER TABLE sections DROP CONSTRAINT IF EXISTS chk_sections_type_valid;
ALTER TABLE sections
    ADD CONSTRAINT chk_sections_type_valid CHECK (
        section_type IN (
            'COMMON_FILING',
            'SEALING',
            'SCRUTINY',
            'BENCH_CLERK',
            'COURT_HALL',
            'COPY',
            'STENO',
            'MISCELLANEOUS',
            'RECORD_SECTION',
            'STORE_ROOM'
        )
    );

-- 2. Extend custody_status constraints on case_bundles and case_documents for rejected receipt holding
ALTER TABLE case_bundles DROP CONSTRAINT IF EXISTS chk_case_bundles_custody_status;
ALTER TABLE case_bundles
    ADD CONSTRAINT chk_case_bundles_custody_status CHECK (
        custody_status IN ('IN_CUSTODY', 'IN_TRANSIT', 'RECEIPT_DISCREPANCY', 'REJECTED_RETURN_PENDING')
    );

ALTER TABLE case_documents DROP CONSTRAINT IF EXISTS chk_case_documents_custody_status;
ALTER TABLE case_documents
    ADD CONSTRAINT chk_case_documents_custody_status CHECK (
        custody_status IN ('IN_CUSTODY', 'IN_TRANSIT', 'RECEIPT_DISCREPANCY', 'HELD_SEPARATELY', 'REJECTED_RETURN_PENDING')
    );

-- 3. Extend bundle_movements as the unified Bundle + Independent Document Movement table
ALTER TABLE bundle_movements
    ALTER COLUMN destination_court_id DROP NOT NULL,
    ALTER COLUMN dispatched_at DROP NOT NULL,
    ALTER COLUMN dispatched_at DROP DEFAULT;

ALTER TABLE bundle_movements
    ADD COLUMN IF NOT EXISTS subject_type VARCHAR(20) NOT NULL DEFAULT 'BUNDLE',
    ADD COLUMN IF NOT EXISTS document_id BIGINT NULL REFERENCES case_documents(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS transfer_mode VARCHAR(30) NOT NULL DEFAULT 'STANDARD_WORKFLOW',
    ADD COLUMN IF NOT EXISTS transit_started_at TIMESTAMPTZ NULL,
    ADD COLUMN IF NOT EXISTS transit_started_by BIGINT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS expected_receipt_date DATE NULL,
    ADD COLUMN IF NOT EXISTS expected_return_date DATE NULL,
    ADD COLUMN IF NOT EXISTS return_required BOOLEAN NOT NULL DEFAULT FALSE,
    ADD COLUMN IF NOT EXISTS return_status VARCHAR(30) NOT NULL DEFAULT 'NOT_REQUIRED',
    ADD COLUMN IF NOT EXISTS related_movement_id BIGINT NULL REFERENCES bundle_movements(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS return_movement_id BIGINT NULL REFERENCES bundle_movements(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS inventory_verification_status VARCHAR(40) NOT NULL DEFAULT 'NOT_VERIFIED',
    ADD COLUMN IF NOT EXISTS rejected_by BIGINT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS rejected_at TIMESTAMPTZ NULL,
    ADD COLUMN IF NOT EXISTS rejection_reason TEXT NULL,
    ADD COLUMN IF NOT EXISTS cancelled_by BIGINT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS cancelled_at TIMESTAMPTZ NULL,
    ADD COLUMN IF NOT EXISTS cancellation_reason TEXT NULL,
    ADD COLUMN IF NOT EXISTS returned_at TIMESTAMPTZ NULL,
    ADD COLUMN IF NOT EXISTS requires_approval BOOLEAN NOT NULL DEFAULT FALSE,
    ADD COLUMN IF NOT EXISTS approved_by BIGINT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS approved_at TIMESTAMPTZ NULL,
    ADD COLUMN IF NOT EXISTS approval_remarks TEXT NULL,
    ADD COLUMN IF NOT EXISTS transfer_authority_ref VARCHAR(120) NULL,
    ADD COLUMN IF NOT EXISTS idempotency_key VARCHAR(80) NULL;

ALTER TABLE bundle_movements DROP CONSTRAINT IF EXISTS chk_bundle_movements_subject_doc;
ALTER TABLE bundle_movements
    ADD CONSTRAINT chk_bundle_movements_subject_doc CHECK (
        (subject_type = 'BUNDLE' AND document_id IS NULL)
        OR
        (subject_type = 'DOCUMENT' AND document_id IS NOT NULL)
    );

ALTER TABLE bundle_movements DROP CONSTRAINT IF EXISTS chk_bundle_movements_purpose;
ALTER TABLE bundle_movements
    ADD CONSTRAINT chk_bundle_movements_purpose CHECK (
        movement_purpose IN (
            'INITIAL_DISPATCH_TO_SEALING',
            'SEALING_TO_SCRUTINY',
            'SCRUTINY_TO_BENCH_CLERK',
            'SECTION_TO_SECTION',
            'TABLE_TO_TABLE',
            'COURT_HALL_SUBMISSION',
            'COURT_HALL_RETURN',
            'COPY_SECTION_DISPATCH',
            'COPY_SECTION_RETURN',
            'INTER_COURT_TEMPORARY',
            'INTER_COURT_PERMANENT_TRANSFER',
            'DOCUMENT_DISPATCH',
            'DOCUMENT_RETURN',
            'REJECTED_RETURN',
            'RETURN_MOVEMENT'
        )
    );

ALTER TABLE bundle_movements DROP CONSTRAINT IF EXISTS chk_bundle_movements_status;
ALTER TABLE bundle_movements
    ADD CONSTRAINT chk_bundle_movements_status CHECK (
        movement_status IN (
            'DRAFT',
            'DISPATCHED',
            'IN_TRANSIT',
            'RECEIVED',
            'DISCREPANCY_OPEN',
            'EXCEPTION_PENDING_REVIEW',
            'REJECTED',
            'RETURNED',
            'CANCELLED'
        )
    );

ALTER TABLE bundle_movements DROP CONSTRAINT IF EXISTS chk_bundle_movements_transfer_mode;
ALTER TABLE bundle_movements
    ADD CONSTRAINT chk_bundle_movements_transfer_mode CHECK (
        transfer_mode IN (
            'STANDARD_WORKFLOW',
            'TEMPORARY',
            'PERMANENT_INTERNAL',
            'PERMANENT_INTER_COURT',
            'RETURN'
        )
    );

ALTER TABLE bundle_movements DROP CONSTRAINT IF EXISTS chk_bundle_movements_return_status;
ALTER TABLE bundle_movements
    ADD CONSTRAINT chk_bundle_movements_return_status CHECK (
        return_status IN ('NOT_REQUIRED', 'PENDING_RETURN', 'RETURN_IN_TRANSIT', 'RETURNED')
    );

ALTER TABLE bundle_movements DROP CONSTRAINT IF EXISTS chk_bundle_movements_inv_verif;
ALTER TABLE bundle_movements
    ADD CONSTRAINT chk_bundle_movements_inv_verif CHECK (
        inventory_verification_status IN ('NOT_VERIFIED', 'VERIFIED_COMPLETE', 'VERIFIED_PARTIAL', 'DISCREPANCY_FOUND')
    );

DROP INDEX IF EXISTS uq_bundle_movements_single_active;
CREATE UNIQUE INDEX IF NOT EXISTS uq_bundle_movements_single_active
    ON bundle_movements (bundle_id)
    WHERE subject_type = 'BUNDLE'
      AND movement_status IN ('DISPATCHED', 'IN_TRANSIT', 'DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW');

CREATE UNIQUE INDEX IF NOT EXISTS uq_doc_movements_single_active
    ON bundle_movements (document_id)
    WHERE subject_type = 'DOCUMENT'
      AND movement_status IN ('DISPATCHED', 'IN_TRANSIT', 'DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW');

CREATE UNIQUE INDEX IF NOT EXISTS uq_bundle_movements_single_return
    ON bundle_movements (related_movement_id)
    WHERE related_movement_id IS NOT NULL
      AND movement_status <> 'CANCELLED';

CREATE UNIQUE INDEX IF NOT EXISTS uq_bundle_movements_idempotency
    ON bundle_movements (idempotency_key)
    WHERE idempotency_key IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_bundle_movements_doc_status
    ON bundle_movements (document_id, movement_status)
    WHERE document_id IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_bundle_movements_return_due
    ON bundle_movements (return_required, return_status, expected_return_date)
    WHERE return_required = TRUE;

-- 4. Validate movement endpoints & enforce state machine transitions at DB trigger level
CREATE OR REPLACE FUNCTION fn_validate_bundle_movement_integrity()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
DECLARE
    v_o_court BIGINT;
    v_o_common BOOLEAN;
    v_d_court BIGINT;
    v_d_common BOOLEAN;
    v_tbl_sec BIGINT;
    v_doc_case BIGINT;
    v_doc_bnd BIGINT;
BEGIN
    SELECT court_id, is_common INTO v_o_court, v_o_common
    FROM sections WHERE id = NEW.origin_section_id;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'Invalid origin_section_id (%) on bundle_movements.', NEW.origin_section_id;
    END IF;
    IF v_o_common THEN
        IF NEW.origin_court_id IS NOT NULL THEN
            RAISE EXCEPTION 'Common Filing origin_section_id (%) must have NULL origin_court_id.', NEW.origin_section_id;
        END IF;
    ELSIF NEW.origin_court_id IS NULL OR NEW.origin_court_id <> v_o_court THEN
        RAISE EXCEPTION 'origin_court_id (%) does not match origin_section_id (%).', NEW.origin_court_id, NEW.origin_section_id;
    END IF;
    IF NEW.origin_table_id IS NOT NULL THEN
        SELECT section_id INTO v_tbl_sec FROM section_tables WHERE id = NEW.origin_table_id;
        IF v_tbl_sec IS DISTINCT FROM NEW.origin_section_id THEN
            RAISE EXCEPTION 'origin_table_id (%) does not belong to origin_section_id (%).', NEW.origin_table_id, NEW.origin_section_id;
        END IF;
    END IF;

    SELECT court_id, is_common INTO v_d_court, v_d_common
    FROM sections WHERE id = NEW.destination_section_id;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'Invalid destination_section_id (%) on bundle_movements.', NEW.destination_section_id;
    END IF;
    IF v_d_common THEN
        IF NEW.destination_court_id IS NOT NULL THEN
            RAISE EXCEPTION 'Common Filing destination_section_id (%) must have NULL destination_court_id.', NEW.destination_section_id;
        END IF;
    ELSIF NEW.destination_court_id IS NULL OR NEW.destination_court_id <> v_d_court THEN
        RAISE EXCEPTION 'destination_court_id (%) does not match destination_section_id (%).', NEW.destination_court_id, NEW.destination_section_id;
    END IF;
    IF NEW.destination_table_id IS NOT NULL THEN
        SELECT section_id INTO v_tbl_sec FROM section_tables WHERE id = NEW.destination_table_id;
        IF v_tbl_sec IS DISTINCT FROM NEW.destination_section_id THEN
            RAISE EXCEPTION 'destination_table_id (%) does not belong to destination_section_id (%).', NEW.destination_table_id, NEW.destination_section_id;
        END IF;
    END IF;

    IF NEW.subject_type = 'DOCUMENT' THEN
        SELECT case_id, bundle_id INTO v_doc_case, v_doc_bnd
        FROM case_documents WHERE id = NEW.document_id;
        IF v_doc_case IS NULL OR v_doc_case <> NEW.case_id OR v_doc_bnd <> NEW.bundle_id THEN
            RAISE EXCEPTION 'document_id (%) does not match case_id (%) / bundle_id (%).', NEW.document_id, NEW.case_id, NEW.bundle_id;
        END IF;
    END IF;

    IF TG_OP = 'UPDATE' AND NEW.movement_status IS DISTINCT FROM OLD.movement_status THEN
        IF OLD.movement_status IN ('RETURNED', 'CANCELLED') THEN
            RAISE EXCEPTION 'Terminal movement status % cannot transition to %.', OLD.movement_status, NEW.movement_status;
        END IF;
        IF OLD.movement_status = 'DRAFT' AND NEW.movement_status NOT IN ('DISPATCHED', 'IN_TRANSIT', 'CANCELLED') THEN
            RAISE EXCEPTION 'Invalid movement transition from DRAFT to %.', NEW.movement_status;
        END IF;
        IF OLD.movement_status = 'DISPATCHED' AND NEW.movement_status NOT IN ('IN_TRANSIT', 'RECEIVED', 'DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW', 'REJECTED') THEN
            RAISE EXCEPTION 'Invalid movement transition from DISPATCHED to %.', NEW.movement_status;
        END IF;
        IF OLD.movement_status = 'IN_TRANSIT' AND NEW.movement_status NOT IN ('RECEIVED', 'DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW', 'REJECTED') THEN
            RAISE EXCEPTION 'Invalid movement transition from IN_TRANSIT to %.', NEW.movement_status;
        END IF;
        IF OLD.movement_status IN ('DISCREPANCY_OPEN', 'EXCEPTION_PENDING_REVIEW') AND NEW.movement_status NOT IN ('RECEIVED', 'REJECTED', 'RETURNED') THEN
            RAISE EXCEPTION 'Invalid movement transition from % to %.', OLD.movement_status, NEW.movement_status;
        END IF;
        IF OLD.movement_status = 'REJECTED' AND NEW.movement_status <> 'RETURNED' THEN
            RAISE EXCEPTION 'Rejected movement can only transition to RETURNED after confirmed return/reconciliation (got %).', NEW.movement_status;
        END IF;
        IF OLD.movement_status = 'RECEIVED' AND NEW.movement_status <> 'RETURNED' THEN
            RAISE EXCEPTION 'Received movement can only transition to RETURNED upon completed return movement (got %).', NEW.movement_status;
        END IF;
    END IF;

    RETURN NEW;
END;
$$;

DROP TRIGGER IF EXISTS trg_validate_bundle_movement_integrity ON bundle_movements;
CREATE TRIGGER trg_validate_bundle_movement_integrity
    BEFORE INSERT OR UPDATE ON bundle_movements
    FOR EACH ROW EXECUTE FUNCTION fn_validate_bundle_movement_integrity();

-- 5. Extend bundle_movement_events, bundle_movement_manifest_items, and document_custody_events
ALTER TABLE bundle_movement_events
    ADD COLUMN IF NOT EXISTS document_id BIGINT NULL REFERENCES case_documents(id) ON UPDATE CASCADE ON DELETE RESTRICT;

ALTER TABLE bundle_movement_events DROP CONSTRAINT IF EXISTS chk_bundle_movement_events_type;
ALTER TABLE bundle_movement_events
    ADD CONSTRAINT chk_bundle_movement_events_type CHECK (
        event_type IN (
            'REGISTERED_CUSTODY',
            'DRAFT_CREATED',
            'CANCELLED',
            'DISPATCHED',
            'IN_TRANSIT',
            'RECEIVED',
            'PARTIAL_VERIFICATION',
            'DISCREPANCY_REPORTED',
            'DISCREPANCY_RESOLVED',
            'REJECTED',
            'RETURN_INITIATED',
            'RETURNED',
            'TRANSFER_APPROVED',
            'INTER_COURT_OWNERSHIP_TRANSFERRED'
        )
    );

ALTER TABLE bundle_movement_manifest_items DROP CONSTRAINT IF EXISTS chk_manifest_receipt_status;
ALTER TABLE bundle_movement_manifest_items
    ADD CONSTRAINT chk_manifest_receipt_status CHECK (
        receipt_status IN (
            'PENDING',
            'RECEIVED_WITH_BUNDLE',
            'RECEIVED_UNVERIFIED_SEALED',
            'VERIFIED_INTACT',
            'MISSING_DISCREPANCY',
            'CONDITION_DISCREPANCY',
            'EXCLUDED',
            'DISCREPANCY_REPORTED'
        )
    );

ALTER TABLE document_custody_events DROP CONSTRAINT IF EXISTS chk_doc_custody_event_type;
ALTER TABLE document_custody_events
    ADD CONSTRAINT chk_doc_custody_event_type CHECK (
        event_type IN (
            'REGISTERED',
            'PRESENCE_VERIFIED',
            'LABEL_ATTACHED',
            'DISPATCHED_WITH_BUNDLE',
            'RECEIVED_WITH_BUNDLE',
            'DISPATCHED_INDEPENDENTLY',
            'IN_TRANSIT_INDEPENDENT',
            'RECEIVED_INDEPENDENTLY',
            'RETURNED_TO_BUNDLE',
            'REJECTED_MOVEMENT',
            'DISCREPANCY_FLAGGED',
            'RECONCILED',
            'VOIDED'
        )
    );

-- 6. Append-Only Inter-Court Transfer History Ledger
CREATE TABLE IF NOT EXISTS case_court_transfers (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    case_id BIGINT NOT NULL REFERENCES cases(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    bundle_id BIGINT NOT NULL REFERENCES case_bundles(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    movement_id BIGINT NOT NULL REFERENCES bundle_movements(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    transfer_kind VARCHAR(30) NOT NULL,
    from_court_id BIGINT NOT NULL REFERENCES courts(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    to_court_id BIGINT NOT NULL REFERENCES courts(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    from_section_id BIGINT NOT NULL REFERENCES sections(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    to_section_id BIGINT NOT NULL REFERENCES sections(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    authority_reference VARCHAR(120) NULL,
    transfer_reason TEXT NOT NULL,
    initiated_by BIGINT NOT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    approved_by BIGINT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    received_by BIGINT NOT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    completed_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_cct_kind CHECK (transfer_kind IN ('TEMPORARY_CUSTODY', 'PERMANENT_OWNERSHIP')),
    CONSTRAINT chk_cct_diff_court CHECK (from_court_id <> to_court_id),
    CONSTRAINT chk_cct_reason_not_blank CHECK (btrim(transfer_reason) <> '')
);

CREATE INDEX IF NOT EXISTS idx_case_court_transfers_case
    ON case_court_transfers (case_id, completed_at DESC, id DESC);

DROP TRIGGER IF EXISTS trg_case_court_transfers_immutable ON case_court_transfers;
CREATE TRIGGER trg_case_court_transfers_immutable
    BEFORE UPDATE OR DELETE ON case_court_transfers
    FOR EACH ROW EXECUTE FUNCTION jt_prevent_history_mutation();

-- 7. Configurable Movement Deadline & Inter-Court Approval Policies (Never hardcoded official timelines)
CREATE TABLE IF NOT EXISTS movement_deadline_policies (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    policy_code VARCHAR(60) NOT NULL,
    movement_purpose VARCHAR(60) NOT NULL,
    court_id BIGINT NULL REFERENCES courts(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    expected_receipt_hours INTEGER NULL CHECK (expected_receipt_hours IS NULL OR expected_receipt_hours BETWEEN 1 AND 720),
    expected_return_days INTEGER NULL CHECK (expected_return_days IS NULL OR expected_return_days BETWEEN 1 AND 365),
    requires_supervisor_approval BOOLEAN NOT NULL DEFAULT FALSE,
    description TEXT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_movement_deadline_policies_code UNIQUE (policy_code),
    CONSTRAINT chk_mdp_code_not_blank CHECK (btrim(policy_code) <> '')
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_mdp_active_purpose_court
    ON movement_deadline_policies (movement_purpose, COALESCE(court_id, 0))
    WHERE is_active = TRUE;

DROP TRIGGER IF EXISTS trg_movement_deadline_policies_updated_at ON movement_deadline_policies;
CREATE TRIGGER trg_movement_deadline_policies_updated_at
    BEFORE UPDATE ON movement_deadline_policies
    FOR EACH ROW EXECUTE FUNCTION jt_set_updated_at();
