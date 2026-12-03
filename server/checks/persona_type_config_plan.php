<?php
/**
 * 视频剪辑分类型配置（type_config）回归脚本（纯本地，不连库）。
 * 运行：php checks/persona_type_config_plan.php
 *
 * 覆盖：
 * - A. 结构归一：补全 1/3/4、裁剪枚举/越界、音量保留 1 位小数
 * - B. 老数据条数分配：5 条三类型 → 2/2/1，6 条两类型 → 3/3，2 条三类型 → 1/1/0
 * - C. 云端交错计划：不扎堆、条数为 0 的类型不出片
 * - D. 老数据音乐继承顶层值；显式配置按类型取
 * - E. PersonaTypePlanService 出片总量与计划
 * - F. 手机模式不读类型条数（条数由发布时段决定）
 */
require __DIR__ . '/../vendor/autoload.php';

use app\common\model\aiPersona\AiPersonaSynthesisConfig;
use app\common\service\aiPersona\PersonaTypePlanService;
use app\api\logic\videoSynthesis\CopywritingImitationLogic;

$app = new \think\App();
$app->initialize();

$failed = 0;
$passed = 0;
$check = static function (bool $ok, string $msg) use (&$failed, &$passed): void {
    if ($ok) {
        $passed++;
        echo "PASS {$msg}\n";
        return;
    }
    $failed++;
    echo "FAIL {$msg}\n";
};

// —— A. 结构归一 —— //
$raw = [
    '1' => ['video_count' => 3, 'music_source' => 1, 'music_group_id' => 5, 'system_music_id' => ' 12 ', 'music_volume' => 0.35],
    '3' => ['video_count' => 99, 'music_source' => 9, 'music_group_id' => -3, 'system_music_id' => '77', 'music_volume' => 1.6],
    '4' => ['video_count' => -1, 'music_source' => 3, 'music_group_id' => 6, 'system_music_id' => '88', 'music_volume' => 0.6],
    '2' => ['video_count' => 5],
];
$normalized = AiPersonaSynthesisConfig::normalizeTypeConfig($raw);
$check(array_keys($normalized) === [1, 3, 4], 'A1 三个类型 key 恒存在且顺序固定');
$check($normalized[1]['video_count'] === 3, 'A2 合法条数保留');
$check($normalized[1]['system_music_id'] === '12', 'A3 指定曲目去空格');
$check(abs($normalized[1]['music_volume'] - 0.4) < 0.0001, 'A4 音量保留 1 位小数（0.35→0.4）');
$check($normalized[3]['video_count'] === 0, 'A5 条数越界（99）按 0');
$check($normalized[3]['music_source'] === AiPersonaSynthesisConfig::MUSIC_SOURCE_SYSTEM, 'A6 非法来源回落系统音乐库');
$check($normalized[3]['music_group_id'] === 0, 'A7 负数分组回落 0');
$personaSource = AiPersonaSynthesisConfig::normalizeTypeConfig([
    '1' => ['music_source' => 2, 'music_group_id' => 6, 'system_music_id' => '88'],
]);
$check($personaSource[1]['music_group_id'] === 0 && $personaSource[1]['system_music_id'] === '', 'A8 非系统来源清空分组与指定曲目');
$check($normalized[4]['music_source'] === AiPersonaSynthesisConfig::MUSIC_SOURCE_NONE, 'A9 来源=不使用保留');
$check($normalized[4]['system_music_id'] === '', 'A10 不使用背景音乐时清空指定曲目');
$check(abs($normalized[4]['music_volume'] - 0.6) < 0.0001, 'A11 音量 0.6 保留');
$check($normalized[3]['music_volume'] === AiPersonaSynthesisConfig::MUSIC_VOLUME_DEFAULT, 'A12 音量越界回落默认');
$check(!isset($normalized[2]), 'A13 未知类型被丢弃');

$empty = AiPersonaSynthesisConfig::normalizeTypeConfig(null);
$check($empty[1]['video_count'] === 0 && $empty[1]['music_source'] === AiPersonaSynthesisConfig::MUSIC_SOURCE_SYSTEM, 'A14 空输入补全默认值');
$stringJson = AiPersonaSynthesisConfig::normalizeTypeConfig('{"1":{"video_count":2}}');
$check($stringJson[1]['video_count'] === 2, 'A15 JSON 字符串输入可解析');

// 三类合计不得超过每日上限 20：溢出部分按 1/3/4 顺序截断
$overflow = AiPersonaSynthesisConfig::normalizeTypeConfig([
    '1' => ['video_count' => 20],
    '3' => ['video_count' => 20],
    '4' => ['video_count' => 20],
]);
$check(
    ($overflow[1]['video_count'] + $overflow[3]['video_count'] + $overflow[4]['video_count']) === 20
        && $overflow[1]['video_count'] === 20,
    'A16 三类合计截断到 20（口播先占满，其余归零）'
);
$partial = AiPersonaSynthesisConfig::normalizeTypeConfig([
    '1' => ['video_count' => 10],
    '3' => ['video_count' => 10],
    '4' => ['video_count' => 10],
]);
$check(
    $partial[1]['video_count'] === 10 && $partial[3]['video_count'] === 10 && $partial[4]['video_count'] === 0,
    'A17 10/10/10 截断为 10/10/0（末位让出）'
);

