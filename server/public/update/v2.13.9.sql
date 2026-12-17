INSERT INTO `la_auto_task_scene_config` (`scene`, `name`, `allow_add`, `allow_platforms`, `create_time`, `update_time`)
SELECT 20, '抖音评论区获客', 1, CAST('[{"account_type":4,"status":1}]' AS JSON), UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
WHERE NOT EXISTS (SELECT 1 FROM `la_auto_task_scene_config` WHERE `scene` = 20);

CREATE TABLE IF NOT EXISTS `la_sv_dy_comment_leads_record` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL DEFAULT 0,
  `task_id` int NOT NULL DEFAULT 0 COMMENT 'sv_device_task.id',
  `scraping_id` int NOT NULL DEFAULT 0,
  `scraping_account_id` int NOT NULL DEFAULT 0,
  `device_code` varchar(64) NOT NULL DEFAULT '',
  `account` varchar(128) NOT NULL DEFAULT '',
  `dy_uid` varchar(64) NOT NULL DEFAULT '',
  `dy_id` varchar(128) NOT NULL DEFAULT '',
  `nickname` varchar(128) NOT NULL DEFAULT '',
  `bio` text,
  `ocr_text` text,
  `comment_content` varchar(500) NOT NULL DEFAULT '',
  `search_keyword` varchar(128) NOT NULL DEFAULT '',
  `filter_keyword` varchar(128) NOT NULL DEFAULT '',
  `reg_content` varchar(500) NOT NULL DEFAULT '',
  `clue_type` tinyint NOT NULL DEFAULT 0,
  `result` tinyint NOT NULL DEFAULT 0,
  `hash` varchar(64) NOT NULL DEFAULT '',
  `tokens` int NOT NULL DEFAULT 0 COMMENT '算力消耗',
  `create_time` int NOT NULL DEFAULT 0,
  `update_time` int NOT NULL DEFAULT 0,
  `delete_time` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_user_dy` (`user_id`,`dy_uid`),
  KEY `idx_task` (`task_id`),
  KEY `idx_hash` (`user_id`,`hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='抖音评论区获客记录';

CREATE TABLE IF NOT EXISTS `la_sv_dy_comment_leads_filter_history` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL DEFAULT 0 COMMENT '用户id',
  `search_keywords` json DEFAULT NULL COMMENT '视频搜索词',
  `match_keywords` json DEFAULT NULL COMMENT '评论匹配词',
  `remarks` json DEFAULT NULL COMMENT '加好友备注',
  `create_time` int DEFAULT NULL COMMENT '创建时间',
  `update_time` int DEFAULT NULL COMMENT '更新时间',
  `delete_time` int DEFAULT NULL COMMENT '删除时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='抖音评论区获客词历史';

SET @c := (SELECT COUNT(1) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = TRIM(BOTH '`' FROM '`la_sv_dy_comment_leads_record`') AND COLUMN_NAME = 'tokens');
SET @s := IF(@c = 0, 'ALTER TABLE `la_sv_dy_comment_leads_record` ADD COLUMN `tokens` int NOT NULL DEFAULT 0 COMMENT ''算力消耗'' AFTER `hash`', 'DO 0');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;

SET @c := (SELECT COUNT(1) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = TRIM(BOTH '`' FROM '`la_sv_dy_comment_leads_filter_history`') AND COLUMN_NAME = 'remarks');
SET @s := IF(@c = 0, 'ALTER TABLE `la_sv_dy_comment_leads_filter_history` ADD COLUMN `remarks` json DEFAULT NULL COMMENT ''加好友备注'' AFTER `match_keywords`', 'DO 0');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;

SET @c := (SELECT COUNT(1) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = TRIM(BOTH '`' FROM '`la_sv_add_wechat_record`') AND COLUMN_NAME = 'dy_comment_leads_task_id');
SET @s := IF(@c = 0, 'ALTER TABLE `la_sv_add_wechat_record` ADD COLUMN `dy_comment_leads_task_id` int NOT NULL DEFAULT 0 COMMENT ''抖音评论区获客任务id'', ADD INDEX `idx_dy_comment_leads_task_id` (`dy_comment_leads_task_id`)', 'DO 0');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;

-- 24h 节奏：每天跑 / 自定义日期。列已存在则跳过，可重复执行。
SET @c := (SELECT COUNT(1) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = TRIM(BOTH '`' FROM '`la_sv_device`') AND COLUMN_NAME = 'auto_schedule_mode');
SET @s := IF(@c = 0, 'ALTER TABLE `la_sv_device` ADD COLUMN `auto_schedule_mode` tinyint(1) NOT NULL DEFAULT 0 COMMENT ''24h节奏: 0每天跑 1自定义日期'' AFTER `auto_type`', 'DO 0');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;

SET @c := (SELECT COUNT(1) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = TRIM(BOTH '`' FROM '`la_sv_device`') AND COLUMN_NAME = 'auto_custom_dates');
SET @s := IF(@c = 0, 'ALTER TABLE `la_sv_device` ADD COLUMN `auto_custom_dates` text COMMENT ''24h自定义日期JSON数组 Y-m-d'' AFTER `auto_schedule_mode`', 'DO 0');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;
