<?php

declare(strict_types=1);

namespace app\common\service\sv;

use app\common\enum\DeviceEnum;
use app\common\model\sv\SvDeviceTask;
use app\common\model\sv\SvDyCommentLeadsFilterHistory;
use app\common\model\sv\SvLeadScrapingSetting;
use app\common\model\sv\SvLeadScrapingSettingAccount;
use think\facade\Config;
use think\facade\Db;

/**
 * 抖音评论区获客词历史：一人一行，新词在前、去重、每列最多 100 条。
 * 只记录手动任务创建成功的词，24 小时自动化任务不得写入、也不得回填到手动创建页。
 */
class DyCommentLeadsFilterHistoryService
{
    /**
     * 手动任务创建成功后合并写入。24 小时自动化建任务不得调用。
     *
     * @param mixed $searchKeywords
     * @param mixed $matchKeywords
     * @param mixed $removedSearchKeywords
     * @param mixed $removedMatchKeywords
     * @param mixed $remarks
     */
    public static function saveAfterAdd(
        int $userId,
        $searchKeywords,
        $matchKeywords,
        $removedSearchKeywords = [],
        $removedMatchKeywords = [],
        $remarks = []
    ): void {
        if ($userId < 1) {
            return;
        }
        self::ensureRemarksColumn();
        $incomingSearch = self::incomingList($searchKeywords);
        $incomingMatch = self::incomingList($matchKeywords);
        $incomingRemarks = DySearchFilterHistoryService::normalizeList($remarks);
        $row = SvDyCommentLeadsFilterHistory::withTrashed()->where('user_id', $userId)->findOrEmpty();
        if (!$row->isEmpty() && (int)($row->delete_time ?? 0) > 0) {
            $row->delete_time = null;
        }
        if ($row->isEmpty()) {
            if ($incomingSearch === [] && $incomingMatch === [] && $incomingRemarks === []) {
                return;
            }
            SvDyCommentLeadsFilterHistory::create([
                'user_id' => $userId,
                'search_keywords' => $incomingSearch,
                'match_keywords' => $incomingMatch,
                'remarks' => $incomingRemarks,
            ]);
            return;
        }

        $row->search_keywords = DySearchFilterHistoryService::mergeList(
            DySearchFilterHistoryService::excludeList($row->search_keywords, $removedSearchKeywords),
            $incomingSearch
        );
        $row->match_keywords = DySearchFilterHistoryService::mergeList(
            DySearchFilterHistoryService::excludeList($row->match_keywords, $removedMatchKeywords),
            $incomingMatch
        );
        $row->remarks = DySearchFilterHistoryService::replaceList($row->remarks, $incomingRemarks);
        $row->save();
    }

    /**
     * @return array{search_keywords: array<int, string>, match_keywords: array<int, string>, remarks: array<int, string>}
     */
    public static function getHistory(int $userId): array
    {
        $empty = [
            'search_keywords' => [],
            'match_keywords' => [],
            'remarks' => [],
        ];
        if ($userId < 1) {
            return $empty;
        }
        self::ensureRemarksColumn();
        $row = SvDyCommentLeadsFilterHistory::where('user_id', $userId)->findOrEmpty();
        if (!$row->isEmpty()) {
            $search = DySearchFilterHistoryService::normalizeList($row->search_keywords);
            $match = DySearchFilterHistoryService::normalizeList($row->match_keywords);
            $remarks = DySearchFilterHistoryService::normalizeList($row->remarks ?? []);
            if ($search !== [] || $match !== [] || $remarks !== []) {
                if ($remarks === []) {
                    $remarks = self::seedRemarksFromLatestManualSetting($userId);
                }
                return [
                    'search_keywords' => $search,
                    'match_keywords' => $match,
                    'remarks' => $remarks,
                ];
            }
        }

        return self::seedFromLatestManualSetting($userId) ?? $empty;
    }

    /**
     * 手动获客台账：无人设、且不是 24h 自动化命名。
     */
    public static function applyManualSettingScope($query)
    {
        return $query
            ->where(function ($q) {
                $q->whereNull('persona_id')->whereOr('persona_id', 0);
            })
            ->where('name', 'not like', '自动化%');
    }