// —— B. 老数据条数分配（2/2/1 口径）—— //
$check(
    AiPersonaSynthesisConfig::splitLegacyVideoCount(5, [1, 4, 3]) === [1 => 2, 3 => 1, 4 => 2],
    'B1 5 条 + 三类型按顺序 → 2/2/1（1:2, 4:2, 3:1）'
);
$check(
    AiPersonaSynthesisConfig::splitLegacyVideoCount(6, [1, 4]) === [1 => 3, 3 => 0, 4 => 3],
    'B2 6 条 + 两类型 → 3/3，未启用类型 0'
);
$check(
    AiPersonaSynthesisConfig::splitLegacyVideoCount(5, [1, 4]) === [1 => 3, 3 => 0, 4 => 2],
    'B3 5 条 + 两类型 → 3/2'
);
$check(
    AiPersonaSynthesisConfig::splitLegacyVideoCount(2, [1, 4, 3]) === [1 => 1, 3 => 0, 4 => 1],
    'B4 2 条 + 三类型 → 1/1/0（末位不出片）'
);
$check(
    AiPersonaSynthesisConfig::splitLegacyVideoCount(0, [1, 4, 3]) === [1 => 0, 3 => 0, 4 => 0],
    'B5 0 条全部为 0'
);
$check(
    AiPersonaSynthesisConfig::splitLegacyVideoCount(5, []) === [1 => 0, 3 => 0, 4 => 0],
    'B6 无启用类型全部为 0'
);

$legacyConfig = [
    'daily_video_count' => 5,
    'generation_types' => [1, 4, 3],
    'music_source' => 1,
    'system_music_id' => '',
    'music_volume' => 0.3,
];
$check(
    AiPersonaSynthesisConfig::resolveCloudTypeCounts($legacyConfig) === [1 => 2, 3 => 1, 4 => 2],
    'B7 老数据（无 type_config）按 daily_video_count 均分'
);
$check(
    AiPersonaSynthesisConfig::resolveCloudTypeCount($legacyConfig, 4) === 2,
    'B8 单类型条数取分配结果'
);

$explicitConfig = [
    'daily_video_count' => 9,
    'generation_types' => [1, 4, 3],
    'type_config' => [
        '1' => ['video_count' => 3],
        '3' => ['video_count' => 3],
        '4' => ['video_count' => 0],
    ],
];
$check(
    AiPersonaSynthesisConfig::resolveCloudTypeCounts($explicitConfig) === [1 => 3, 3 => 3, 4 => 0],
    'B9 显式 type_config 优先于 daily_video_count'
);

// —— C. 云端交错计划 —— //
$plan = AiPersonaSynthesisConfig::buildCloudTypePlan(
    [1 => 2, 4 => 2, 3 => 1],
    [1, 4, 3]
);
$check($plan === [1, 4, 3, 1, 4], 'C1 老数据 2/2/1 交错计划 = [1,4,3,1,4]');

$plan33 = AiPersonaSynthesisConfig::buildCloudTypePlan([1 => 3, 4 => 3], [1, 4, 3]);
$check($plan33 === [1, 4, 1, 4, 1, 4], 'C2 3/3 交错不扎堆');

$planZero = AiPersonaSynthesisConfig::buildCloudTypePlan([1 => 0, 3 => 2, 4 => 0], [1, 4, 3]);
$check($planZero === [3, 3], 'C3 条数为 0 的类型不出片');

$planOrder = AiPersonaSynthesisConfig::buildCloudTypePlan([1 => 1, 3 => 1], [3, 1]);
$check($planOrder === [3, 1], 'C4 遵循 generation_types 的轮转顺序');

$planOrphan = AiPersonaSynthesisConfig::buildCloudTypePlan([4 => 1], [1]);
$check($planOrphan === [4], 'C5 配了条数但没列进 generation_types 仍会出片');

// —— D. 按类型音乐与老数据继承 —— //
$legacyMusic = AiPersonaSynthesisConfig::resolveTypeMusic($legacyConfig, 3);
$check(
    $legacyMusic['source'] === 1 && abs($legacyMusic['volume'] - 0.3) < 0.0001 && $legacyMusic['pinned_id'] === '',
    'D1 老数据三类音乐继承顶层来源与音量'
);

