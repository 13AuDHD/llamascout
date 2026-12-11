-- Run on the primary Llama Scout database after backing it up.
-- Preserve complete RIDB attribute names and link titles. Safe to rerun.
SET @qualifier_ddl = COALESCE((
    SELECT CONCAT(
        'ALTER TABLE `place_campsite_features` MODIFY COLUMN `qualifier` MEDIUMTEXT',
        ' CHARACTER SET ', CHARACTER_SET_NAME,
        ' COLLATE ', COLLATION_NAME,
        IF(IS_NULLABLE = 'YES', ' NULL', ' NOT NULL'),
        IF(COLUMN_DEFAULT IS NULL, '', CONCAT(' DEFAULT ', COLUMN_DEFAULT)),
        ' COMMENT ', QUOTE(COLUMN_COMMENT)
    )
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'place_campsite_features'
      AND COLUMN_NAME = 'qualifier'
      AND DATA_TYPE IN ('char','varchar','tinytext','text')
), 'DO 0');
PREPARE qualifier_stmt FROM @qualifier_ddl;
EXECUTE qualifier_stmt;
DEALLOCATE PREPARE qualifier_stmt;

SET @qualifier_ddl = COALESCE((
    SELECT CONCAT(
        'ALTER TABLE `place_facility_features` MODIFY COLUMN `qualifier` MEDIUMTEXT',
        ' CHARACTER SET ', CHARACTER_SET_NAME,
        ' COLLATE ', COLLATION_NAME,
        IF(IS_NULLABLE = 'YES', ' NULL', ' NOT NULL'),
        IF(COLUMN_DEFAULT IS NULL, '', CONCAT(' DEFAULT ', COLUMN_DEFAULT)),
        ' COMMENT ', QUOTE(COLUMN_COMMENT)
    )
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'place_facility_features'
      AND COLUMN_NAME = 'qualifier'
      AND DATA_TYPE IN ('char','varchar','tinytext','text')
), 'DO 0');
PREPARE qualifier_stmt FROM @qualifier_ddl;
EXECUTE qualifier_stmt;
DEALLOCATE PREPARE qualifier_stmt;
