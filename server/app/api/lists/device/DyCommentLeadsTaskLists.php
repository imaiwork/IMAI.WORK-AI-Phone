<?php

declare(strict_types=1);

namespace app\api\lists\device;

use app\api\lists\BaseApiDataLists;
use app\common\enum\DeviceEnum;
use app\common\lists\ListsSearchInterface;
use app\common\model\sv\SvAddWechatRecord;
use app\common\model\sv\SvDeviceTask;
use app\common\model\sv\SvDyCommentLeadsRecord;
use app\common\model\sv\SvLeadScrapingSetting;
use app\common\model\sv\SvLeadScrapingSettingAccount;
use app\common\service\aiPersona\InterceptKeywordService;

class DyCommentLeadsTaskLists extends BaseApiDataLists implements ListsSearchInterface
{
    public function setSearch(): array
    {
        return [
            '%like%' => ['name'],
        ];
    }

    public function lists(): array
    {
        $list = $this->baseQuery()
            ->order(['id' => 'desc'])
            ->limit($this->limitOffset, $this->limitLength)
            ->select()
            ->toArray();
        if ($list === []) {
            return [];
        }

        $ids = array_map(static fn($item) => (int)$item['id'], $list);
        $accounts = SvLeadScrapingSettingAccount::whereIn('scraping_id', $ids)
            ->where('user_id', $this->userId)
            ->select()
            ->toArray();
        $accountIds = array_map(static fn($item) => (int)$item['id'], $accounts);
        $lookupIds = array_values(array_unique(array_filter(array_merge($accountIds, $ids))));
        $deviceTasks = $lookupIds === []
            ? []
            : SvDeviceTask::whereIn('sub_task_id', $lookupIds)
                ->where(function ($query) {
                    $query->where('source', DeviceEnum::TASK_SOURCE_DY_COMMENT_LEADS)
                        ->whereOr('task_type', DeviceEnum::TASK_TYPE_DY_COMMENT_LEADS);
                })
                ->select()
                ->toArray();

        $accountMap = [];
        foreach ($accounts as $account) {
            $accountMap[(int)$account['scraping_id']][] = $account;
        }
        $taskMap = [];
        $taskBySetting = [];
        $accountIdSet = array_fill_keys($accountIds, true);
        foreach ($deviceTasks as $task) {
            $sub = (int)($task['sub_task_id'] ?? 0);
            if (isset($accountIdSet[$sub])) {
                $taskMap[$sub][] = $task;
            } else {
                $taskBySetting[$sub][] = $task;
            }
        }

        $clueRows = [];
        foreach (SvDyCommentLeadsRecord::where('user_id', $this->userId)
            ->whereIn('scraping_id', $ids)
            ->where('result', 1)
            ->field('scraping_id, count(*) as clue_total')
            ->group('scraping_id')
            ->select()
            ->toArray() as $row) {
            $clueRows[(int)$row['scraping_id']] = (int)$row['clue_total'];
        }
        $addedRows = [];
        foreach (SvAddWechatRecord::where('user_id', $this->userId)
            ->whereIn('dy_comment_leads_task_id', $ids)
            ->where('status', 1)
            ->field('dy_comment_leads_task_id, count(*) as added_count')
            ->group('dy_comment_leads_task_id')
            ->select()
            ->toArray() as $row) {
            $addedRows[(int)$row['dy_comment_leads_task_id']] = (int)$row['added_count'];
        }

        foreach ($list as &$item) {
            $id = (int)$item['id'];
            $item['keywords'] = InterceptKeywordService::normalizeKeywords($item['industry'] ?? []);
            $item['match_keywords'] = InterceptKeywordService::normalizeKeywords($item['filter'] ?? []);
            $item['clue_total'] = (int)($clueRows[$id] ?? 0);
            $item['added_count'] = (int)($addedRows[$id] ?? 0);
            $item['crawl_number'] = $item['clue_total'];
            $binds = $accountMap[$id] ?? [];
            $item['binds'] = $binds;
            $item['device_codes'] = array_values(array_unique(array_filter(array_map(
                static fn($row) => (string)($row['device_code'] ?? ''),
                $binds
            ))));
            $isAuto = false;
            foreach ($binds as $bind) {
                foreach ($taskMap[(int)$bind['id']] ?? [] as $task) {
                    if ((int)($task['auto_type'] ?? 0) === 1) {
                        $isAuto = true;
                        break 2;
                    }
                }
            }
            if (!$isAuto) {
                foreach ($taskBySetting[$id] ?? [] as $task) {
                    if ((int)($task['auto_type'] ?? 0) === 1) {
                        $isAuto = true;
                        break;
                    }
                }
            }
            if (!$isAuto) {
                $personaId = (int)($item['persona_id'] ?? 0);
                $taskName = (string)($item['name'] ?? '');
                $isAuto = $personaId > 0 || str_starts_with($taskName, '自动化');
            }
            $item['auto_type'] = $isAuto ? 1 : 0;
            $item['manual'] = !$isAuto;
            $item['status'] = $this->resolveRowStatus(
                $binds,
                $taskMap,
                $taskBySetting[$id] ?? [],
                (int)($item['clue_total'] ?? 0),
                $this->unixTime($item['task_end_time'] ?? 0),
                $this->unixTime($item['create_time'] ?? 0),
                $isAuto,
                (string)($item['name'] ?? '')
            );
            $item['implementation_keywords_number'] = count($item['keywords']);
            $item['number_of_implemented_keywords'] = $item['clue_total'] > 0 ? count($item['keywords']) : 0;
            $item['create_time'] = !empty($item['create_time']) && is_numeric($item['create_time'])
                ? date('Y-m-d H:i:s', (int)$item['create_time'])
                : (string)($item['create_time'] ?? '');
        }
        unset($item);

        return $list;
    }

