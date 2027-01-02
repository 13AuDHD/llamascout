-- Run against Llama Scout's dedicated REFERENCE database, not the main app database.
-- Additive covering index for state/national PAD-US classification aggregation.
-- MariaDB 10.11: fail instead of falling back to a locking table-copy operation.
ALTER TABLE reference_units
    ADD INDEX IF NOT EXISTS idx_reference_units_classification_review
        (source_id, active, source_designation, source_designation_code, property_type_slug, state_code),
    ALGORITHM=INPLACE,
    LOCK=NONE;