$typedMusicConfig = [
    'generation_types' => [1, 4, 3],
    'music_source' => 2,
    'system_music_id' => '99',
    'music_volume' => 0.5,
    'type_config' => [
        '1' => ['video_count' => 1, 'music_source' => 1, 'music_group_id' => 5, 'system_music_id' => '12', 'music_volume' => 0.3],
        '3' => ['video_count' => 1, 'music_source' => 1, 'music_group_id' => 6, 'system_music_id' => '', 'music_volume' => 0.1],
    ],
];
$music1 = AiPersonaSynthesisConfig::resolveTypeMusic($typedMusicConfig, 1);
$check($music1['source'] === 1 && $music1['group_id'] === 5 && $music1['pinned_id'] === '12', 'D2 口播类型用自己的分组与指定曲目');
$music3 = AiPersonaSynthesisConfig::resolveTypeMusic($typedMusicConfig, 3);
$check($music3['group_id'] === 6 && abs($music3['volume'] - 0.1) < 0.0001, 'D3 素材混剪用自己的分组与音量');
$music4 = AiPersonaSynthesisConfig::resolveTypeMusic($typedMusicConfig, 4);
$check($music4['source'] === 2 && abs($music4['volume'] - 0.5) < 0.0001, 'D4 未配置的类型回落顶层来源/音量');
$noneMusic = AiPersonaSynthesisConfig::resolveTypeMusic(
    ['type_config' => ['4' => ['music_source' => 3, 'system_music_id' => '5', 'music_group_id' => 2]]],
    4
);
$check($noneMusic['source'] === 3 && $noneMusic['pinned_id'] === '' && $noneMusic['group_id'] === 0, 'D5 不使用背景音乐时清空曲目与分组');

// —— E. PersonaTypePlanService —— //
$cloudConfig = [
    'run_mode' => 2,
    'daily_video_count' => 0,
    'generation_types' => [1, 4, 3],
    'type_config' => [
        '1' => ['video_count' => 3],
        '3' => ['video_count' => 2],
        '4' => ['video_count' => 0],
    ],
];
$check(PersonaTypePlanService::resolveCloudTargetCount($cloudConfig) === 5, 'E1 云端出片总量 = 三类条数之和');
$check(PersonaTypePlanService::buildCloudPlan($cloudConfig) === [1, 3, 1, 3, 1], 'E2 云端计划交错铺满且不含 0 条类型');
$check(PersonaTypePlanService::sliceCloudPlan($cloudConfig, 0, 2) === [1, 3], 'E3 计划游标从头取');
$check(PersonaTypePlanService::sliceCloudPlan($cloudConfig, 4, 3) === [1], 'E4 计划游标越界只取剩余部分');
$check(PersonaTypePlanService::resolveCloudTypeCount($cloudConfig, 3) === 2, 'E5 单类型条数可查');

$legacyTarget = PersonaTypePlanService::resolveCloudTargetCount($legacyConfig);
$check($legacyTarget === 5, 'E6 老数据出片总量 = daily_video_count');
$check(PersonaTypePlanService::buildCloudPlan($legacyConfig) === [1, 4, 3, 1, 4], 'E7 老数据计划按 2/2/1 交错');

$emptyTarget = PersonaTypePlanService::resolveCloudTargetCount(['daily_video_count' => 0, 'generation_types' => [1]]);
$check($emptyTarget === AiPersonaSynthesisConfig::DAILY_VIDEO_COUNT_CLOUD_DEFAULT, 'E8 全空兜底 1 条');

// —— F. 手机模式不读类型条数 —— //
// 手机模式的条数来自发布时段，这里只验证「模型层不提供手机模式条数入口」：
// resolveCloudTypeCounts 只是数据映射，是否消费由调用方（CopywritingAiGenerationLogic）决定。
$phoneConfig = ['generation_types' => [1, 3], 'type_config' => ['1' => ['video_count' => 9], '3' => ['video_count' => 9]]];
$check(
    !method_exists(AiPersonaSynthesisConfig::class, 'resolvePhoneTypeCounts'),
    'F1 手机模式没有类型条数入口（条数只由发布时段决定）'
);
$check(
    AiPersonaSynthesisConfig::resolveGenerationOrder($phoneConfig) === [1, 3],
    'F2 手机模式仍以 generation_types 作为轮转顺序'
);

// —— G. 非系统音乐来源回写顶层字段 —— //
$top = AiPersonaSynthesisConfig::resolveTypeMusic(
    ['type_config' => ['1' => ['music_source' => 2, 'music_group_id' => 4, 'system_music_id' => '7', 'music_volume' => 0.7]]],
    1
);
$check($top['source'] === 2 && $top['group_id'] === 0 && $top['pinned_id'] === '', 'G1 人设音乐库不保留系统分组/曲目');