    public function count(): int
    {
        return $this->baseQuery()->count();
    }

    private function baseQuery()
    {
        $query = SvLeadScrapingSetting::where('user_id', $this->userId)
            ->where('task_type', DeviceEnum::AUTO_TASK_SCENE_DY_COMMENT_LEADS);
        if ($this->searchWhere !== []) {
            $query->where($this->searchWhere);
        }
        return $query;
    }

    /**
     * 窗口未到/进行中按设备任务和账号状态；窗口已过：
     * 从未跑过 → 未执行；跑过或已出线索 → 已完成。
     *
     * @param list<array<string, mixed>> $binds
     * @param array<int, list<array<string, mixed>>> $taskMap
     * @param list<array<string, mixed>> $settingTasks
     */
    private function resolveRowStatus(
        array $binds,
        array $taskMap,
        array $settingTasks,
        int $clueTotal,
        int $settingEnd,
        int $createTime,
        bool $isAuto,
        string $taskName
    ): int {
        $now = time();
        $ends = [];
        if ($settingEnd > 0) {
            $ends[] = $settingEnd;
        }

        $statuses = [];
        foreach ($binds as $bind) {
            $bindEnd = $this->unixTime($bind['send_end_time'] ?? 0);
            if ($bindEnd > 0) {
                $ends[] = $bindEnd;
            }
            $tasks = $taskMap[(int)($bind['id'] ?? 0)] ?? [];
            if ($tasks !== []) {
                foreach ($tasks as $task) {
                    $taskEnd = $this->unixTime($task['end_time'] ?? 0);
                    if ($taskEnd > 0) {
                        $ends[] = $taskEnd;
                    }
                    $statuses[] = (int)($task['status'] ?? 0);
                }
                continue;
            }
            $statuses[] = (int)($bind['status'] ?? 0);
        }
        foreach ($settingTasks as $task) {
            $taskEnd = $this->unixTime($task['end_time'] ?? 0);
            if ($taskEnd > 0) {
                $ends[] = $taskEnd;
            }
            $statuses[] = (int)($task['status'] ?? 0);
        }
        if ($clueTotal > 0 && $statuses === []) {
            $statuses[] = DeviceEnum::TASK_STATUS_FINISHED;
        }

        $slotDayEnd = $this->slotDayEnd($createTime, $taskName);
        $maxEnd = $ends === [] ? 0 : max($ends);
        if ($maxEnd <= 0) {
            $maxEnd = $slotDayEnd;
        } elseif ($isAuto && $slotDayEnd > 0) {
            $maxEnd = min($maxEnd, $slotDayEnd);
        }

        $started = $clueTotal > 0 || $this->hasStarted($statuses);
        $windowEnded = $maxEnd > 0 && $maxEnd < $now;
        if ($isAuto && $slotDayEnd > 0 && $slotDayEnd < $now) {
            $windowEnded = true;
        }

        if ($windowEnded) {
            return $started
                ? DeviceEnum::TASK_STATUS_FINISHED
                : DeviceEnum::TASK_STATUS_WAIT;
        }

        return $this->mergeStatuses($statuses);
    }

    /**
     * @param list<int> $statuses
     */
    private function hasStarted(array $statuses): bool
    {
        foreach ($statuses as $status) {
            if (in_array((int)$status, [
                DeviceEnum::TASK_STATUS_RUNNING,
                DeviceEnum::TASK_STATUS_FINISHED,
                DeviceEnum::TASK_STATUS_INTERRUPTED,
            ], true)) {
                return true;
            }
        }
        return false;
    }

    private function slotDayEnd(int $createTime, string $taskName): int
    {
        $fromCreate = $createTime > 0 ? (strtotime(date('Y-m-d 23:59:59', $createTime)) ?: 0) : 0;
        if (preg_match('/(\d{8,14})$/', $taskName, $m) !== 1) {
            return $fromCreate;
        }
        $raw = $m[1];
        $day = match (strlen($raw)) {
            14, 12, 10 => substr($raw, 0, 8),
            8 => $raw,
            default => '',
        };
        if (!preg_match('/^\d{8}$/', $day)) {
            return $fromCreate;
        }
        $fromName = strtotime(substr($day, 0, 4) . '-' . substr($day, 4, 2) . '-' . substr($day, 6, 2) . ' 23:59:59') ?: 0;
        if ($fromName <= 0) {
            return $fromCreate;
        }
        if ($fromCreate <= 0) {
            return $fromName;
        }
        return min($fromCreate, $fromName);
    }

    private function unixTime(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (is_numeric($value)) {
            $n = (int)$value;
            return $n > 0 ? $n : 0;
        }
        $ts = strtotime((string)$value);
        return $ts === false ? 0 : $ts;
    }

    /**
     * @param list<int> $statuses
     */
    private function mergeStatuses(array $statuses): int
    {
        if ($statuses === []) {
            return DeviceEnum::TASK_STATUS_WAIT;
        }
        if (in_array(DeviceEnum::TASK_STATUS_RUNNING, $statuses, true)) {
            return DeviceEnum::TASK_STATUS_RUNNING;
        }
        if (in_array(DeviceEnum::TASK_STATUS_FINISHED, $statuses, true)) {
            return DeviceEnum::TASK_STATUS_FINISHED;
        }
        if (in_array(DeviceEnum::TASK_STATUS_WAIT, $statuses, true)) {
            return DeviceEnum::TASK_STATUS_WAIT;
        }
        if (in_array(DeviceEnum::TASK_STATUS_FAILED, $statuses, true)) {
            return DeviceEnum::TASK_STATUS_FAILED;
        }
        return DeviceEnum::TASK_STATUS_INTERRUPTED;
    }
}
