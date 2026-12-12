-- Migration 009: Phase 06 Individual Document Registration, Document QR Tracking,
-- Index Version History, Reconciliation, Custody Events & Bundle Manifest Integration
-- Preserves all existing Phase 01-05 cases, bundles, movements, and permanent numbers untouched.

-- 1. Extend existing case_bundles non-destructively (existing Phase 05 rows default to PENDING_RECONCILIATION)
ALTER TABLE case_bundles
    ADD COLUMN IF NOT EXISTS inventory_status VARCHAR(40) NOT NULL DEFAULT 'PENDING_RECONCILIATION',
    ADD COLUMN IF NOT EXISTS current_index_version INTEGER NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS labels_attached_confirmed_by BIGINT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS labels_attached_confirmed_at TIMESTAMPTZ NULL;

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'chk_case_bundles_inventory_status') THEN
        ALTER TABLE case_bundles
            ADD CONSTRAINT chk_case_bundles_inventory_status CHECK (
                inventory_status IN (
                    'PENDING_REGISTRATION',
                    'PENDING_RECONCILIATION',
                    'LABELS_PENDING_ATTACHMENT',
                    'RECONCILED_READY',
                    'DISCREPANCY_OPEN'
                )
            );
    END IF;
END $$;

-- 2. Configurable Document Categories
CREATE TABLE IF NOT EXISTS document_categories (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    category_code VARCHAR(40) NOT NULL,
    category_name VARCHAR(120) NOT NULL,
    description TEXT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_doc_categories_code_not_blank CHECK (btrim(category_code) <> ''),
    CONSTRAINT chk_doc_categories_name_not_blank CHECK (btrim(category_name) <> '')
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_doc_categories_code_upper
    ON document_categories (upper(btrim(category_code)));

DROP TRIGGER IF EXISTS trg_document_categories_updated_at ON document_categories;
CREATE TRIGGER trg_document_categories_updated_at
    BEFORE UPDATE ON document_categories
    FOR EACH ROW EXECUTE FUNCTION jt_set_updated_at();

-- 3. Configurable Document Types
CREATE TABLE IF NOT EXISTS document_types (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    category_id BIGINT NOT NULL REFERENCES document_categories(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    type_code VARCHAR(40) NOT NULL,
    type_name VARCHAR(150) NOT NULL,
    description TEXT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_doc_types_code_not_blank CHECK (btrim(type_code) <> ''),
    CONSTRAINT chk_doc_types_name_not_blank CHECK (btrim(type_name) <> '')
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_doc_types_code_upper
    ON document_types (upper(btrim(type_code)));

CREATE INDEX IF NOT EXISTS idx_doc_types_cat_active
    ON document_types (category_id, is_active, type_name);

DROP TRIGGER IF EXISTS trg_document_types_updated_at ON document_types;
CREATE TRIGGER trg_document_types_updated_at
    BEFORE UPDATE ON document_types
    FOR EACH ROW EXECUTE FUNCTION jt_set_updated_at();

-- 4. Native sequence for immutable global document references
CREATE SEQUENCE IF NOT EXISTS seq_document_ref START WITH 1 INCREMENT BY 1;

-- 5. Individual Physical Case Documents
CREATE TABLE IF NOT EXISTS case_documents (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    case_id BIGINT NOT NULL REFERENCES cases(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    bundle_id BIGINT NOT NULL REFERENCES case_bundles(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    document_reference VARCHAR(60) NOT NULL,
    qr_token VARCHAR(128) NOT NULL,
    document_type_id BIGINT NOT NULL REFERENCES document_types(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    document_name VARCHAR(200) NOT NULL,
    document_description TEXT NULL,
    document_date DATE NULL,
    filing_date DATE NOT NULL,
    page_count INTEGER NOT NULL,
    physical_copy_type VARCHAR(40) NOT NULL DEFAULT 'ORIGINAL',
    source_document_id BIGINT NULL REFERENCES case_documents(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    index_position INTEGER NOT NULL,
    document_status VARCHAR(40) NOT NULL DEFAULT 'ACTIVE',
    physical_presence_status VARCHAR(40) NOT NULL DEFAULT 'CONFIRMED_IN_BUNDLE',
    custody_status VARCHAR(40) NOT NULL DEFAULT 'IN_CUSTODY',
    digital_availability_status VARCHAR(40) NOT NULL DEFAULT 'NONE',
    confidentiality_level VARCHAR(40) NOT NULL DEFAULT 'STANDARD',
    is_supplementary BOOLEAN NOT NULL DEFAULT FALSE,
    label_attached_confirmed BOOLEAN NOT NULL DEFAULT FALSE,
    label_attached_confirmed_by BIGINT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    label_attached_confirmed_at TIMESTAMPTZ NULL,
    current_court_id BIGINT NULL REFERENCES courts(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    current_section_id BIGINT NOT NULL REFERENCES sections(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    current_table_id BIGINT NULL REFERENCES section_tables(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    current_custodian_user_id BIGINT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    last_verified_at TIMESTAMPTZ NULL,
    last_verified_by BIGINT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    registered_by BIGINT NOT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    registered_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    idempotency_key VARCHAR(80) NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_case_documents_ref UNIQUE (document_reference),
    CONSTRAINT uq_case_documents_qr_token UNIQUE (qr_token),
    CONSTRAINT uq_case_documents_idempotency UNIQUE (idempotency_key),
    CONSTRAINT chk_case_documents_name_not_blank CHECK (btrim(document_name) <> ''),
    CONSTRAINT chk_case_documents_pages CHECK (page_count >= 1),
    CONSTRAINT chk_case_documents_pos CHECK (index_position >= 1),
    CONSTRAINT chk_case_documents_copy_type CHECK (
        physical_copy_type IN ('ORIGINAL', 'PHOTOCOPY', 'CERTIFIED_COPY', 'OFFICE_COPY', 'OTHER_COPY')
    ),
    CONSTRAINT chk_case_documents_doc_status CHECK (
        document_status IN ('ACTIVE', 'SUPPLEMENTARY', 'VOIDED', 'SUPERSEDED')
    ),
    CONSTRAINT chk_case_documents_presence_status CHECK (
        physical_presence_status IN (
            'CONFIRMED_IN_BUNDLE',
            'CONFIRMED_OUTSIDE_BUNDLE',
            'PENDING_INCLUSION',
            'MISSING',
            'UNVERIFIED',
            'IN_TRANSIT'
        )
    ),
    CONSTRAINT chk_case_documents_custody_status CHECK (
        custody_status IN ('IN_CUSTODY', 'IN_TRANSIT', 'RECEIPT_DISCREPANCY', 'HELD_SEPARATELY')
    ),
    CONSTRAINT chk_case_documents_digital_status CHECK (
        digital_availability_status IN ('NONE', 'PENDING_DIGITISATION', 'DIGITALLY_AVAILABLE')
    ),
    CONSTRAINT chk_case_documents_conf_level CHECK (
        confidentiality_level IN ('STANDARD', 'RESTRICTED_CHAMBER', 'SEALED_COVER')
    ),
    CONSTRAINT chk_case_documents_not_self_source CHECK (source_document_id IS NULL OR source_document_id <> id)
);

CREATE INDEX IF NOT EXISTS idx_case_documents_case_pos
    ON case_documents (case_id, index_position ASC, id ASC);

CREATE INDEX IF NOT EXISTS idx_case_documents_bundle
    ON case_documents (bundle_id, physical_presence_status, document_status);

CREATE INDEX IF NOT EXISTS idx_case_documents_custody
    ON case_documents (current_court_id, current_section_id, current_table_id, custody_status);

DROP TRIGGER IF EXISTS trg_case_documents_updated_at ON case_documents;
CREATE TRIGGER trg_case_documents_updated_at
    BEFORE UPDATE ON case_documents
    FOR EACH ROW EXECUTE FUNCTION jt_set_updated_at();

-- Validate case/bundle consistency, source copy parent, custody hierarchy, and zero QR token collision with bundles
CREATE OR REPLACE FUNCTION fn_validate_document_integrity()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
DECLARE
    bnd_case_id BIGINT;
    src_case_id BIGINT;
    sec_court_id BIGINT;
    sec_is_common BOOLEAN;
    tbl_sec_id BIGINT;
BEGIN
    SELECT case_id INTO bnd_case_id FROM case_bundles WHERE id = NEW.bundle_id;
    IF bnd_case_id IS NULL OR bnd_case_id <> NEW.case_id THEN
        RAISE EXCEPTION 'Document bundle_id=% does not belong to case_id=%', NEW.bundle_id, NEW.case_id;
    END IF;

    IF NEW.source_document_id IS NOT NULL THEN
        SELECT case_id INTO src_case_id FROM case_documents WHERE id = NEW.source_document_id;
        IF src_case_id IS NULL OR src_case_id <> NEW.case_id THEN
            RAISE EXCEPTION 'Source document_id=% does not belong to case_id=%', NEW.source_document_id, NEW.case_id;
        END IF;
    END IF;

    IF EXISTS (SELECT 1 FROM case_bundles WHERE qr_token = NEW.qr_token) THEN
        RAISE EXCEPTION 'QR token ambiguity rejected: token already assigned to a case bundle';
    END IF;

    SELECT court_id, is_common INTO sec_court_id, sec_is_common
    FROM sections WHERE id = NEW.current_section_id;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Document current_section_id=% does not exist', NEW.current_section_id;
    END IF;

    IF sec_is_common THEN
        IF NEW.current_court_id IS NOT NULL THEN
            RAISE EXCEPTION 'Document held by Common Filing Section cannot set current_court_id';
        END IF;
    ELSE
        IF NEW.current_court_id IS NULL OR NEW.current_court_id <> sec_court_id THEN
            RAISE EXCEPTION 'Document current_court_id must match section court_id';
        END IF;
    END IF;

    IF NEW.current_table_id IS NOT NULL THEN
        SELECT section_id INTO tbl_sec_id FROM section_tables WHERE id = NEW.current_table_id;
        IF tbl_sec_id IS NULL OR tbl_sec_id <> NEW.current_section_id THEN
            RAISE EXCEPTION 'Document current_table_id=% does not belong to current_section_id=%', NEW.current_table_id, NEW.current_section_id;
        END IF;
    END IF;

    RETURN NEW;
END;
$$;

DROP TRIGGER IF EXISTS trg_validate_document_integrity ON case_documents;
CREATE TRIGGER trg_validate_document_integrity
    BEFORE INSERT OR UPDATE ON case_documents
    FOR EACH ROW EXECUTE FUNCTION fn_validate_document_integrity();

CREATE OR REPLACE FUNCTION fn_prevent_bundle_doc_qr_collision()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
BEGIN
    IF EXISTS (SELECT 1 FROM case_documents WHERE qr_token = NEW.qr_token) THEN
        RAISE EXCEPTION 'QR token ambiguity rejected: token already assigned to a case document';
    END IF;
    RETURN NEW;
END;
$$;

DROP TRIGGER IF EXISTS trg_prevent_bundle_doc_qr_collision ON case_bundles;
CREATE TRIGGER trg_prevent_bundle_doc_qr_collision
    BEFORE INSERT OR UPDATE OF qr_token ON case_bundles
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_bundle_doc_qr_collision();

-- 6. Immutable Document Metadata Revision History
CREATE TABLE IF NOT EXISTS document_revisions (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    document_id BIGINT NOT NULL REFERENCES case_documents(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    revision_number INTEGER NOT NULL CHECK (revision_number >= 1),
    previous_values JSONB NOT NULL,
    revised_values JSONB NOT NULL,
    change_reason TEXT NOT NULL,
    changed_by BIGINT NOT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    changed_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_document_revisions_num UNIQUE (document_id, revision_number),
    CONSTRAINT chk_document_revisions_reason CHECK (btrim(change_reason) <> '')
);

CREATE OR REPLACE FUNCTION fn_immutable_phase06_log()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
BEGIN
    RAISE EXCEPTION 'Historical records in % are strictly append-only and cannot be modified or deleted', TG_TABLE_NAME;
END;
$$;

DROP TRIGGER IF EXISTS trg_document_revisions_immutable ON document_revisions;
CREATE TRIGGER trg_document_revisions_immutable
    BEFORE UPDATE OR DELETE ON document_revisions
    FOR EACH ROW EXECUTE FUNCTION fn_immutable_phase06_log();

-- 7. Document Index Version Snapshots (Append-Only)
CREATE TABLE IF NOT EXISTS document_index_versions (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    case_id BIGINT NOT NULL REFERENCES cases(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    bundle_id BIGINT NOT NULL REFERENCES case_bundles(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    version_number INTEGER NOT NULL CHECK (version_number >= 1),
    total_documents INTEGER NOT NULL DEFAULT 0,
    in_bundle_documents INTEGER NOT NULL DEFAULT 0,
    total_pages INTEGER NOT NULL DEFAULT 0,
    change_reason TEXT NOT NULL,
    created_by BIGINT NOT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_doc_index_versions_bundle_ver UNIQUE (bundle_id, version_number),
    CONSTRAINT chk_doc_index_versions_reason CHECK (btrim(change_reason) <> '')
);

DROP TRIGGER IF EXISTS trg_doc_index_versions_immutable ON document_index_versions;
CREATE TRIGGER trg_doc_index_versions_immutable
    BEFORE UPDATE OR DELETE ON document_index_versions
    FOR EACH ROW EXECUTE FUNCTION fn_immutable_phase06_log();

CREATE TABLE IF NOT EXISTS document_index_version_items (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    index_version_id BIGINT NOT NULL REFERENCES document_index_versions(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    document_id BIGINT NOT NULL REFERENCES case_documents(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    serial_number INTEGER NOT NULL CHECK (serial_number >= 1),
    document_reference VARCHAR(60) NOT NULL,
    document_type_id BIGINT NOT NULL REFERENCES document_types(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    document_type_name VARCHAR(150) NOT NULL,
    document_name VARCHAR(200) NOT NULL,
    physical_copy_type VARCHAR(40) NOT NULL,
    source_document_reference VARCHAR(60) NULL,
    page_count INTEGER NOT NULL CHECK (page_count >= 1),
    physical_presence_status VARCHAR(40) NOT NULL,
    document_status VARCHAR(40) NOT NULL,
    is_supplementary BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_doc_index_version_items_ver
    ON document_index_version_items (index_version_id, serial_number ASC);

DROP TRIGGER IF EXISTS trg_doc_index_version_items_immutable ON document_index_version_items;
CREATE TRIGGER trg_doc_index_version_items_immutable
    BEFORE UPDATE OR DELETE ON document_index_version_items
    FOR EACH ROW EXECUTE FUNCTION fn_immutable_phase06_log();

-- Link bundle_movements to index_version_id & inventory receipt tracking
ALTER TABLE bundle_movements
    ADD COLUMN IF NOT EXISTS index_version_id BIGINT NULL REFERENCES document_index_versions(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS manifest_document_count INTEGER NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS inventory_receipt_note VARCHAR(60) NULL;

-- 8. Bundle Movement Manifest Items (Per-movement document inclusion snapshot)
CREATE TABLE IF NOT EXISTS bundle_movement_manifest_items (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    movement_id BIGINT NOT NULL REFERENCES bundle_movements(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    document_id BIGINT NOT NULL REFERENCES case_documents(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    included_in_dispatch BOOLEAN NOT NULL DEFAULT TRUE,
    presence_at_dispatch VARCHAR(40) NOT NULL,
    receipt_status VARCHAR(40) NOT NULL DEFAULT 'PENDING',
    remarks TEXT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_manifest_mov_doc UNIQUE (movement_id, document_id),
    CONSTRAINT chk_manifest_receipt_status CHECK (
        receipt_status IN ('PENDING', 'RECEIVED_WITH_BUNDLE', 'RECEIVED_UNVERIFIED_SEALED', 'EXCLUDED', 'DISCREPANCY_REPORTED')
    )
);

-- 9. Physical Document Verification Records
CREATE TABLE IF NOT EXISTS document_verification_records (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    document_id BIGINT NOT NULL REFERENCES case_documents(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    bundle_id BIGINT NOT NULL REFERENCES case_bundles(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    verification_type VARCHAR(40) NOT NULL,
    verification_result VARCHAR(40) NOT NULL,
    expected_page_count INTEGER NOT NULL CHECK (expected_page_count >= 1),
    observed_page_count INTEGER NULL CHECK (observed_page_count IS NULL OR observed_page_count >= 0),
    condition_remarks TEXT NULL,
    discrepancy_details TEXT NULL,
    verified_by BIGINT NOT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    section_id BIGINT NOT NULL REFERENCES sections(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    table_id BIGINT NULL REFERENCES section_tables(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    verified_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_doc_verif_type CHECK (
        verification_type IN ('INITIAL_CHECK', 'SCRUTINY_CHECK', 'PHYSICAL_PRESENCE_CHECK', 'RECONCILIATION_CHECK', 'LABEL_ATTACHMENT_CONFIRM')
    ),
    CONSTRAINT chk_doc_verif_result CHECK (
        verification_result IN ('CONFIRMED_PRESENT', 'CONFIRMED_OUTSIDE_BUNDLE', 'PENDING_INCLUSION', 'PAGE_COUNT_MISMATCH', 'MISSING', 'DAMAGED', 'LABEL_CONFIRMED')
    )
);

CREATE INDEX IF NOT EXISTS idx_doc_verif_doc_time
    ON document_verification_records (document_id, verified_at DESC, id DESC);

-- 10. Bundle Inventory Reconciliation Checks & Items
CREATE TABLE IF NOT EXISTS bundle_inventory_checks (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    case_id BIGINT NOT NULL REFERENCES cases(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    bundle_id BIGINT NOT NULL REFERENCES case_bundles(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    index_version_id BIGINT NULL REFERENCES document_index_versions(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    check_type VARCHAR(50) NOT NULL,
    expected_document_count INTEGER NOT NULL,
    observed_document_count INTEGER NOT NULL,
    missing_count INTEGER NOT NULL DEFAULT 0,
    unexpected_count INTEGER NOT NULL DEFAULT 0,
    discrepancy_summary TEXT NULL,
    resolution_status VARCHAR(30) NOT NULL DEFAULT 'MATCHED',
    resolved_by BIGINT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    resolved_at TIMESTAMPTZ NULL,
    verified_by BIGINT NOT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    section_id BIGINT NOT NULL REFERENCES sections(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    table_id BIGINT NULL REFERENCES section_tables(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_bic_type CHECK (
        check_type IN ('INITIAL_FILING_RECONCILIATION', 'LEGACY_RECONCILIATION', 'SCRUTINY_RECONCILIATION', 'DECLARED_COUNT_CORRECTION')
    ),
    CONSTRAINT chk_bic_resolution CHECK (resolution_status IN ('MATCHED', 'OPEN', 'RESOLVED'))
);

CREATE INDEX IF NOT EXISTS idx_bundle_inventory_checks_bundle
    ON bundle_inventory_checks (bundle_id, created_at DESC);

CREATE TABLE IF NOT EXISTS bundle_inventory_check_items (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    inventory_check_id BIGINT NOT NULL REFERENCES bundle_inventory_checks(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    document_id BIGINT NULL REFERENCES case_documents(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    item_status VARCHAR(30) NOT NULL,
    expected_pages INTEGER NULL,
    observed_pages INTEGER NULL,
    notes TEXT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_bici_status CHECK (item_status IN ('MATCHED', 'MISSING', 'UNEXPECTED', 'PAGE_MISMATCH', 'OUTSIDE_BUNDLE'))
);

-- 11. Append-Only Document Custody Events (Foundation for Phase 07 independent document moves)
CREATE TABLE IF NOT EXISTS document_custody_events (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    document_id BIGINT NOT NULL REFERENCES case_documents(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    case_id BIGINT NOT NULL REFERENCES cases(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    bundle_id BIGINT NOT NULL REFERENCES case_bundles(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    bundle_movement_id BIGINT NULL REFERENCES bundle_movements(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    verification_record_id BIGINT NULL REFERENCES document_verification_records(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    event_type VARCHAR(40) NOT NULL,
    from_court_id BIGINT NULL REFERENCES courts(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    from_section_id BIGINT NULL REFERENCES sections(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    from_table_id BIGINT NULL REFERENCES section_tables(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    to_court_id BIGINT NULL REFERENCES courts(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    to_section_id BIGINT NOT NULL REFERENCES sections(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    to_table_id BIGINT NULL REFERENCES section_tables(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    actor_user_id BIGINT NOT NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    remarks TEXT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_doc_custody_event_type CHECK (
        event_type IN (
            'REGISTERED',
            'PRESENCE_VERIFIED',
            'LABEL_ATTACHED',
            'DISPATCHED_WITH_BUNDLE',
            'RECEIVED_WITH_BUNDLE',
            'DISCREPANCY_FLAGGED',
            'RECONCILED',
            'VOIDED'
        )
    )
);

CREATE INDEX IF NOT EXISTS idx_doc_custody_events_doc
    ON document_custody_events (document_id, created_at ASC, id ASC);

DROP TRIGGER IF EXISTS trg_doc_custody_events_immutable ON document_custody_events;
CREATE TRIGGER trg_doc_custody_events_immutable
    BEFORE UPDATE OR DELETE ON document_custody_events
    FOR EACH ROW EXECUTE FUNCTION fn_immutable_phase06_log();
