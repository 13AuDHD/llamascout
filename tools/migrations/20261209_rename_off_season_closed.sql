-- Rename the existing closed-season classification in place.
-- Run with the season-label release. IDs, dates, rates and related records stay intact.
UPDATE place_seasons
SET name = 'Closed'
WHERE LOWER(TRIM(REGEXP_REPLACE(name, '[[:space:]]+', ' '))) = 'off season';