    /**
     * 当前用户已成功创建的手动抖音评论区获客任务 setting id。
     *
     * @return array<int, int>
     */
    public static function manualScrapingIds(int $userId): array
    {
        if ($userId < 1) {
            return [];
        }
        $accountIds = SvDeviceTask::where('user_id', $userId)
            ->where('source', DeviceEnum::TASK_SOURCE_DY_COMMENT_LEADS)
            ->where('auto_type', 0)
            ->column('sub_task_id');
        if ($accountIds === []) {
            return [];
        }
        $scrapingIds = SvLeadScrapingSettingAccount::where('user_id', $userId)
            ->whereIn('id', $accountIds)
            ->column('scraping_id');
        if ($scrapingIds === []) {
            return [];
        }
        $ids = self::applyManualSettingScope(
            SvLeadScrapingSetting::where('user_id', $userId)
                ->where('task_type', DeviceEnum::AUTO_TASK_SCENE_DY_COMMENT_LEADS)
                ->whereIn('id', $scrapingIds)
        )->column('id');

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * 历史表还没有行时，用最近一次「手动」任务的词回填。24 小时自动化任务不参与。
     *
     * @return array{search_keywords: array<int, string>, match_keywords: array<int, string>, remarks: array<int, string>}|null
     */
    private static function seedFromLatestManualSetting(int $userId): ?array
    {
        $setting = self::latestManualSetting($userId);
        if ($setting === null) {
            return null;
        }
        $search = DySearchFilterHistoryService::normalizeList($setting->industry ?? []);
        $match = DySearchFilterHistoryService::normalizeList($setting->filter ?? []);
        $remarks = self::remarksFromSetting($setting);
        if ($search === [] && $match === [] && $remarks === []) {
            return null;
        }
        return [
            'search_keywords' => array_slice($search, 0, DySearchFilterHistoryService::MAX_ITEMS),
            'match_keywords' => array_slice($match, 0, DySearchFilterHistoryService::MAX_ITEMS),
            'remarks' => array_slice($remarks, 0, DySearchFilterHistoryService::MAX_ITEMS),
        ];
    }

    /**
     * @return array<int, string>
     */
    private static function seedRemarksFromLatestManualSetting(int $userId): array
    {
        $setting = self::latestManualSetting($userId);
        if ($setting === null) {
            return [];
        }
        return array_slice(self::remarksFromSetting($setting), 0, DySearchFilterHistoryService::MAX_ITEMS);
    }

    private static function latestManualSetting(int $userId): ?SvLeadScrapingSetting
    {
        $manualIds = self::manualScrapingIds($userId);
        if ($manualIds === []) {
            return null;
        }
        $setting = SvLeadScrapingSetting::where('user_id', $userId)
            ->where('task_type', DeviceEnum::AUTO_TASK_SCENE_DY_COMMENT_LEADS)
            ->whereIn('id', $manualIds)
            ->order('id', 'desc')
            ->findOrEmpty();
        return $setting->isEmpty() ? null : $setting;
    }

    /**
     * @return array<int, string>
     */
    private static function remarksFromSetting(SvLeadScrapingSetting $setting): array
    {
        $scan = is_array($setting->ip_address) ? $setting->ip_address : [];
        return DySearchFilterHistoryService::normalizeList($scan['remarks'] ?? []);
    }

    private static function ensureRemarksColumn(): void
    {
        static $ready = false;
        if ($ready) {
            return;
        }
        $ready = true;
        try {
            $prefix = (string)Config::get('database.connections.mysql.prefix', '');
            $table = $prefix . 'sv_dy_comment_leads_filter_history';
            $rows = Db::query(
                "SELECT COUNT(1) AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'remarks'",
                [$table]
            );
            if ((int)($rows[0]['c'] ?? 0) > 0) {
                return;
            }
            Db::execute(
                "ALTER TABLE `{$table}` ADD COLUMN `remarks` json DEFAULT NULL COMMENT '加好友备注' AFTER `match_keywords`"
            );
        } catch (\Throwable $e) {
        }
    }

    /**
     * 表单尾部新加的词优先写入历史。
     *
     * @param mixed $keywords
     * @return array<int, string>
     */
    private static function incomingList($keywords): array
    {
        return array_values(array_reverse(DySearchFilterHistoryService::normalizeList($keywords)));
    }
}
