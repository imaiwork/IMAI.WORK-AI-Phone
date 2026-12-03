-- 站长自定义混剪模板：样式由站长配置，用户选用后走口播成片

CREATE TABLE IF NOT EXISTS `la_custom_mix_template` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(50) NOT NULL DEFAULT '' COMMENT '模板名称',
  `status` tinyint(1) NOT NULL DEFAULT '0' COMMENT '前台状态: 0隐藏 1显示',
  `sort` int(11) NOT NULL DEFAULT '0' COMMENT '排序，越大越靠前',
  `horizontal` tinyint(1) NOT NULL DEFAULT '0' COMMENT '画幅: 0竖版 1横版',
  `resolution` varchar(16) NOT NULL DEFAULT '1080p' COMMENT '分辨率: 720p/1080p/2k/4k',
  `titles` text COMMENT '主标题文案，json数组',
  `sub_titles` text COMMENT '副标题文案，json数组，最多3条',
  `bgm` text COMMENT '背景音乐地址，json数组',
  `background_images` text COMMENT '背景图地址，json数组',
  `voice` varchar(64) NOT NULL DEFAULT '' COMMENT '口播音色，空则使用默认音色',
  `default_count` smallint(6) NOT NULL DEFAULT '1' COMMENT '默认成片条数',
  `max_duration_sec` smallint(6) NOT NULL DEFAULT '30' COMMENT '单片时长上限秒',
  `style_patch` text COMMENT '样式参数，json',
  `builder` longtext COMMENT '构建器状态，json，编辑时原样回填',
  `preview` text COMMENT '卡片预览，json',
  `create_time` int(11) DEFAULT NULL COMMENT '创建时间',
  `update_time` int(11) DEFAULT NULL COMMENT '更新时间',
  `delete_time` int(11) DEFAULT NULL COMMENT '删除时间',
  PRIMARY KEY (`id`) USING BTREE,
  KEY `idx_status_sort` (`status`,`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='自定义混剪模板';

CREATE TABLE IF NOT EXISTS `la_custom_mix_setting` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL DEFAULT '0' COMMENT '用户id',
  `template_id` int(11) NOT NULL DEFAULT '0' COMMENT '模板id',
  `name` varchar(50) NOT NULL DEFAULT '' COMMENT '任务名称',
  `pic` varchar(255) NOT NULL DEFAULT '' COMMENT '封面',
  `task_id` varchar(50) NOT NULL DEFAULT '' COMMENT '唯一任务ID',
  `result_id` varchar(255) NOT NULL DEFAULT '' COMMENT '成片任务ID',
  `status` tinyint(1) NOT NULL DEFAULT '0' COMMENT '状态: 0待处理 2生成中 3已完成 4失败 5部分完成',
  `video_count` tinyint(3) unsigned NOT NULL DEFAULT '0' COMMENT '成片条数',
  `total_duration` int(11) NOT NULL DEFAULT '0' COMMENT '预估总时长秒',
  `speech_texts` text COMMENT '口播文案，json数组',
  `materials` text COMMENT '视频素材地址，json数组',
  `input_config` mediumtext COMMENT '输入配置，json',
  `editing_config` mediumtext COMMENT '编辑配置，json',
  `output_config` text COMMENT '输出配置，json',
  `success_num` tinyint(3) unsigned NOT NULL DEFAULT '0' COMMENT '成功条数',
  `error_num` tinyint(3) unsigned NOT NULL DEFAULT '0' COMMENT '失败条数',
  `create_time` int(11) DEFAULT NULL COMMENT '创建时间',
  `update_time` int(11) DEFAULT NULL COMMENT '更新时间',
  `delete_time` int(11) DEFAULT NULL COMMENT '删除时间',
  PRIMARY KEY (`id`) USING BTREE,
  KEY `idx_user_status` (`user_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='自定义混剪任务';

CREATE TABLE IF NOT EXISTS `la_custom_mix_task` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL DEFAULT '0' COMMENT '用户id',
  `setting_id` int(11) NOT NULL DEFAULT '0' COMMENT '任务id',
  `task_id` varchar(50) NOT NULL DEFAULT '' COMMENT '唯一任务ID',
  `name` varchar(200) NOT NULL DEFAULT '' COMMENT '名称',
  `pic` varchar(255) NOT NULL DEFAULT '' COMMENT '封面',
  `status` tinyint(1) NOT NULL DEFAULT '0' COMMENT '状态: 0待处理 2失败 3成功',
  `duration` int(11) NOT NULL DEFAULT '0' COMMENT '成片时长秒',
  `msg` text COMMENT '口播文案',
  `width` varchar(10) NOT NULL DEFAULT '' COMMENT '宽',
  `height` varchar(10) NOT NULL DEFAULT '' COMMENT '高',
  `result_id` varchar(255) NOT NULL DEFAULT '' COMMENT '成片媒体id',
  `video_result_url` text COMMENT '成片地址',
  `video_token` varchar(10) NOT NULL DEFAULT '0' COMMENT '本条扣费',
  `remark` varchar(255) NOT NULL DEFAULT '' COMMENT '失败原因',
  `create_time` int(11) DEFAULT NULL COMMENT '创建时间',
  `update_time` int(11) DEFAULT NULL COMMENT '更新时间',
  `delete_time` int(11) DEFAULT NULL COMMENT '删除时间',
  PRIMARY KEY (`id`) USING BTREE,
  KEY `idx_setting` (`setting_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='自定义混剪成片';

INSERT INTO `la_model_config` (`scene`, `code`, `unit`, `name`, `score`, `description`, `status`, `create_time`, `update_time`)
SELECT 'custom_mix_video', 10703, '算力/分钟', '自定义新闻体', 20.00, '按口播成片时长计费，与分镜混剪同一口径', 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `la_model_config` WHERE `scene` = 'custom_mix_video');

INSERT INTO `la_dev_crontab` (`name`, `type`, `system`, `remark`, `command`, `params`, `status`, `expression`, `create_time`, `update_time`)
SELECT '自定义新闻体视频生成', 1, 0, '轮询成片状态并按真实时长结算', 'custom_mix_video_task', '', 1, '* * * * *', UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `la_dev_crontab` WHERE `command` = 'custom_mix_video_task' AND `delete_time` IS NULL);

UPDATE `la_model_config` SET `score` = 2.00 WHERE `scene` = 'general_ai_analyze';


INSERT INTO `la_system_menu`
  (`pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_cache`, `is_show`, `is_disable`, `create_time`, `update_time`)
SELECT p.id, 'C', '自定义新闻体模板', '', 0, 'custom_mix.template/lists', 'custom_mix_template', 'ai_application/montage/custom_mix_template/index', '', '', 0, 1, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM (
    SELECT id FROM `la_system_menu`
    WHERE (`type` = 'M' AND `name` = '口播混剪') OR `id` = 461
    ORDER BY (`name` = '口播混剪') DESC, (`id` = 461) DESC, `id` ASC
    LIMIT 1
) p
WHERE NOT EXISTS (
    SELECT 1 FROM `la_system_menu` WHERE `perms` = 'custom_mix.template/lists'
);

INSERT INTO `la_system_menu`
  (`pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_cache`, `is_show`, `is_disable`, `create_time`, `update_time`)
SELECT p.id, 'A', '保存', '', 0, 'custom_mix.template/save', '', '', '', '', 0, 1, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM (SELECT id FROM `la_system_menu` WHERE `perms` = 'custom_mix.template/lists' LIMIT 1) p
WHERE NOT EXISTS (SELECT 1 FROM `la_system_menu` WHERE `perms` = 'custom_mix.template/save');

INSERT INTO `la_system_menu`
  (`pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_cache`, `is_show`, `is_disable`, `create_time`, `update_time`)
SELECT p.id, 'A', '删除', '', 0, 'custom_mix.template/delete', '', '', '', '', 0, 1, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM (SELECT id FROM `la_system_menu` WHERE `perms` = 'custom_mix.template/lists' LIMIT 1) p
WHERE NOT EXISTS (SELECT 1 FROM `la_system_menu` WHERE `perms` = 'custom_mix.template/delete');

INSERT INTO `la_system_menu`
  (`pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_cache`, `is_show`, `is_disable`, `create_time`, `update_time`)
SELECT p.id, 'A', '上下架', '', 0, 'custom_mix.template/changeStatus', '', '', '', '', 0, 1, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM (SELECT id FROM `la_system_menu` WHERE `perms` = 'custom_mix.template/lists' LIMIT 1) p
WHERE NOT EXISTS (SELECT 1 FROM `la_system_menu` WHERE `perms` = 'custom_mix.template/changeStatus');

INSERT INTO `la_system_menu`
  (`pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_cache`, `is_show`, `is_disable`, `create_time`, `update_time`)
SELECT p.id, 'A', '排序', '', 0, 'custom_mix.template/updateSort', '', '', '', '', 0, 1, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM (SELECT id FROM `la_system_menu` WHERE `perms` = 'custom_mix.template/lists' LIMIT 1) p
WHERE NOT EXISTS (SELECT 1 FROM `la_system_menu` WHERE `perms` = 'custom_mix.template/updateSort');

-- 设备发布时是否勾选 AI 标识。0 不勾，1 勾。可重复执行。
SET @c := (SELECT COUNT(1) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = TRIM(BOTH '`' FROM '`la_sv_device`') AND COLUMN_NAME = 'is_ai_label');
SET @s := IF(@c = 0, 'ALTER TABLE `la_sv_device` ADD COLUMN `is_ai_label` tinyint(1) NOT NULL DEFAULT 0 COMMENT ''发布时标注AI标识: 0不勾选 1勾选''', 'DO 0');
PREPARE ai_label_stmt FROM @s;
EXECUTE ai_label_stmt;
DEALLOCATE PREPARE ai_label_stmt;

-- 视频驱动文案：绑定素材分组、归入文案分组。列或表已存在则跳过，可重复执行。

CREATE TABLE IF NOT EXISTS `la_ai_persona_copywriting_group` (
    `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
    `user_id` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '所属用户',
    `persona_id` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '所属人设',
    `driver_type` tinyint(1) unsigned NOT NULL DEFAULT '0' COMMENT '视频驱动子类型：1新闻体 2口播 3素材混剪',
    `name` varchar(30) NOT NULL DEFAULT '' COMMENT '分组名称',
    `sort` int(11) NOT NULL DEFAULT '0' COMMENT '排序',
    `create_time` int(11) DEFAULT NULL COMMENT '创建时间',
    `update_time` int(11) DEFAULT NULL COMMENT '更新时间',
    `delete_time` int(11) DEFAULT NULL COMMENT '删除时间',
    PRIMARY KEY (`id`),
    KEY `idx_persona` (`user_id`, `persona_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='人设视频驱动文案分组';

SET @c := (SELECT COUNT(1) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = TRIM(BOTH '`' FROM '`la_ai_persona_copywriting_library`') AND COLUMN_NAME = 'material_group_id');
SET @s := IF(@c = 0, 'ALTER TABLE `la_ai_persona_copywriting_library` ADD COLUMN `material_group_id` int(11) unsigned NOT NULL DEFAULT 0 COMMENT ''绑定的素材分组ID，0=未绑定'' AFTER `music_group_id`', 'DO 0');
PREPARE copywriting_material_group_stmt FROM @s;
EXECUTE copywriting_material_group_stmt;
DEALLOCATE PREPARE copywriting_material_group_stmt;

SET @c := (SELECT COUNT(1) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = TRIM(BOTH '`' FROM '`la_ai_persona_copywriting_library`') AND COLUMN_NAME = 'copy_group_id');
SET @s := IF(@c = 0, 'ALTER TABLE `la_ai_persona_copywriting_library` ADD COLUMN `copy_group_id` int(11) unsigned NOT NULL DEFAULT 0 COMMENT ''所属文案分组ID，0=未分组'' AFTER `material_group_id`', 'DO 0');
PREPARE copywriting_copy_group_stmt FROM @s;
EXECUTE copywriting_copy_group_stmt;
DEALLOCATE PREPARE copywriting_copy_group_stmt;

SET @c := (SELECT COUNT(1) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = TRIM(BOTH '`' FROM '`la_ai_persona_copywriting_group`') AND COLUMN_NAME = 'driver_type');
SET @s := IF(@c = 0, 'ALTER TABLE `la_ai_persona_copywriting_group` ADD COLUMN `driver_type` tinyint(1) unsigned NOT NULL DEFAULT 0 COMMENT ''视频驱动子类型：1新闻体 2口播 3素材混剪'' AFTER `persona_id`', 'DO 0');
PREPARE copywriting_group_driver_stmt FROM @s;
EXECUTE copywriting_group_driver_stmt;
DEALLOCATE PREPARE copywriting_group_driver_stmt;

SET @c := (SELECT COUNT(1) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = TRIM(BOTH '`' FROM '`la_ai_persona_copywriting_library`') AND COLUMN_NAME = 'material_group_ids');
SET @s := IF(@c = 0, 'ALTER TABLE `la_ai_persona_copywriting_library` ADD COLUMN `material_group_ids` varchar(255) NOT NULL DEFAULT '''' COMMENT ''绑定的素材分组ID，逗号分隔，空=未绑定'' AFTER `material_group_id`', 'DO 0');
PREPARE copywriting_material_group_ids_stmt FROM @s;
EXECUTE copywriting_material_group_ids_stmt;
DEALLOCATE PREPARE copywriting_material_group_ids_stmt;

-- 后台菜单：创作管理下挂「自定义新闻体」成片记录。可重复执行。
INSERT INTO `la_system_menu`
  (`pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_cache`, `is_show`, `is_disable`, `create_time`, `update_time`)
SELECT p.id, 'C', '自定义新闻体', '', 0, 'custom_mix.task/lists', 'custom_mix', 'ai_application/montage/create/custom_mix/index', '', '', 0, 1, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM (
    SELECT id FROM `la_system_menu`
    WHERE (`perms` = 'ai_application.montage/create_reocrd' OR `id` = 463)
    ORDER BY (`perms` = 'ai_application.montage/create_reocrd') DESC, (`id` = 463) DESC, `id` ASC
    LIMIT 1
) p
WHERE NOT EXISTS (
    SELECT 1 FROM `la_system_menu` WHERE `perms` = 'custom_mix.task/lists'
);

INSERT INTO `la_system_role_menu` (`role_id`, `menu_id`)
SELECT DISTINCT rm.role_id, m.id
FROM `la_system_role_menu` rm
INNER JOIN `la_system_menu` child ON child.id = rm.menu_id
INNER JOIN `la_system_menu` parent ON parent.id = child.pid
    AND (parent.perms = 'ai_application.montage/create_reocrd' OR parent.id = 463)
INNER JOIN `la_system_menu` m ON m.perms = 'custom_mix.task/lists'
WHERE NOT EXISTS (
    SELECT 1 FROM `la_system_role_menu` x WHERE x.role_id = rm.role_id AND x.menu_id = m.id
);

UPDATE `la_system_menu` SET `name` = '自定义新闻体' WHERE `perms` = 'custom_mix.task/lists';
UPDATE `la_system_menu` SET `name` = '自定义新闻体模板' WHERE `perms` = 'custom_mix.template/lists';
UPDATE `la_model_config` SET `name` = '自定义新闻体' WHERE `scene` = 'custom_mix_video';
UPDATE `la_dev_crontab` SET `name` = '自定义新闻体视频生成' WHERE `command` = 'custom_mix_video_task' AND `delete_time` IS NULL;
