-- Run once on the primary Llama Scout database after backing it up.
-- Widen feature values without truncating source text or changing existing nullability,
-- default, character set, collation or comment. Safe to rerun.
SET @feature_ddl = COALESCE((
    SELECT CONCAT(
        'ALTER TABLE `place_campsite_features` MODIFY COLUMN `feature_value` MEDIUMTEXT',
        ' CHARACTER SET ', CHARACTER_SET_NAME,
        ' COLLATE ', COLLATION_NAME,
        IF(IS_NULLABLE = 'YES', ' NULL', ' NOT NULL'),
        IF(COLUMN_DEFAULT IS NULL, '', CONCAT(' DEFAULT ', COLUMN_DEFAULT)),
        ' COMMENT ', QUOTE(COLUMN_COMMENT)
    )
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'place_campsite_features'
      AND COLUMN_NAME = 'feature_value'
      AND DATA_TYPE IN ('char','varchar','tinytext','text')
), 'DO 0');
PREPARE feature_stmt FROM @feature_ddl;
EXECUTE feature_stmt;
DEALLOCATE PREPARE feature_stmt;

SET @feature_ddl = COALESCE((
    SELECT CONCAT(
        'ALTER TABLE `place_facility_features` MODIFY COLUMN `feature_value` MEDIUMTEXT',
        ' CHARACTER SET ', CHARACTER_SET_NAME,
        ' COLLATE ', COLLATION_NAME,
        IF(IS_NULLABLE = 'YES', ' NULL', ' NOT NULL'),
        IF(COLUMN_DEFAULT IS NULL, '', CONCAT(' DEFAULT ', COLUMN_DEFAULT)),
        ' COMMENT ', QUOTE(COLUMN_COMMENT)
    )
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'place_facility_features'
      AND COLUMN_NAME = 'feature_value'
      AND DATA_TYPE IN ('char','varchar','tinytext','text')
), 'DO 0');
PREPARE feature_stmt FROM @feature_ddl;
EXECUTE feature_stmt;
DEALLOCATE PREPARE feature_stmt;
