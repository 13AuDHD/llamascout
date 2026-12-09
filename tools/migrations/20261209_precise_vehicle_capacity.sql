-- One-time pre-deployment migration. Back up the Llama Scout database first.
-- The old selector persisted JSON string "11" for 10+ vehicles.
-- The new numeric answer 11 is stored as a JSON number, not a string.
-- Imported exact capacities live in place_campsite_facts (not place_campsites).
-- Do not modify immutable historical reports or schema snapshots.
-- Inspect candidate rows, including any older numeric 11 that needs individual review.
SELECT a.place_id,a.target_id,a.target_source,a.value_json,
       f.max_vehicles,c.source_provider,c.source_external_id
FROM place_report_current_answers a
LEFT JOIN place_campsites c ON a.target_scope='site' AND a.target_source='campsite_record'
    AND c.id=a.target_id AND c.place_id=a.place_id
LEFT JOIN place_campsite_facts f ON f.campsite_id=c.id
WHERE a.question_key='vehicle_capacity' AND JSON_UNQUOTE(a.value_json)='11';

SELECT a.place_id,a.scope_id,a.scope_source,a.value_json,
       f.max_vehicles,c.source_provider,c.source_external_id
FROM place_report_scoped_answers a
LEFT JOIN place_campsites c ON a.scope_type='site' AND a.scope_source='campsite_record'
    AND c.id=a.scope_id AND c.place_id=a.place_id
LEFT JOIN place_campsite_facts f ON f.campsite_id=c.id
WHERE a.field_key='vehicle_capacity' AND JSON_UNQUOTE(a.value_json)='11';

START TRANSACTION;
UPDATE place_report_current_answers a
LEFT JOIN place_campsites c ON a.target_scope='site' AND a.target_source='campsite_record'
    AND c.id=a.target_id AND c.place_id=a.place_id
LEFT JOIN place_campsite_facts f ON f.campsite_id=c.id
SET a.value_json=CASE
    WHEN f.max_vehicles > 10 AND f.max_vehicles <= 100000
        AND LOWER(c.source_provider) IN ('ridb','recreation.gov','recreation.gov / ridb')
        AND NULLIF(TRIM(c.source_external_id),'') IS NOT NULL
    THEN CAST(f.max_vehicles AS CHAR)
    ELSE JSON_QUOTE('10+')
END
WHERE a.question_key='vehicle_capacity' AND a.answer_state='answered'
    AND JSON_TYPE(a.value_json)='STRING' AND JSON_UNQUOTE(a.value_json)='11';

UPDATE place_report_scoped_answers a
LEFT JOIN place_campsites c ON a.scope_type='site' AND a.scope_source='campsite_record'
    AND c.id=a.scope_id AND c.place_id=a.place_id
LEFT JOIN place_campsite_facts f ON f.campsite_id=c.id
SET a.value_json=CASE
    WHEN f.max_vehicles > 10 AND f.max_vehicles <= 100000
        AND LOWER(c.source_provider) IN ('ridb','recreation.gov','recreation.gov / ridb')
        AND NULLIF(TRIM(c.source_external_id),'') IS NOT NULL
    THEN CAST(f.max_vehicles AS CHAR)
    ELSE JSON_QUOTE('10+')
END
WHERE a.field_key='vehicle_capacity' AND JSON_VALID(a.value_json)
    AND JSON_TYPE(a.value_json)='STRING' AND JSON_UNQUOTE(a.value_json)='11';
COMMIT;

SELECT 'current' AS answer_store,COUNT(*) AS remaining_old_buckets
FROM place_report_current_answers
WHERE question_key='vehicle_capacity' AND JSON_TYPE(value_json)='STRING'
    AND JSON_UNQUOTE(value_json)='11'
UNION ALL
SELECT 'scoped',COUNT(*) FROM place_report_scoped_answers
WHERE field_key='vehicle_capacity' AND JSON_VALID(value_json)
    AND JSON_TYPE(value_json)='STRING' AND JSON_UNQUOTE(value_json)='11';
