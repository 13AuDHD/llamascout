-- Extend the existing Site type without replacing existing enum members,
-- nullability, default, character set, collation or comment.
-- Run on the primary Llama Scout MariaDB database. Safe to rerun.
SET @site_type_ddl = COALESCE((
    SELECT CONCAT(
        'ALTER TABLE `place_campsites` MODIFY COLUMN `site_type` ',
        CASE WHEN DATA_TYPE = 'enum' THEN
            CONCAT(LEFT(COLUMN_TYPE, CHAR_LENGTH(COLUMN_TYPE) - 1), ',', QUOTE('equestrian_site'), ')')
        ELSE CONCAT(DATA_TYPE, '(64)') END,
        ' CHARACTER SET ', CHARACTER_SET_NAME,
        ' COLLATE ', COLLATION_NAME,
        IF(IS_NULLABLE = 'YES', ' NULL', ' NOT NULL'),
        IF(COLUMN_DEFAULT IS NULL, '', CONCAT(' DEFAULT ', COLUMN_DEFAULT)),
        ' COMMENT ', QUOTE(COLUMN_COMMENT)
    )
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'place_campsites'
      AND COLUMN_NAME = 'site_type'
      AND (
          (DATA_TYPE = 'enum' AND LOCATE(QUOTE('equestrian_site'), COLUMN_TYPE) = 0)
          OR (DATA_TYPE IN ('char', 'varchar') AND CHARACTER_MAXIMUM_LENGTH < 15)
      )
), 'DO 0');
PREPARE site_type_stmt FROM @site_type_ddl;
EXECUTE site_type_stmt;
DEALLOCATE PREPARE site_type_stmt;

SET @site_type_ddl = COALESCE((
    SELECT CONCAT(
        'ALTER TABLE `place_map_camping_sites` MODIFY COLUMN `site_type` ',
        CASE WHEN DATA_TYPE = 'enum' THEN
            CONCAT(LEFT(COLUMN_TYPE, CHAR_LENGTH(COLUMN_TYPE) - 1), ',', QUOTE('equestrian_site'), ')')
        ELSE CONCAT(DATA_TYPE, '(64)') END,
        ' CHARACTER SET ', CHARACTER_SET_NAME,
        ' COLLATE ', COLLATION_NAME,
        IF(IS_NULLABLE = 'YES', ' NULL', ' NOT NULL'),
        IF(COLUMN_DEFAULT IS NULL, '', CONCAT(' DEFAULT ', COLUMN_DEFAULT)),
        ' COMMENT ', QUOTE(COLUMN_COMMENT)
    )
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'place_map_camping_sites'
      AND COLUMN_NAME = 'site_type'
      AND (
          (DATA_TYPE = 'enum' AND LOCATE(QUOTE('equestrian_site'), COLUMN_TYPE) = 0)
          OR (DATA_TYPE IN ('char', 'varchar') AND CHARACTER_MAXIMUM_LENGTH < 15)
      )
), 'DO 0');
PREPARE site_type_stmt FROM @site_type_ddl;
EXECUTE site_type_stmt;
DEALLOCATE PREPARE site_type_stmt;