// —— H. 口播语速按类型独立 —— //
$rateRaw = AiPersonaSynthesisConfig::normalizeTypeConfig([
    '1' => ['speech_rate' => 1.5],
    '3' => ['speech_rate' => '0.9'],
    '4' => ['speech_rate' => 9],
]);
$check(abs($rateRaw[1]['speech_rate'] - 1.5) < 0.0001, 'H1 类型自己的语速保留（1.5）');
$check(abs($rateRaw[3]['speech_rate'] - 0.9) < 0.0001, 'H2 字符串语速可解析（0.9）');
$check($rateRaw[4]['speech_rate'] === AiPersonaSynthesisConfig::SPEECH_RATE_DEFAULT, 'H3 语速越界回落默认值（与顶层同口径）');
$check(
    $rateRaw[1]['speech_rate'] !== $rateRaw[3]['speech_rate'],
    'H4 三个类型的语速互不影响（改一类不会带着另外两类变）'
);
$rateEmpty = AiPersonaSynthesisConfig::normalizeTypeConfig(null);
$check($rateEmpty[1]['speech_rate'] === AiPersonaSynthesisConfig::SPEECH_RATE_DEFAULT, 'H5 缺省语速回落默认值');

$rateConfig = [
    'speech_rate' => 1.2,
    'type_config' => [
        '1' => ['speech_rate' => 1.8],
        '4' => ['speech_rate' => 0.6],
    ],
];
$check(abs(AiPersonaSynthesisConfig::resolveTypeSpeechRate($rateConfig, 1) - 1.8) < 0.0001, 'H6 口播取自己的语速');
$check(abs(AiPersonaSynthesisConfig::resolveTypeSpeechRate($rateConfig, 4) - 0.6) < 0.0001, 'H7 新闻体取自己的语速');
$check(abs(AiPersonaSynthesisConfig::resolveTypeSpeechRate($rateConfig, 3) - 1.2) < 0.0001, 'H8 未配置的类型回落顶层 speech_rate');
$check(
    abs(AiPersonaSynthesisConfig::resolveTypeSpeechRate(['speech_rate' => 0.8], 4) - 0.8) < 0.0001,
    'H9 老数据（无 type_config）三类都继承顶层语速，行为不变'
);
$check(
    AiPersonaSynthesisConfig::resolveTypeSpeechRate([], 1) === AiPersonaSynthesisConfig::SPEECH_RATE_DEFAULT,
    'H10 全空回落默认语速'
);

// —— I. 新闻体一镜到底 —— //
$shotRaw = AiPersonaSynthesisConfig::normalizeTypeConfig([
    '1' => ['single_shot' => 1],
    '3' => ['single_shot' => 1],
    '4' => ['single_shot' => 1],
]);
$check($shotRaw[4]['single_shot'] === 1, 'I1 新闻体开启一镜到底保留为 1');
$check($shotRaw[1]['single_shot'] === 0 && $shotRaw[3]['single_shot'] === 0, 'I2 非新闻体类型恒 0');
$shotTruthy = AiPersonaSynthesisConfig::normalizeTypeConfig(['4' => ['single_shot' => true]]);
$check($shotTruthy[4]['single_shot'] === 1, 'I3 布尔 true 归一为 1');
$shotInvalid = AiPersonaSynthesisConfig::normalizeTypeConfig(['4' => ['single_shot' => 2]]);
$check($shotInvalid[4]['single_shot'] === 0, 'I4 非法值（2）按关闭');

$shotOffConfig = ['type_config' => ['4' => ['video_count' => 1]]];
$check(
    AiPersonaSynthesisConfig::resolveTypeSingleShot($shotOffConfig, 4) === false,
    'I5 老数据缺键 = 关闭，行为不变'
);
$shotOnConfig = ['type_config' => ['4' => ['single_shot' => 1], '3' => ['single_shot' => 1]]];
$check(AiPersonaSynthesisConfig::resolveTypeSingleShot($shotOnConfig, 4) === true, 'I6 新闻体显式开启为 true');
$check(AiPersonaSynthesisConfig::resolveTypeSingleShot($shotOnConfig, 3) === false, 'I7 素材混剪不支持一镜到底');
$check(
    AiPersonaSynthesisConfig::resolveTypeSingleShot(['type_config' => '{"4":{"single_shot":1}}'], 4) === true,
    'I8 JSON 字符串形式可解析'
);

