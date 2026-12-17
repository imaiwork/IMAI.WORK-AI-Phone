<?php

declare(strict_types=1);

namespace app\common\service\aiPersona;

use app\api\logic\ApiLogic;
use app\api\logic\sv\ToolsLogic;
use app\common\enum\DeviceEnum;
use app\common\model\aiPersona\AiPersona;
use app\common\model\aiPersona\AiPersonaTrafficConfig;
use app\common\model\sv\SvDeviceTask;
use app\common\model\sv\SvLeadScrapingSetting;
use app\common\model\sv\SvLeadScrapingSettingAccount;

/**
 * 截流视频搜索词：取词 / 补库 / 搜过才删
 *
 * 第一次仍由 Coze 获客线索写入词库。
 * 之后同一设备同一作息时段共用 1 个词；搜过才删；
 * 词库空了走视频号同一套 getSearchTerms，一次补约 30 个。
 */
class InterceptKeywordService
{
    public const REFILL_COUNT = 30;

    /**
     * 建任务前保证至少有 1 个可用词。库空则补 30 个，补库在事务外完成。
     *
     * @param array<int, string> $exclude
     */
    public static function ensureAvailable(
        AiPersonaTrafficConfig $config,
        AiPersona $persona,
        array $exclude = []
    ): void {
        $excludeMap = self::excludeMap($exclude);
        $pool = self::normalizeKeywords($config->acquire_keywords);
        if (self::countUsable($pool, $excludeMap) >= 1) {
            return;
        }

        $pool = self::refill($config, $persona);
        if (self::countUsable($pool, $excludeMap) < 1) {
            throw new \RuntimeException('截流视频搜索词补库后仍无可用词');
        }
    }

    /**
     * @param array<int, string> $exclude
     */
    public static function hasUsableKeyword(AiPersonaTrafficConfig $config, array $exclude = []): bool
    {
        return self::countUsable(
            self::normalizeKeywords($config->acquire_keywords),
            self::excludeMap($exclude)
        ) >= 1;
    }

    /**
     * 从视频搜索词库取一个可用词（不删库）。库空或全被排除时先补 30 个再取。
     *
     * @param array<int, string> $exclude
     */
    public static function takeKeyword(AiPersonaTrafficConfig $config, AiPersona $persona, array $exclude = []): string
    {
        $excludeMap = self::excludeMap($exclude);

        $keyword = self::pickAvailableKeyword(
            self::normalizeKeywords($config->acquire_keywords),
            $excludeMap
        );

        if ($keyword === null) {
            $keywords = self::refill($config, $persona);
            $keyword = self::pickAvailableKeyword($keywords, $excludeMap);
        }

        if ($keyword === null || $keyword === '') {
            throw new \RuntimeException('截流视频搜索词库为空且补库失败');
        }

        return $keyword;
    }

    /**
     * @param array<int, string> $keywords
     * @param array<string, true> $excludeMap
     */
    private static function pickAvailableKeyword(array $keywords, array $excludeMap): ?string
    {
        foreach ($keywords as $keyword) {
            if ($keyword === '' || isset($excludeMap[$keyword])) {
                continue;
            }
            return $keyword;
        }

        return null;
    }

    /**
     * @param array<int, string> $keywords
     * @param array<string, true> $excludeMap
     */
    private static function countUsable(array $keywords, array $excludeMap): int
    {
        $count = 0;
        foreach ($keywords as $keyword) {
            if ($keyword === '' || isset($excludeMap[$keyword])) {
                continue;
            }
            $count++;
        }
        return $count;
    }

    /**
     * @param array<int, string> $exclude
     * @return array<string, true>
     */
    private static function excludeMap(array $exclude): array
    {
        $excludeMap = [];
        foreach (self::normalizeKeywords($exclude) as $keyword) {
            $excludeMap[$keyword] = true;
        }
        return $excludeMap;
    }

    /**
     * 词库空了：与视频号获客相同，AI 生成约 30 个检索词并写回截流词库。
     *
     * @return array<int, string>
     */
    public static function refill(AiPersonaTrafficConfig $config, AiPersona $persona): array
    {
        $seed = self::resolveInterceptSeedKeyword($config, $persona);
        $payload = [
            'user_id' => (int)$config->user_id,
            'channelVersion' => 3,
            'keyword' => $seed,
            'targetCount' => self::REFILL_COUNT,
            'auto' => self::REFILL_COUNT,
        ];

        $avoid = self::usedAcquireKeywordMap($config, $persona);
        if ($avoid !== []) {
            $payload['keyword'] = $seed . ' 换一批不同的视频搜索词' . date('md');
        }

        $ok = ToolsLogic::getSearchTerms($payload);
        if (!$ok) {
            throw new \RuntimeException(ToolsLogic::getError() ?: '生成截流视频搜索词失败');
        }

        $generated = self::normalizeAiGeneratedKeywords(ToolsLogic::getReturnData());
        if (empty($generated)) {
            throw new \RuntimeException('生成截流视频搜索词结果为空');
        }

        $fresh = [];
        foreach ($generated as $keyword) {
            if (!isset($avoid[$keyword])) {
                $fresh[] = $keyword;
            }
        }
        if ($fresh === []) {
            $fresh = $generated;
        }

        $config->acquire_keywords = $fresh;
        $config->update_time = time();
        $config->save();

        return $fresh;
    }

