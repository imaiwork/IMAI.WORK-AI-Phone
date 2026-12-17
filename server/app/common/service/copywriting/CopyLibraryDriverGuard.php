<?php

namespace app\common\service\copywriting;

use app\common\model\aiPersona\AiPersonaCopywritingLibrary;
use app\common\model\aiPersona\AiPersonaSynthesisConfig;

/**
 * 文案库子库（driver_type）要能被该人设的生成类型消费；发布文案不做此校验。
 * 人设没有「文案库 + AI合成」规则时无法判断，不拦截。
 */
class CopyLibraryDriverGuard
{
    /** 子库与人设生成类型不匹配、需要用户确认时的提示文案 */
    public const MISMATCH_MESSAGE = 'ai文案匹配不到合适的，要继续吗';

    public static function isMatched(int $userId, int $personaId, int $libraryType, int $driverType): bool
    {
        if ($libraryType !== AiPersonaCopywritingLibrary::LIBRARY_TYPE_VIDEO_DRIVER) {
            return true;
        }
        $generationTypes = [];
        $configs = AiPersonaSynthesisConfig::where('user_id', $userId)
            ->where('persona_id', $personaId)
            ->where('copywriting_source', AiPersonaSynthesisConfig::COPYWRITING_SOURCE_LIBRARY)
            ->where('work_mode', AiPersonaSynthesisConfig::WORK_MODE_AI_SYNTHESIS)
            ->select();
        foreach ($configs as $config) {
            foreach ((array)($config->generation_types ?? []) as $generationType) {
                $generationTypes[(int)$generationType] = true;
            }
        }
        if (empty($generationTypes)) {
            return true;
        }
        foreach (array_keys($generationTypes) as $generationType) {
            if (AiPersonaCopywritingLibrary::driverTypeByShanjianType($generationType) === $driverType) {
                return true;
            }
        }
        return false;
    }
}