$shotVideos = [
    ['id' => 1, 'duration' => 12],
    ['id' => 2, 'duration' => 40],
    ['id' => 3, 'duration' => 8],
];
$pickedLongEnough = CopywritingImitationLogic::pickSingleShotVideo($shotVideos, 20);
$check((int)$pickedLongEnough['id'] === 2, 'I9 优先取时长 >= 设定时长的视频');
$pickedLongest = CopywritingImitationLogic::pickSingleShotVideo($shotVideos, 120);
$check((int)$pickedLongest['id'] === 2, 'I10 都不够设定时长时取最长的一条');
$pickedOnlyImages = CopywritingImitationLogic::pickSingleShotVideo([], 30);
$check($pickedOnlyImages === [], 'I11 没有视频候选返回空');
$pickedFiltered = CopywritingImitationLogic::pickSingleShotVideo([
    ['id' => 4, 'duration' => 0],
    ['id' => 5, 'duration' => 120],
    ['id' => 6, 'duration' => 30],
], 60);
$check((int)$pickedFiltered['id'] === 6, 'I12 过滤 0 秒与超过 59 秒的素材');
$pickedTie = CopywritingImitationLogic::pickSingleShotVideo([
    ['id' => 7, 'duration' => 15],
    ['id' => 8, 'duration' => 15],
], 60);
$check(in_array((int)$pickedTie['id'], [7, 8], true), 'I13 同时长随机取一条');

// 一镜到底下每条视频只用一次：已用过的素材不再参与抽取
$pickedUnused = CopywritingImitationLogic::pickSingleShotVideo($shotVideos, 20, [1, 3]);
$check((int)$pickedUnused['id'] === 2, 'I14 跳过已用素材，只在没用过的候选里取');
$pickedExhausted = CopywritingImitationLogic::pickSingleShotVideo($shotVideos, 20, [1, 2, 3]);
$check($pickedExhausted === [], 'I15 候选全部用过返回空（由调用方落失败任务）');
$check(
    count(CopywritingImitationLogic::singleShotCandidates($shotVideos, ['3'])) === 2,
    'I16 字符串 ID 也能排除（详情缓存回显的 id 不一定是整型）'
);
$pickedFallback = CopywritingImitationLogic::pickSingleShotVideo($shotVideos, 120, [2]);
$check((int)$pickedFallback['id'] === 1, 'I17 最长的被排除后，退到剩余候选里最长的一条');
$check(
    count(CopywritingImitationLogic::singleShotCandidates($shotVideos, [999])) === 3,
    'I18 排除列表里的无关 ID 不影响候选'
);

// —— J. 文案导入绑定音乐分组：人设配置优先，其次文案绑定 —— //
$systemMusic = ['source' => AiPersonaSynthesisConfig::MUSIC_SOURCE_SYSTEM, 'group_id' => 0];
$check(
    CopywritingImitationLogic::resolveEffectiveMusicGroupId($systemMusic, 5) === 5,
    'J1 人设没选分组时用文案绑定的分组'
);
$systemWithGroup = ['source' => AiPersonaSynthesisConfig::MUSIC_SOURCE_SYSTEM, 'group_id' => 7];
$check(
    CopywritingImitationLogic::resolveEffectiveMusicGroupId($systemWithGroup, 5) === 7,
    'J2 人设选了分组时以人设分组为准'
);
$check(
    CopywritingImitationLogic::resolveEffectiveMusicGroupId($systemMusic, 0) === 0,
    'J3 两边都没绑定回落全库随机'
);
$personaMusic = ['source' => AiPersonaSynthesisConfig::MUSIC_SOURCE_PERSONA, 'group_id' => 0];
$check(
    CopywritingImitationLogic::resolveEffectiveMusicGroupId($personaMusic, 5) === 0,
    'J4 人设音乐库来源忽略文案绑定分组'
);
$noneMusicSource = ['source' => AiPersonaSynthesisConfig::MUSIC_SOURCE_NONE, 'group_id' => 0];
$check(
    CopywritingImitationLogic::resolveEffectiveMusicGroupId($noneMusicSource, 5) === 0,
    'J5 不使用背景音乐时忽略文案绑定分组'
);
$check(
    CopywritingImitationLogic::resolveEffectiveMusicGroupId($systemMusic, -3) === 0,
    'J6 负数分组钳到 0'
);

