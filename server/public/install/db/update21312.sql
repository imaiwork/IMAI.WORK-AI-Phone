-- 24h 节奏：每天跑 / 自定义日期。列已存在则跳过，可重复执行。
SET @c := (SELECT COUNT(1) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = TRIM(BOTH '`' FROM '`la_sv_device`') AND COLUMN_NAME = 'auto_schedule_mode');
SET @s := IF(@c = 0, 'ALTER TABLE `la_sv_device` ADD COLUMN `auto_schedule_mode` tinyint(1) NOT NULL DEFAULT 0 COMMENT ''24h节奏: 0每天跑 1自定义日期'' AFTER `auto_type`', 'DO 0');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;

SET @c := (SELECT COUNT(1) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = TRIM(BOTH '`' FROM '`la_sv_device`') AND COLUMN_NAME = 'auto_custom_dates');
SET @s := IF(@c = 0, 'ALTER TABLE `la_sv_device` ADD COLUMN `auto_custom_dates` text COMMENT ''24h自定义日期JSON数组 Y-m-d'' AFTER `auto_schedule_mode`', 'DO 0');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;