    /**
     * 补库种子优先用截流视频搜索词：当前词库里还在的词，或人设第一次 Coze 留下的截流词。
     * getSearchTerms 只认一个短 keyword，不把整段获客内容塞进去。
     */
    private static function resolveInterceptSeedKeyword(AiPersonaTrafficConfig $config, AiPersona $persona): string
    {
        $fromPool = self::normalizeKeywords($config->acquire_keywords);
        if (isset($fromPool[0]) && $fromPool[0] !== '') {
            return $fromPool[0];
        }

        $personaRule = ApiLogic::getPersonaRule($persona);
        if ($personaRule !== false && is_object($personaRule) && method_exists($personaRule, 'isEmpty') && !$personaRule->isEmpty()) {
            $fromClue = self::normalizeKeywords($personaRule->clue_acquire_keywords ?? []);
            if (isset($fromClue[0]) && $fromClue[0] !== '') {
                return $fromClue[0];
            }
        }

        return SphClueKeywordService::resolveSeedKeyword($persona);
    }

    /**
     * 已用过的截流视频搜索词：当前库、人设第一批 Coze 词、历史任务 industry。
     *
     * @return array<string, true>
     */
    private static function usedAcquireKeywordMap(AiPersonaTrafficConfig $config, AiPersona $persona): array
    {
        $used = self::normalizeKeywords($config->acquire_keywords);
        $personaRule = ApiLogic::getPersonaRule($persona);
        if ($personaRule !== false && is_object($personaRule) && method_exists($personaRule, 'isEmpty') && !$personaRule->isEmpty()) {
            $used = array_merge($used, self::normalizeKeywords($personaRule->clue_acquire_keywords ?? []));
        }
        $industries = SvLeadScrapingSetting::where('user_id', (int)$config->user_id)
            ->where('persona_id', (int)$config->persona_id)
            ->column('industry');
        foreach ($industries as $industry) {
            $used = array_merge($used, self::normalizeKeywords($industry));
        }

        $map = [];
        foreach ($used as $keyword) {
            if ($keyword !== '') {
                $map[$keyword] = true;
            }
        }
        return $map;
    }

    /**
     * 从词库幂等剔除指定词（搜过才调；同一词删第二次等于没删）
     *
     * @param array<int, string> $keywords
     */
    public static function removeKeywords(AiPersonaTrafficConfig $config, array $keywords): void
    {
        $removeMap = [];
        foreach (self::normalizeKeywords($keywords) as $keyword) {
            $removeMap[$keyword] = true;
        }
        if (empty($removeMap)) {
            return;
        }

        $pool = self::normalizeKeywords($config->acquire_keywords);
        $remain = [];
        foreach ($pool as $keyword) {
            if (!isset($removeMap[$keyword])) {
                $remain[] = $keyword;
            }
        }

        if (count($remain) === count($pool)) {
            return;
        }

        $config->acquire_keywords = $remain;
        $config->update_time = time();
        $config->save();
    }

    /**
     * 自动化截流上报确认搜过之后，从词库删掉该词（上报里不补库，避免拖住 RPA）
     */
    public static function consumeIfSearched(
        SvLeadScrapingSetting $setting,
        SvLeadScrapingSettingAccount $account,
        string $reportedKeyword = ''
    ): void {
        $deviceTask = SvDeviceTask::where('sub_task_id', (int)$account->id)
            ->whereIn('source', [
                DeviceEnum::TASK_SOURCE_TOUCH,
                DeviceEnum::TASK_SOURCE_DY_COMMENT_LEADS,
            ])
            ->where('auto_type', 1)
            ->findOrEmpty();
        if ($deviceTask->isEmpty()) {
            return;
        }

        $keyword = trim($reportedKeyword);
        if ($keyword === '') {
            $assigned = self::normalizeKeywords($setting->industry);
            $keyword = $assigned[0] ?? '';
        }
        if ($keyword === '') {
            return;
        }

        $personaId = (int)($setting->persona_id ?: $account->persona_id);
        if ($personaId <= 0) {
            return;
        }

        $config = AiPersonaTrafficConfig::where('user_id', (int)$setting->user_id)
            ->where('persona_id', $personaId)
            ->findOrEmpty();
        if ($config->isEmpty()) {
            return;
        }

        self::removeKeywords($config, [$keyword]);
    }