// —— K. 指定素材分组 —— //
$groupRaw = AiPersonaSynthesisConfig::normalizeTypeConfig([
    '1' => ['material_group_enabled' => 1, 'material_group_ids' => ['3', 3, 5, 0, -1, 'x', true]],
    '3' => ['material_group_enabled' => true, 'material_group_ids' => '[7,8]'],
    '4' => ['material_group_enabled' => 2, 'material_group_ids' => [9]],
]);
$check($groupRaw[1]['material_group_enabled'] === 1, 'K1 显式开启归一为 1');
$check($groupRaw[1]['material_group_ids'] === [3, 5], 'K2 分组 ID 去重、去非正整数与非数字字符串');
$check($groupRaw[3]['material_group_enabled'] === 1 && $groupRaw[3]['material_group_ids'] === [7, 8], 'K3 布尔开启与 JSON 字符串分组可解析');
$check($groupRaw[4]['material_group_enabled'] === 0, 'K4 非法开关值（2）按关闭');
$defaultGroup = AiPersonaSynthesisConfig::normalizeTypeConfig(null);
$check(
    $defaultGroup[1]['material_group_enabled'] === 0 && $defaultGroup[1]['material_group_ids'] === [],
    'K5 老数据缺键 = 关闭且无分组，行为不变'
);
$groupOnConfig = ['type_config' => [
    '1' => ['material_group_enabled' => 1, 'material_group_ids' => [2, 4]],
    '3' => ['material_group_enabled' => 0, 'material_group_ids' => [6]],
]];
$check(AiPersonaSynthesisConfig::resolveTypeMaterialGroupEnabled($groupOnConfig, 1) === true, 'K6 显式开启返回 true');
$check(AiPersonaSynthesisConfig::resolveTypeMaterialGroupIds($groupOnConfig, 1) === [2, 4], 'K7 开启时返回所选分组');
$check(AiPersonaSynthesisConfig::resolveTypeMaterialGroupEnabled($groupOnConfig, 3) === false, 'K8 关闭时开关为 false');
$check(AiPersonaSynthesisConfig::resolveTypeMaterialGroupIds($groupOnConfig, 3) === [], 'K9 关闭时即使有历史 ID 也不生效');
$check(
    AiPersonaSynthesisConfig::resolveTypeMaterialGroupIdsForDisplay($groupOnConfig, 3) === [6],
    'K9b 关闭时回显仍带出历史 ID，方便再次开启'
);
$check(
    AiPersonaSynthesisConfig::resolveTypeMaterialGroupEnabled(['type_config' => ['4' => ['material_group_enabled' => 1]]], 4) === true,
    'K10 新闻体同样支持按类型指定分组'
);
$check(
    AiPersonaSynthesisConfig::resolveTypeMaterialGroupIds(['type_config' => ['4' => ['material_group_enabled' => 1]]], 4) === [],
    'K11 开启但未选分组返回空数组（保存入口应拦截）'
);

// 出片取素材：只保留所选分组的自有素材，广场与无分组素材一并剔除
$filterMaterials = new \ReflectionMethod(CopywritingImitationLogic::class, 'filterGroupedMaterialsByMaterialGroups');
$filterMaterials->setAccessible(true);
$filteredGrouped = $filterMaterials->invoke(null, [
    'videos' => [
        ['id' => 1, 'group_id' => 2],
        ['id' => 2, 'group_id' => 5],
        ['id' => 3, 'group_id' => 0],
        ['id' => 4, 'group_id' => 2, 'source' => 'square'],
    ],
    'images' => [
        ['id' => 5, 'group_id' => 5],
        ['id' => 6, 'group_id' => 7],
        ['id' => 7, 'source' => 'square'],
    ],
], [2, 5]);
$check(array_column($filteredGrouped['videos'], 'id') === [1, 2], 'K12 只保留命中分组的自有视频');
$check(array_column($filteredGrouped['images'], 'id') === [5], 'K13 只保留命中分组的自有图片');
$check(
    !in_array(4, array_column($filteredGrouped['videos'], 'id'), true)
        && !in_array(7, array_column($filteredGrouped['images'], 'id'), true),
    'K14 广场素材即使带分组 ID 也不参与（无本站分组概念）'
);
$check(
    !in_array(3, array_column($filteredGrouped['videos'], 'id'), true)
        && !in_array(6, array_column($filteredGrouped['images'], 'id'), true),
    'K15 未分组或未选中的素材被剔除'
);

// —— L. 一镜到底两条链路共用一份选片结果（有手机模式曾经完全不读开关） —— //
// 有手机模式（DeviceLogic 社媒 / VideoSynthesis 朋友圈）与云手机共用 resolveSingleShotNewsPick()，
// 这里锁定三点：只出 1 条视频、成片时长按素材实际时长、选不到时给出可读原因。
$singleshotPersonaId = 0; // 0 = 不查使用记录，纯函数口径
$pickPool = [
    ['id' => 21, 'duration' => 15, 'file_url' => '/uploads/a.mp4'],
    ['id' => 22, 'duration' => 17, 'file_url' => '/uploads/b.mp4'],
    ['id' => 23, 'duration' => 21, 'file_url' => '/uploads/c.mp4'],
    ['id' => 24, 'duration' => 34, 'file_url' => '/uploads/d.mp4'],
];
$pick15 = CopywritingImitationLogic::resolveSingleShotNewsPick($pickPool, 15, $singleshotPersonaId);
$check(
    in_array((int)$pick15['picked']['id'], [21, 22, 23, 24], true),
    'L1 设定 15 秒时在「时长 >= 15」的候选里随机取一条'
);
$check(
    $pick15['duration'] === 15,
    'L2 素材比设定时长长时按设定时长截取（min(设定, 素材)，与云手机口径一致）'
);
$check($pick15['total'] === 4 && $pick15['available'] === 4 && $pick15['used'] === 0, 'L3 候选统计口径');

