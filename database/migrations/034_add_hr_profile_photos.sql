SET @profile_photo_column_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND COLUMN_NAME = 'profile_photo_path'
);
SET @profile_photo_column_sql = IF(
    @profile_photo_column_exists = 0,
    'ALTER TABLE users ADD COLUMN profile_photo_path VARCHAR(255) NULL AFTER role',
    'SELECT 1'
);
PREPARE profile_photo_column_stmt FROM @profile_photo_column_sql;
EXECUTE profile_photo_column_stmt;
DEALLOCATE PREPARE profile_photo_column_stmt;