    /**
     * 当天已分给自动化截流任务、但可能尚未搜过的词（仍在词库里，取词时要排除）
     *
     * @return array<int, string>
     */
    public static function collectAssignedKeywordsToday(AiPersonaTrafficConfig $item, string $date): array
    {
        $subIds = SvDeviceTask::where('user_id', (int)$item->user_id)
            ->where('device_code', (string)$item->device_code)
            ->where('persona_id', (int)$item->persona_id)
            ->where('auto_type', 1)
            ->whereIn('task_type', [
                DeviceEnum::AUTO_TYPE_COMMENT_CLUE,
                DeviceEnum::TASK_TYPE_DY_COMMENT_LEADS,
            ])
            ->whereIn('source', [
                DeviceEnum::TASK_SOURCE_TOUCH,
                DeviceEnum::TASK_SOURCE_DY_COMMENT_LEADS,
            ])
            ->where('day', $date)
            ->whereNull('delete_time')
            ->column('sub_task_id');
        if (empty($subIds)) {
            return [];
        }

        $scrapingIds = SvLeadScrapingSettingAccount::whereIn('id', $subIds)->column('scraping_id');
        if (empty($scrapingIds)) {
            return [];
        }

        $industries = SvLeadScrapingSetting::whereIn('id', $scrapingIds)->column('industry');
        $result = [];
        foreach ($industries as $industry) {
            $words = self::normalizeKeywords($industry);
            if ($words !== []) {
                $result[] = $words[0];
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * 同一作息时段已建任务上的搜索词（补建另外两个场景时复用）
     */
    public static function findExistingSlotKeyword(
        AiPersonaTrafficConfig $item,
        string $date,
        string $execTime
    ): string {
        $timeConfig = json_encode([$execTime], JSON_UNESCAPED_UNICODE);
        $task = SvDeviceTask::where('user_id', (int)$item->user_id)
            ->where('device_code', (string)$item->device_code)
            ->where('persona_id', (int)$item->persona_id)
            ->where('auto_type', 1)
            ->whereIn('task_type', [
                DeviceEnum::AUTO_TYPE_COMMENT_CLUE,
                DeviceEnum::TASK_TYPE_DY_COMMENT_LEADS,
            ])
            ->whereIn('source', [
                DeviceEnum::TASK_SOURCE_TOUCH,
                DeviceEnum::TASK_SOURCE_DY_COMMENT_LEADS,
            ])
            ->where('day', $date)
            ->where('time_config', $timeConfig)
            ->whereNull('delete_time')
            ->order('id', 'asc')
            ->findOrEmpty();
        if ($task->isEmpty()) {
            return '';
        }

        $account = SvLeadScrapingSettingAccount::where('id', (int)$task->sub_task_id)->findOrEmpty();
        if ($account->isEmpty()) {
            return '';
        }

        $setting = SvLeadScrapingSetting::where('id', (int)$account->scraping_id)->findOrEmpty();
        if ($setting->isEmpty()) {
            return '';
        }

        $words = self::normalizeKeywords($setting->industry);
        return $words[0] ?? '';
    }

    public static function slotKey(string $deviceCode, string $date, string $execTime): string
    {
        return $deviceCode . '|' . $date . '|' . $execTime;
    }

    /**
     * @param mixed $keywords
     * @return array<int, string>
     */
    public static function normalizeKeywords($keywords): array
    {
        return SphClueKeywordService::normalizeKeywords($keywords);
    }

    /**
     * 仅处理 AI 生成的视频搜索词：去掉词首/词尾年份。用户手加的词不要走这里。
     *
     * @param mixed $keywords
     * @return array<int, string>
     */
    public static function normalizeAiGeneratedKeywords($keywords): array
    {
        $result = [];
        $seen = [];
        foreach (self::normalizeKeywords($keywords) as $keyword) {
            $keyword = self::stripCalendarYear($keyword);
            if ($keyword === '' || isset($seen[$keyword])) {
                continue;
            }
            $seen[$keyword] = true;
            $result[] = $keyword;
        }

        return $result;
    }

    /**
     * 去掉词首/词尾日历年份，避免搜「2024开关插座推荐」这类过期标题。
     * 不拆 Win2024 这类连在一起的型号。
     */
    public static function stripCalendarYear(string $keyword): string
    {
        $keyword = trim($keyword);
        if ($keyword === '') {
            return '';
        }

        $stripped = preg_replace('/^(?:19|20)\d{2}年?[\/\-\s]*/u', '', $keyword);
        if (is_string($stripped)) {
            $keyword = $stripped;
        }
        $stripped = preg_replace('/^(?:19|20)\d{2}(?=[\x{4e00}-\x{9fff}])/u', '', $keyword);
        if (is_string($stripped)) {
            $keyword = $stripped;
        }
        $stripped = preg_replace('/[\/\-\s]+(?:19|20)\d{2}年?$/u', '', $keyword);
        if (is_string($stripped)) {
            $keyword = $stripped;
        }
        $stripped = preg_replace('/(?<=[\x{4e00}-\x{9fff}])(?:19|20)\d{2}年?$/u', '', $keyword);
        if (is_string($stripped)) {
            $keyword = $stripped;
        }

        return trim($keyword);
    }
}
