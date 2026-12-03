<?php

namespace app\adminapi\logic\aiPersona;

use app\api\logic\aiPersona\CopywritingLibraryLogic;
use app\api\logic\aiPersona\SynthesisConfigLogic as ApiSynthesisConfigLogic;
use app\api\logic\ApiLogic;
use app\common\logic\BaseLogic;
use app\common\model\aiPersona\AiPersona;
use app\common\model\aiPersona\AiPersonaDigitalAvatar;
use app\common\model\aiPersona\AiPersonaDigitalVoice;
use app\common\model\aiPersona\SynthesisConfig as AiPersonaSynthesisConfig;
use app\common\service\aiPersona\SynthesisTemplateConfigService;
use Exception;
use think\facade\Db;

class SynthesisConfigLogic extends BaseLogic
{
    public static function update(array $params): bool
    {
        Db::startTrans();
        try {
            $id = intval($params['id'] ?? 0);
            if ($id <= 0) {
                throw new Exception('配置ID不能为空');
            }

            $config = AiPersonaSynthesisConfig::where('id', $id)->findOrEmpty();
            if ($config->isEmpty()) {
                throw new Exception('配置不存在');
            }

            $personaId = (int)$config->persona_id;
            $userId = (int)$config->user_id;
            $hasAvatar = self::hasAvatar($personaId, $userId);
            $hasVoice = self::hasVoice($personaId, $userId);

            self::sendSynthesisNotice($userId, $hasAvatar, $hasVoice);

            $saveData = self::getSaveData($params, $config);
            // 运行模式存人设表，不进配置表
            $runMode = array_key_exists('run_mode', $params) ? AiPersona::requireValidRunMode($params['run_mode']) : null;
            if (empty($saveData) && $runMode === null) {
                throw new Exception('保存参数不能为空');
            }
            $finalRunMode = $runMode ?? AiPersona::resolveRunMode($personaId);
            $saveData['update_time'] = time();

            $shouldResetVideoLibraryUse = CopywritingLibraryLogic::hasVideoLibraryRuleChanged(
                $config,
                array_merge($config->toArray(), $saveData)
            );
            $shouldResetProductUse = ApiSynthesisConfigLogic::hasProductLibraryRuleChanged($config, $saveData);

            $config->save($saveData);
            if (array_key_exists('work_mode', $saveData)) {
                ApiSynthesisConfigLogic::syncPersonaPublishMode($personaId, (int)$saveData['work_mode']);
            }
            if ($runMode !== null) {
                ApiSynthesisConfigLogic::syncPersonaRunMode($personaId, $runMode);
            }
            if (array_key_exists('material_use_mode', $saveData)) {
                \app\api\logic\shanjian\ShanjianVideoSettingLogic::syncMaterialUseMode(
                    $personaId,
                    (int)$saveData['material_use_mode']
                );
            }
            if ($shouldResetVideoLibraryUse) {
                CopywritingLibraryLogic::resetVideoDriverUseCounts($personaId);
            }
            if ($shouldResetProductUse) {
                ApiSynthesisConfigLogic::resetProductDirectUseLogs($personaId, $userId);
            }
            $data = $config->refresh()->toArray();
            $data['has_avatar'] = $hasAvatar;
            $data['has_voice'] = $hasVoice;
            $data['publish_mode'] = (int)AiPersona::where('id', $personaId)->value('publish_mode');
            $data['run_mode'] = $finalRunMode;

            Db::commit();
            self::$returnData = self::appendTemplateConfig($data);
            return true;
        } catch (\Throwable $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function getByPersonaId(array $params): bool
    {
        Db::startTrans();
        try {
            $personaId = intval($params['persona_id'] ?? 0);
            if ($personaId <= 0) {
                throw new Exception('人设ID是必填项');
            }

            $persona = AiPersona::where('id', $personaId)->findOrEmpty();
            if ($persona->isEmpty()) {
                throw new Exception('IP人设不存在');
            }

            $userId = (int)$persona->user_id;
            $config = AiPersonaSynthesisConfig::where('persona_id', $personaId)
                ->where('user_id', $userId)
                ->findOrEmpty();

            $hasAvatar = self::hasAvatar($personaId, $userId);
            $hasVoice = self::hasVoice($personaId, $userId);

            self::sendSynthesisNotice($userId, $hasAvatar, $hasVoice);

            if ($config->isEmpty()) {
                $config = AiPersonaSynthesisConfig::create(
                    ApiSynthesisConfigLogic::buildDefaultConfig(
                        $personaId,
                        $userId,
                        (int)$persona->persona_type,
                        (int)$persona->publish_mode
                    )
                );
            } else {
                $publishMode = (int)$persona->publish_mode;
                $workMode = (int)($config['work_mode'] ?? AiPersonaSynthesisConfig::WORK_MODE_AI_SYNTHESIS);
                if ($publishMode === 2 && $workMode !== AiPersonaSynthesisConfig::WORK_MODE_PRODUCT_DIRECT) {
                    $config->save([
                        'work_mode' => AiPersonaSynthesisConfig::WORK_MODE_PRODUCT_DIRECT,
                        'update_time' => time(),
                    ]);
                    $config = $config->refresh();
                }
            }

            $data = $config->toArray();
            $data['has_avatar'] = $hasAvatar;
            $data['has_voice'] = $hasVoice;
            $data['publish_mode'] = (int)$persona->publish_mode;
            $data['run_mode'] = AiPersona::normalizeRunMode($persona->run_mode);
            $data = self::appendTemplateConfig($data);

            Db::commit();
            self::$returnData = $data;
            return true;
        } catch (\Throwable $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    private static function getSaveData(array $params, AiPersonaSynthesisConfig $config): array
    {
        $fields = [
            'generation_types',
            'template_config',
            'type_config',
            'visual_material_source',
            'square_group_ids',
            'material_use_mode',
            'daily_video_count',
            'copywriting_source',
            'library_use_mode',
            'library_reuse_mode',
            'hotspot_pick_mode',
            'work_mode',
            'product_use_mode',
            'product_reuse_mode',
            'video_cover_source',
            'news_mixcut_duration',
            'pic',
            'music_source',
            'system_music_id',
            'music_volume',
            'speech_rate',
            'copywriting_generation_type',
            'copywriting_generation_custom',
        ];

        $data = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $params)) {
                $data[$field] = $params[$field];
            }
        }

        if (array_key_exists('video_cover_type', $params)) {
            $data['video_cover_source'] = $params['video_cover_type'];
        }

        if (array_key_exists('visual_material_source', $data)) {
            $data['visual_material_source'] = self::validateEnum((int)$data['visual_material_source'], [1, 2, 3, 4], '画面素材来源值只能是1、2、3或4');
        }
        if (array_key_exists('square_group_ids', $data)) {
            $data['square_group_ids'] = \app\common\service\square\SquareAssetService::normalizeGroupIds($data['square_group_ids']);
        }

        if (array_key_exists('material_use_mode', $data)) {
            $data['material_use_mode'] = self::validateEnum((int)$data['material_use_mode'], [1, 2], '素材使用方式不正确，1=自动适配 2=原图');
        }

        if (array_key_exists('daily_video_count', $data)) {
            $data['daily_video_count'] = AiPersonaSynthesisConfig::normalizeDailyVideoCount($data['daily_video_count']);
            if (!array_key_exists('type_config', $data)) {
                // 老后台只传总条数：按启用类型均分回填条数（已配好的类型音乐保留），
                // 总条数为 0 时不动，与 API 端同口径
                $rebuilt = ApiSynthesisConfigLogic::buildTypeConfigFromTotal($data, $config);
                if ($rebuilt !== []) {
                    $data['type_config'] = $rebuilt;
                }
            }
        }

        if (array_key_exists('type_config', $data)) {
            // 与 API 端同一套归一/校验：分组回落、指定曲目下架抛错、派生总条数与顶层音乐
            $data = ApiSynthesisConfigLogic::applyTypeConfigDerivedFields($data, $config);
        }

        if (array_key_exists('copywriting_source', $data)) {
            $data['copywriting_source'] = self::validateEnum((int)$data['copywriting_source'], [1, 2, 3, 4, 5], '文案来源值只能是1、2、3、4或5');
        }

        if (array_key_exists('video_cover_source', $data)) {
            $data['video_cover_source'] = self::validateEnum((int)$data['video_cover_source'], [1, 2, 3], '视频封面类型值只能是1、2或3');
        }

        if (array_key_exists('news_mixcut_duration', $data)) {
            $data['news_mixcut_duration'] = self::validateNewsMixcutDuration($data['news_mixcut_duration']);
        }

        if (array_key_exists('library_use_mode', $data)) {
            $data['library_use_mode'] = self::validateEnum((int)$data['library_use_mode'], [1, 2], '文案库使用方式值只能是1或2');
        }

        if (array_key_exists('library_reuse_mode', $data)) {
            $data['library_reuse_mode'] = self::validateEnum((int)$data['library_reuse_mode'], [1, 2], '文案库重复规则值只能是1或2');
        }

        if (array_key_exists('hotspot_pick_mode', $data)) {
            $data['hotspot_pick_mode'] = self::validateEnum((int)$data['hotspot_pick_mode'], [1, 2], '热点取用规则不正确，1=最新入库优先 2=每条只用一次');
        }

        if (array_key_exists('work_mode', $data)) {
            $data['work_mode'] = ApiSynthesisConfigLogic::normalizeWorkMode($data['work_mode']);
        }

        if (array_key_exists('product_use_mode', $data)) {
            $data['product_use_mode'] = ApiSynthesisConfigLogic::normalizeProductUseMode($data['product_use_mode']);
        }

        if (array_key_exists('product_reuse_mode', $data)) {
            $data['product_reuse_mode'] = ApiSynthesisConfigLogic::normalizeProductReuseMode($data['product_reuse_mode']);
        }

        if (array_key_exists('music_source', $data)) {
            $data['music_source'] = AiPersonaSynthesisConfig::normalizeMusicSource($data['music_source']);
        }
        if (array_key_exists('system_music_id', $data) || array_key_exists('music_source', $data)) {
            $nextSource = array_key_exists('music_source', $data)
                ? (int)$data['music_source']
                : (int)($config->music_source ?? AiPersonaSynthesisConfig::MUSIC_SOURCE_SYSTEM);
            $pinned = array_key_exists('system_music_id', $data)
                ? trim((string)$data['system_music_id'])
                : trim((string)($config->system_music_id ?? ''));
            if ($nextSource !== AiPersonaSynthesisConfig::MUSIC_SOURCE_SYSTEM) {
                $data['system_music_id'] = '';
            } elseif ($pinned !== '' && !\app\common\service\SystemMusicService::isEnabled($pinned)) {
                throw new Exception('这首系统音乐已下架，请重选或改回每次随机');
            } else {
                $data['system_music_id'] = $pinned;
            }
        }

        if (array_key_exists('music_volume', $data)) {
            $data['music_volume'] = AiPersonaSynthesisConfig::normalizeMusicVolume($data['music_volume']);
        }

        if (array_key_exists('speech_rate', $data)) {
            $data['speech_rate'] = AiPersonaSynthesisConfig::normalizeSpeechRate($data['speech_rate']);
        }

        $mergedGeneration = ApiSynthesisConfigLogic::applyCopywritingGenerationFields(
            array_merge($params, $data),
            $config
        );
        if (array_key_exists('copywriting_generation_type', $mergedGeneration)) {
            $data['copywriting_generation_type'] = $mergedGeneration['copywriting_generation_type'];
        }
        if (array_key_exists('copywriting_generation_custom', $mergedGeneration)) {
            $data['copywriting_generation_custom'] = $mergedGeneration['copywriting_generation_custom'];
        }

        if (array_key_exists('template_config', $data)) {
            $enabledGenerationTypes = array_key_exists('generation_types', $data)
                ? (array)$data['generation_types']
                : (array)($config->generation_types ?? []);
            $data['template_config'] = SynthesisTemplateConfigService::validateForSave(
                $data['template_config'],
                $enabledGenerationTypes
            );
        }

        return $data;
    }

    private static function validateEnum(int $value, array $allowed, string $message): int
    {
        if (!in_array($value, $allowed, true)) {
            throw new Exception($message);
        }

        return $value;
    }

    private static function validateNewsMixcutDuration($duration): int
    {
        if (filter_var($duration, FILTER_VALIDATE_INT) === false) {
            throw new Exception('新闻体时长必须是整数');
        }

        $duration = (int)$duration;
        if ($duration < AiPersonaSynthesisConfig::NEWS_MIXCUT_DURATION_MIN
            || $duration > AiPersonaSynthesisConfig::NEWS_MIXCUT_DURATION_MAX
        ) {
            throw new Exception('新闻体时长范围为5-300秒');
        }

        return $duration;
    }

    private static function hasAvatar(int $personaId, int $userId): bool
    {
        return !AiPersonaDigitalAvatar::availableQuery()
            ->where('ad.persona_id', $personaId)
            ->where('ad.user_id', $userId)
            ->findOrEmpty()
            ->isEmpty();
    }

    private static function hasVoice(int $personaId, int $userId): bool
    {
        return !AiPersonaDigitalVoice::availableQuery()
            ->where('ad.persona_id', $personaId)
            ->where('ad.user_id', $userId)
            ->findOrEmpty()
            ->isEmpty();
    }

    private static function sendSynthesisNotice(int $userId, bool $hasAvatar, bool $hasVoice): void
    {
        if ($hasAvatar && $hasVoice) {
            return;
        }

        $noticeContent = !$hasAvatar && !$hasVoice ? '人设中未配置形象和音色' : (!$hasAvatar ? '人设中未配置形象' : '人设中未配置音色');
        $noticeStatus = $hasAvatar ? '转为新闻体混剪模式' : '转为素材混剪模式';
        ApiLogic::sendNotice([
            'userId' => $userId,
            'content' => $noticeContent,
            'status' => $noticeStatus,
        ], 402);
    }

    private static function appendTemplateConfig(array $data): array
    {
        $data['template_config'] = SynthesisTemplateConfigService::enrich($data['template_config'] ?? []);
        $pinned = trim((string)($data['system_music_id'] ?? ''));
        $hit = $pinned === '' ? [] : \app\common\service\SystemMusicService::findEnabled($pinned);
        $data['system_music_name'] = (string)($hit['name'] ?? '');
        $data['system_music_enabled'] = $pinned === '' || $hit !== [];
        $data['system_musics'] = \app\common\service\SystemMusicService::publicList();
        $data['system_music_groups'] = \app\common\service\SystemMusicService::allGroups();

        // 分类型配置回显：老数据按 daily_video_count 均分条数、音乐继承顶层，与 API 端同口径
        $counts = AiPersonaSynthesisConfig::resolveCloudTypeCounts($data);
        $typeConfig = [];
        foreach (AiPersonaSynthesisConfig::TYPE_CONFIG_KEYS as $type) {
            $music = AiPersonaSynthesisConfig::resolveTypeMusic($data, $type);
            $pinnedMusic = trim((string)$music['pinned_id']);
            $musicHit = $pinnedMusic === '' ? [] : \app\common\service\SystemMusicService::findEnabled($pinnedMusic);
            $typeConfig[$type] = [
                'video_count' => (int)($counts[$type] ?? 0),
                'music_source' => (int)$music['source'],
                'music_group_id' => (int)$music['group_id'],
                'system_music_id' => $pinnedMusic,
                'system_music_name' => (string)($musicHit['name'] ?? ''),
                'system_music_enabled' => $pinnedMusic === '' || $musicHit !== [],
                'music_volume' => (float)$music['volume'],
                'speech_rate' => AiPersonaSynthesisConfig::resolveTypeSpeechRate($data, $type),
                // 一镜到底：仅新闻体混剪可开，与 API 端同口径
                'single_shot' => AiPersonaSynthesisConfig::resolveTypeSingleShot($data, $type)
                    ? AiPersonaSynthesisConfig::SINGLE_SHOT_ON
                    : AiPersonaSynthesisConfig::SINGLE_SHOT_OFF,
                // 指定素材分组：每个类型独立开关，关闭时 ID 原样回显方便再次开启
                'material_group_enabled' => AiPersonaSynthesisConfig::resolveTypeMaterialGroupEnabled($data, $type)
                    ? AiPersonaSynthesisConfig::MATERIAL_GROUP_ON
                    : AiPersonaSynthesisConfig::MATERIAL_GROUP_OFF,
                'material_group_ids' => AiPersonaSynthesisConfig::resolveTypeMaterialGroupIdsForDisplay($data, $type),
                'copywriting_group_enabled' => AiPersonaSynthesisConfig::resolveTypeCopywritingGroupEnabled($data, $type)
                    ? AiPersonaSynthesisConfig::MATERIAL_GROUP_ON
                    : AiPersonaSynthesisConfig::MATERIAL_GROUP_OFF,
                'copywriting_group_ids' => AiPersonaSynthesisConfig::resolveTypeCopywritingGroupIdsForDisplay($data, $type),
                'copywriting_group_id' => AiPersonaSynthesisConfig::resolveTypeCopywritingGroupIdForDisplay($data, $type),
            ];
        }
        $data['type_config'] = $typeConfig;
        $data['material_groups'] = self::materialGroupOptions($data);
        $data['copywriting_groups'] = self::copywritingGroupOptions($data);
        return $data;
    }

    /** 该人设的视频驱动文案分组，供视频剪辑「指定文案分组」一次带出，与 API 端同口径。 */
    private static function copywritingGroupOptions(array $data): array
    {
        $personaId = (int)($data['persona_id'] ?? 0);
        $userId = (int)($data['user_id'] ?? 0);
        if ($personaId <= 0 || $userId <= 0) {
            return [];
        }
        return \app\api\logic\aiPersona\CopywritingGroupLogic::optionsForPersona($userId, $personaId);
    }

    /**
     * 当前素材模式下该人设可选的素材分组（剪辑原片库）。
     */
    private static function materialGroupOptions(array $data): array
    {
        $personaId = (int)($data['persona_id'] ?? 0);
        $userId = (int)($data['user_id'] ?? 0);
        if ($personaId <= 0 || $userId <= 0) {
            return [];
        }
        $keepOriginal = \app\api\logic\shanjian\ShanjianVideoSettingLogic::resolvePersonaMaterialUseMode($personaId)
            === \app\api\logic\shanjian\ShanjianVideoSettingLogic::MATERIAL_USE_MODE_ORIGINAL
            ? \app\common\model\aiPersona\Material::KEEP_ORIGINAL_YES
            : \app\common\model\aiPersona\Material::KEEP_ORIGINAL_NO;
        return \app\api\logic\aiPersona\MaterialGroupLogic::optionsForPersona($userId, $personaId, $keepOriginal);
    }
}