$pickShort = CopywritingImitationLogic::resolveSingleShotNewsPick([
    ['id' => 31, 'duration' => 2],
    ['id' => 32, 'duration' => 3],
    ['id' => 33, 'duration' => 8],
], 15, $singleshotPersonaId);
$check((int)$pickShort['picked']['id'] === 33, 'L4 都不够设定时长时取最长的一条');
$check($pickShort['duration'] === 8, 'L5 成片按较短素材实际时长出短片');

$pickNone = CopywritingImitationLogic::resolveSingleShotNewsPick([
    ['id' => 41, 'duration' => 0],
    ['id' => 42, 'duration' => 120],
], 15, $singleshotPersonaId);
$check($pickNone['picked'] === [] && $pickNone['duration'] === 0, 'L6 没有合规视频（0 秒 / 超 59 秒）时返回空');
$check(
    CopywritingImitationLogic::singleShotFailureRemark(0) === '新闻体已开启一镜到底，但人设下没有可用视频素材（需 1 条 59 秒以内的视频），请补充视频或关闭一镜到底',
    'L7 无候选的失败文案'
);
$check(
    str_contains(CopywritingImitationLogic::singleShotFailureRemark(3), '可用视频素材已用完（3 条候选视频都已被自动任务使用过'),
    'L8 候选都用过的失败文案带条数'
);

// 候选池合并：自有素材与广场素材同一文件只留一份（否则同一条视频被重复抽取）
$mergedPool = CopywritingImitationLogic::mergeSingleShotVideos(
    [['id' => 51, 'duration' => 20, 'file_url' => '/uploads/same.mp4']],
    [
        ['id' => 91, 'duration' => 20, 'file_url' => '/uploads/same.mp4'],
        ['id' => 92, 'duration' => 25, 'file_url' => '/uploads/other.mp4'],
    ]
);
$check(count($mergedPool) === 2, 'L9 同一文件地址的广场素材与自有素材合并去重');
$check(array_column($mergedPool, 'id') === [51, 92], 'L10 去重保留自有素材那条');

// 开关本身：非新闻体类型即使开了也不生效（防止 devicelogic 里按 shanjian_type 漏判）
$check(
    AiPersonaSynthesisConfig::resolveTypeSingleShot(['type_config' => ['3' => ['single_shot' => 1]]], 3) === false,
    'L11 素材混剪不受一镜到底影响'
);

// 链路接入锁：有手机模式的两条旧链路（社媒 / 朋友圈）必须走同一套选片逻辑，
// 防止以后重构又把「素材自己选」加回来导致开关再次不生效。
$socialSrc = (string)file_get_contents(__DIR__ . '/../app/api/logic/device/DeviceLogic.php');
$check(
    str_contains($socialSrc, 'resolveSingleShotNewsPick'),
    'L12 有手机社媒链路（DeviceLogic）接入一镜到底选片'
);
$check(
    str_contains($socialSrc, "resolveTypeSingleShot(\$config"),
    'L13 社媒链路按配置读取 single_shot 开关'
);
$momentsSrc = (string)file_get_contents(__DIR__ . '/../app/api/logic/aiPersona/VideoSynthesis.php');
$check(
    str_contains($momentsSrc, 'resolveSingleShotNewsPick'),
    'L14 有手机朋友圈链路（VideoSynthesis）接入一镜到底选片'
);

// —— M. 指定素材分组在有手机链路同样生效 —— //
$groupPool = [
    'videos' => [
        ['id' => 61, 'group_id' => 2, 'duration' => 20],
        ['id' => 62, 'group_id' => 5, 'duration' => 30],
        ['id' => 63, 'group_id' => 0, 'duration' => 25],
        ['id' => 64, 'group_id' => 2, 'duration' => 18, 'source' => 'square'],
    ],
    'images' => [
        ['id' => 71, 'group_id' => 2],
        ['id' => 72, 'group_id' => 7],
    ],
];
$groupOff = CopywritingImitationLogic::applyTypeMaterialGroups(
    $groupPool,
    ['type_config' => ['4' => ['material_group_enabled' => 0, 'material_group_ids' => [2]]]],
    4
);
$check($groupOff['active'] === false && count($groupOff['grouped']['videos']) === 4, 'M1 未开启指定素材分组：素材池原样返回');

$groupOn = CopywritingImitationLogic::applyTypeMaterialGroups(
    $groupPool,
    ['type_config' => ['4' => ['material_group_enabled' => 1, 'material_group_ids' => [2]]]],
    4
);
$check($groupOn['active'] === true && $groupOn['group_ids'] === [2], 'M2 开启：返回生效分组 ID');
$check(array_column($groupOn['grouped']['videos'], 'id') === [61], 'M3 只保留所选分组的自有视频');
$check(!in_array(64, array_column($groupOn['grouped']['videos'], 'id'), true), 'M4 广场素材即使带分组 ID 也不参与');
$check(array_column($groupOn['grouped']['images'], 'id') === [71], 'M5 图片同理只保留所选分组');

$groupEmpty = CopywritingImitationLogic::applyTypeMaterialGroups(
    ['videos' => [], 'images' => []],
    ['type_config' => ['4' => ['material_group_enabled' => 1, 'material_group_ids' => [2]]]],
    4
);
$check(
    $groupEmpty['active'] === true && $groupEmpty['grouped']['videos'] === [] && $groupEmpty['grouped']['images'] === [],
    'M6 分组下空素材：active=true 且池子为空（调用方据此落失败任务）'
);
$check(
    CopywritingImitationLogic::MATERIAL_GROUP_EMPTY_REMARK === '所选素材分组下没有可用素材，请补充素材或关闭指定素材分组',
    'M7 空分组失败文案（云手机抛异常与有手机落任务共用同一句）'
);
$check(
    str_contains($socialSrc, 'applyTypeMaterialGroups') && str_contains($momentsSrc, 'applyTypeMaterialGroups'),
    'M8 社媒与朋友圈链路都接入指定素材分组裁剪'
);

$copyGroupDefault = AiPersonaSynthesisConfig::normalizeTypeConfig(null);
$check(
    $copyGroupDefault[1]['copywriting_group_id'] === 0 && $copyGroupDefault[1]['copywriting_group_enabled'] === 0,
    'N1 老配置缺文案分组时为关闭'
);
$copyGroupSet = AiPersonaSynthesisConfig::normalizeTypeConfig([
    '4' => ['copywriting_group_id' => '6'],
    '1' => ['copywriting_group_id' => -2],
]);
$check($copyGroupSet[4]['copywriting_group_id'] === 6, 'N2 文案分组 ID 按整数保留');
$check($copyGroupSet[1]['copywriting_group_id'] === 0, 'N3 负数文案分组回落 0');
$check(
    AiPersonaSynthesisConfig::resolveTypeCopywritingGroupId(['type_config' => ['3' => ['copywriting_group_id' => 8]]], 3) === 8,
    'N4 读取指定文案分组'
);
$check(
    CopywritingImitationLogic::preferCopyMaterialGroup([2, 5], [9]) === [2, 5],
    'N5 类型已指定素材分组时以类型为准，不用文案绑定'
);
$check(
    CopywritingImitationLogic::preferCopyMaterialGroup([], [9, 10]) === [9, 10],
    'N6 类型未指定时使用文案绑定的全部分组'
);
$check(
    CopywritingImitationLogic::preferCopyMaterialGroup([], [0, -1]) === [],
    'N7 文案绑定里的无效分组会被丢掉'
);
$check(
    CopywritingImitationLogic::preferCopyMaterialGroup([], []) === [],
    'N8 文案未绑定且类型未指定时不裁剪'
);
$copyGroupOff = AiPersonaSynthesisConfig::normalizeTypeConfig([
    '1' => ['copywriting_group_enabled' => 0, 'copywriting_group_id' => 4],
]);
$check($copyGroupOff[1]['copywriting_group_id'] === 4 && $copyGroupOff[1]['copywriting_group_enabled'] === 0, 'N10 关闭开关仍记住分组');
$check(
    AiPersonaSynthesisConfig::resolveTypeCopywritingGroupId(['type_config' => $copyGroupOff], 1) === 0,
    'N11 关闭开关时出片不用该分组'
);
$check(
    AiPersonaSynthesisConfig::resolveTypeCopywritingGroupIds(['type_config' => $copyGroupOff], 1) === [],
    'N12 关闭开关时出片范围为空，等于该类型全部文案'
);
$copyGroupMulti = AiPersonaSynthesisConfig::normalizeTypeConfig([
    '4' => ['copywriting_group_enabled' => 1, 'copywriting_group_ids' => [6, '9', 6, 0, -1]],
]);
$check($copyGroupMulti[4]['copywriting_group_ids'] === [6, 9], 'N13 多个文案分组去重并丢掉无效 ID');
$check($copyGroupMulti[4]['copywriting_group_id'] === 6, 'N14 单个 ID 字段保留列表里的第一个，兼容旧读取');
$check(
    AiPersonaSynthesisConfig::resolveTypeCopywritingGroupIds(['type_config' => $copyGroupMulti], 4) === [6, 9],
    'N15 开启时出片使用全部勾选的文案分组'
);
$check(
    AiPersonaSynthesisConfig::resolveTypeCopywritingGroupIds(['type_config' => ['3' => ['copywriting_group_id' => 8]]], 3) === [8],
    'N16 老配置只有一个分组 ID 时，出片范围就是这一个'
);

echo "---\n";
echo $failed === 0
    ? "ALL PASS（{$passed} 通过）\n"
    : "{$failed} FAILED（{$passed} 通过）\n";
exit($failed === 0 ? 0 : 1);
