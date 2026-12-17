<?php

declare(strict_types=1);

namespace app\api\logic\device;

use app\api\logic\ApiLogic;
use app\common\enum\DeviceEnum;
use app\common\model\sv\SvAccount;
use app\common\model\sv\SvDeviceTask;
use app\common\model\sv\SvLeadScrapingSetting;
use app\common\model\sv\SvLeadScrapingSettingAccount;
use app\common\service\aiPersona\InterceptKeywordService;
use app\common\service\ManualTaskSwitchService;
use app\common\service\sv\DyCommentLeadsFilterHistoryService;
use app\common\service\sv\DySearchAccountNormalizer;
use think\facade\Db;
use think\facade\Log;

/**
 * 抖音评论区获客（手动）。不参与自动化截流用一删一。
 */
class DyCommentLeadsLogic extends ApiLogic
{
    public static function add(array $params)
    {
        Db::startTrans();
        try {
            self::checkAutoDevice($params);
            $deviceCodes = array_values(array_unique(array_filter(array_map('strval', $params['device_codes'] ?? []))));
            if ($deviceCodes === []) {
                throw new \Exception('请选择设备');
            }

            $searchWords = InterceptKeywordService::normalizeKeywords($params['industry'] ?? $params['search_keywords'] ?? []);
            $matchWords = InterceptKeywordService::normalizeKeywords($params['filter'] ?? $params['match_keywords'] ?? []);
            if ($searchWords === []) {
                throw new \Exception('请填写视频搜索词');
            }
            if ($matchWords === []) {
                throw new \Exception('请填写评论匹配词');
            }

            $contactPhone = (int)($params['contact_phone'] ?? 1) === 0 ? 0 : 1;
            $contactWechat = (int)($params['contact_wechat'] ?? 1) === 0 ? 0 : 1;
            if ($contactPhone === 0 && $contactWechat === 0) {
                throw new \Exception('请至少选择提取手机号或微信号');
            }

            $addFriend = self::parseAddFriendParams($params, $deviceCodes);

            $isOverlap = (int)($params['task_exec_type'] ?? 0);
            $immediateWindow = null;
            if ($isOverlap === 1) {
                TaskLogic::updateTaskStatusByIds($params['task_ids'] ?? []);
                $now = time();
                $minutes = max(1, (int)($params['minutes'] ?? 15));
                $immediateWindow = [
                    'start_time' => $now,
                    'end_time' => $now + (60 * $minutes),
                ];
                $params['time_config'] = [
                    date('H:i', $immediateWindow['start_time']) . '-' . date('H:i', $immediateWindow['end_time']),
                ];
                $params['task_date'] = [date('Y-m-d', $immediateWindow['start_time'])];
                $params['task_frep'] = 1;
            }
            unset($params['task_ids']);

            $accountMap = [];
            foreach ($deviceCodes as $device) {
                $account = SvAccount::where('device_code', $device)
                    ->where('type', DeviceEnum::ACCOUNT_TYPE_DY)
                    ->where('user_id', self::$uid)
                    ->findOrEmpty();
                if ($account->isEmpty()) {
                    throw new \Exception('设备' . $device . '未绑定抖音账号');
                }
                $accountMap[$device] = $account;
            }

            $dateList = self::toList($params['task_date'] ?? $params['custom_date'] ?? []);
            $timeList = self::toList($params['time_config'] ?? []);
            if ($timeList === []) {
                throw new \Exception('请配置任务执行时间');
            }
            $times = $immediateWindow !== null
                ? [$immediateWindow]
                : self::buildScheduleWindows($dateList, $timeList);
            if ($times === []) {
                throw new \Exception('未生成可执行时间段');
            }

            $sendNum = (int)($params['send_num'] ?? $params['day_cap'] ?? 30);
            if ($sendNum < 0) {
                $sendNum = 30;
            }
            $taskName = trim((string)($params['name'] ?? ''));
            if ($taskName === '') {
                $taskName = '抖音评论区获客任务' . date('YmdHis');
            }

            $allTaskInstall = [];
            foreach ($accountMap as $device => $account) {
                foreach ($times as $time) {
                    if ($isOverlap === 0) {
                        list($passOverlap, $lap) = TaskLogic::isTaskTimeOverlapping(
                            (string)$device,
                            DeviceEnum::TASK_TYPE_DY_COMMENT_LEADS,
                            $time['start_time'],
                            $time['end_time'],
                            self::$uid
                        );
                        if (!$passOverlap) {
                            $timeMsg = '【' . date('Y-m-d H:i', $lap['start_time']) . '-' . date('Y-m-d H:i', $lap['end_time']) . '】';
                            throw new \Exception(
                                '您在' . $timeMsg . '的【'
                                . DeviceEnum::getAccountTypeDesc($lap['account_type'])
                                . DeviceEnum::getTaskTypeDesc($lap['task_type'])
                                . '】与当前所选时间冲突'
                            );
                        }
                    }

                    $setting = SvLeadScrapingSetting::create([
                        'user_id' => self::$uid,
                        'task_type' => DeviceEnum::AUTO_TASK_SCENE_DY_COMMENT_LEADS,
                        'name' => $taskName,
                        'accounts' => json_encode([[
                            'account' => $account->account,
                            'type' => DeviceEnum::ACCOUNT_TYPE_DY,
                        ]], JSON_UNESCAPED_UNICODE),
                        'industry' => json_encode($searchWords, JSON_UNESCAPED_UNICODE),
                        'industry_num' => self::resolveNoteViewCount((int)($params['industry_num'] ?? 0), $sendNum),
                        'industry_type' => 0,
                        'content' => json_encode([], JSON_UNESCAPED_UNICODE),
                        'filter' => json_encode($matchWords, JSON_UNESCAPED_UNICODE),
                        'send_num' => $sendNum,
                        'is_like' => 0,
                        'is_follow' => 0,
                        'gender' => '不限',
                        'region' => '不限',
                        'task_start_time' => $time['start_time'],
                        'task_end_time' => $time['end_time'],
                        'task_frequency' => 1,
                        'status' => 1,
                        'create_time' => time(),
                        'update_time' => time(),
                        'ip_address' => [
                            'contact_phone' => $contactPhone,
                            'contact_wechat' => $contactWechat,
                            'scan_bio' => 1,
                            'scan_cover' => 1,
                            'scan_dyid' => 0,
                            'add_type' => $addFriend['add_type'],
                            'wechat_id' => $addFriend['wechat_id'],
                            'add_rule' => $addFriend['add_rule'],
                            'add_number' => $addFriend['add_number'],
                            'add_interval_time' => $addFriend['add_interval_time'],
                            'add_remark_enable' => $addFriend['add_remark_enable'],
                            'remarks' => $addFriend['remarks'],
                        ],
                        'city' => [],
                        'marker_method' => [],
                    ]);
                    $subTask = SvLeadScrapingSettingAccount::create([
                        'user_id' => self::$uid,
                        'task_type' => DeviceEnum::AUTO_TASK_SCENE_DY_COMMENT_LEADS,
                        'scraping_id' => $setting->id,
                        'name' => $taskName,
                        'account' => $account->account,
                        'account_type' => DeviceEnum::ACCOUNT_TYPE_DY,
                        'nickname' => $account->nickname,
                        'avatar' => $account->avatar,
                        'device_code' => $device,
                        'status' => 0,
                        'send_start_time' => $time['start_time'],
                        'send_end_time' => $time['end_time'],
                        'count' => 0,
                        'published_count' => 0,
                        'create_time' => time(),
                        'update_time' => time(),
                    ]);
                    $allTaskInstall[] = [
                        'user_id' => self::$uid,
                        'device_code' => $device,
                        'task_type' => DeviceEnum::TASK_TYPE_DY_COMMENT_LEADS,
                        'task_scene' => DeviceEnum::AUTO_TASK_SCENE_DY_COMMENT_LEADS,
                        'account' => $account->account,
                        'account_type' => DeviceEnum::ACCOUNT_TYPE_DY,
                        'nickname' => $account->nickname,
                        'avatar' => $account->avatar,
                        'task_name' => $taskName,
                        'status' => 0,
                        'auto_type' => 0,
                        'day' => date('Y-m-d', $time['start_time']),
                        'time_config' => json_encode($params['time_config'], JSON_UNESCAPED_UNICODE),
                        'start_time' => $time['start_time'],
                        'end_time' => $time['end_time'],
                        'sub_task_id' => $subTask->id,
                        'source' => DeviceEnum::TASK_SOURCE_DY_COMMENT_LEADS,
                        'create_time' => time(),
                    ];

                    if ($addFriend['add_type'] === 1) {
                        $st = $time['end_time'] + 180;
                        $et = $st + ($addFriend['add_number'] * $addFriend['add_interval_time'] * 60);
                        if (($et - $st) < (5 * 60)) {
                            $et = $st + (5 * 60);
                        }
                        if ($isOverlap === 0) {
                            list($passOverlap, $lap) = TaskLogic::isTaskTimeOverlapping(
                                (string)$device,
                                DeviceEnum::TASK_TYPE_DY_COMMENT_LEADS_WECHAT,
                                $st,
                                $et,
                                self::$uid
                            );
                            if (!$passOverlap) {
                                $timeMsg = '【' . date('Y-m-d H:i', $lap['start_time']) . '-' . date('Y-m-d H:i', $lap['end_time']) . '】';
                                throw new \Exception(
                                    '您在' . $timeMsg . '的【'
                                    . DeviceEnum::getAccountTypeDesc($lap['account_type'])
                                    . DeviceEnum::getTaskTypeDesc($lap['task_type'])
                                    . '】与当前所选时间冲突'
                                );
                            }
                        }
                        $wechat = $addFriend['wechat_map'][$device];
                        $allTaskInstall[] = [
                            'user_id' => self::$uid,
                            'device_code' => $device,
                            'task_type' => DeviceEnum::TASK_TYPE_DY_COMMENT_LEADS_WECHAT,
                            'account' => $wechat->account ?? '',
                            'account_type' => DeviceEnum::ACCOUNT_TYPE_SPH,
                            'nickname' => $wechat->nickname ?? '',
                            'avatar' => $wechat->avatar ?? '',
                            'task_name' => '抖音评论区获客加微任务',
                            'status' => 0,
                            'auto_type' => 0,
                            'day' => date('Y-m-d', $st),
                            'time_config' => json_encode([
                                date('H:i', $st) . '-' . date('H:i', $et),
                            ], JSON_UNESCAPED_UNICODE),
                            'start_time' => $st,
                            'end_time' => $et,
                            'sub_task_id' => $setting->id,
                            'task_scene' => DeviceEnum::AUTO_TASK_SCENE_DY_COMMENT_LEADS_WECHAT,
                            'source' => DeviceEnum::TASK_SOURCE_DY_COMMENT_LEADS_WECHAT,
                            'create_time' => time(),
                        ];
                    }
                }
            }

            TaskLogic::add($allTaskInstall);
            Db::commit();
            try {
                DyCommentLeadsFilterHistoryService::saveAfterAdd(
                    (int)self::$uid,
                    $searchWords,
                    $matchWords,
                    $params['removed_search_keywords'] ?? [],
                    $params['removed_match_keywords'] ?? [],
                    $addFriend['remarks'] ?? []
                );
            } catch (\Throwable $ignore) {
                Log::channel('device')->write('抖音评论区获客词历史保存失败：' . $ignore->getMessage(), 'dy_comment_leads');
            }
            self::$returnData = ['name' => $taskName, 'count' => count($allTaskInstall)];
            return true;
        } catch (\Exception $e) {
            Db::rollback();
            self::setError($e->getMessage());
            Log::channel('device')->write($e->__toString(), 'dy_comment_leads');
            return false;
        }
    }

    public static function history(): bool
    {
        try {
            self::$returnData = DyCommentLeadsFilterHistoryService::getHistory((int)self::$uid);
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function detail(array $params)
    {
        try {
            $setting = SvLeadScrapingSetting::where('id', (int)($params['id'] ?? 0))
                ->where('user_id', self::$uid)
                ->where('task_type', DeviceEnum::AUTO_TASK_SCENE_DY_COMMENT_LEADS)
                ->findOrEmpty();
            if ($setting->isEmpty()) {
                self::setError('获客任务不存在');
                return false;
            }
            $result = $setting->toArray();
            $result['keywords'] = InterceptKeywordService::normalizeKeywords($setting->industry ?? []);
            $result['match_keywords'] = InterceptKeywordService::normalizeKeywords($setting->filter ?? []);
            $result['binds'] = SvLeadScrapingSettingAccount::where('scraping_id', $setting->id)
                ->where('user_id', self::$uid)
                ->select()
                ->toArray();
            self::$returnData = $result;
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * 每个搜索词浏览视频数。写死 1 会让时段内 RPA 看完一条就退出。
     * 未单独配置时按获客上限走，不限获客则 30。
     */
    public static function resolveNoteViewCount(int $industryNum, int $sendNum): int
    {
        if ($industryNum > 1) {
            return $industryNum;
        }
        if ($sendNum <= 0 || $sendNum >= 1000) {
            return 30;
        }
        return max(5, $sendNum);
    }

    /**
     * 24H 用一删一后每时段只有 1 个词，库里 industry_num=1 不能再当成只看 1 条。
     * 手动任务仍按用户选的浏览条数。
     */
    public static function resolveAutoNoteViewCount(int $industryNum, int $sendNum, int $autoType): int
    {
        if ($autoType === 1 && $industryNum <= 1) {
            return self::resolveNoteViewCount(0, $sendNum);
        }
        return $industryNum > 0 ? $industryNum : 5;
    }

    public static function delete(array $params)
    {
        try {
            $setting = SvLeadScrapingSetting::where('id', (int)($params['id'] ?? 0))
                ->where('user_id', self::$uid)
                ->where('task_type', DeviceEnum::AUTO_TASK_SCENE_DY_COMMENT_LEADS)
                ->findOrEmpty();
            if ($setting->isEmpty()) {
                throw new \Exception('获客任务不存在');
            }
            $accountIds = SvLeadScrapingSettingAccount::where('scraping_id', $setting->id)
                ->where('user_id', self::$uid)
                ->column('id');
            $isAuto = (int)($setting->persona_id ?? 0) > 0
                || str_starts_with((string)($setting->name ?? ''), '自动化');
            if (!$isAuto && $accountIds !== []) {
                $isAuto = SvDeviceTask::where('user_id', self::$uid)
                    ->where('source', DeviceEnum::TASK_SOURCE_DY_COMMENT_LEADS)
                    ->where('auto_type', 1)
                    ->whereIn('sub_task_id', $accountIds)
                    ->count() > 0;
            }
            if ($isAuto) {
                throw new \Exception('24h任务不可删除');
            }
            if ($accountIds !== []) {
                SvDeviceTask::where('user_id', self::$uid)
                    ->where('source', DeviceEnum::TASK_SOURCE_DY_COMMENT_LEADS)
                    ->whereIn('sub_task_id', $accountIds)
                    ->select()
                    ->delete();
                SvLeadScrapingSettingAccount::whereIn('id', $accountIds)->select()->delete();
            }
            SvDeviceTask::where('user_id', self::$uid)
                ->where('source', DeviceEnum::TASK_SOURCE_DY_COMMENT_LEADS_WECHAT)
                ->where('sub_task_id', $setting->id)
                ->select()
                ->delete();
            $setting->delete();
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @return array{add_type:int,wechat_id:string,add_rule:string,add_number:int,add_interval_time:int,add_remark_enable:int,remarks:list<string>,wechat_map:array<string,SvAccount>}
     */
    public static function addFriendConfig(SvLeadScrapingSetting $setting): array
    {
        $scan = is_array($setting->ip_address) ? $setting->ip_address : [];
        $remarks = $scan['remarks'] ?? [];
        if (is_string($remarks)) {
            $decoded = json_decode($remarks, true);
            $remarks = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($remarks)) {
            $remarks = [];
        }
        $remarks = array_values(array_filter(array_map('trim', $remarks), static fn($item) => $item !== ''));
        return [
            'add_type' => (int)($scan['add_type'] ?? 0),
            'wechat_id' => trim((string)($scan['wechat_id'] ?? '')),
            'add_rule' => (string)($scan['add_rule'] ?? 'all'),
            'add_number' => (int)($scan['add_number'] ?? 15),
            'add_interval_time' => (int)($scan['add_interval_time'] ?? 10),
            'add_remark_enable' => (int)($scan['add_remark_enable'] ?? 0),
            'remarks' => $remarks,
        ];
    }

    /**
     * @param list<string> $deviceCodes
     * @return array{add_type:int,wechat_id:string,add_rule:string,add_number:int,add_interval_time:int,add_remark_enable:int,remarks:list<string>,wechat_map:array<string,SvAccount>}
     */
    private static function parseAddFriendParams(array $params, array $deviceCodes): array
    {
        if (isset($params['wechat_id']) && is_array($params['wechat_id'])) {
            $wechatId = implode(',', array_filter(array_map('trim', $params['wechat_id']), static fn($id) => $id !== ''));
        } else {
            $wechatId = trim((string)($params['wechat_id'] ?? ''));
        }

        $remarks = $params['remarks'] ?? [];
        if (is_string($remarks)) {
            $decoded = json_decode($remarks, true);
            $remarks = is_array($decoded) ? $decoded : ($remarks !== '' ? [$remarks] : []);
        }
        if (!is_array($remarks)) {
            $remarks = [];
        }
        $remarks = array_values(array_filter(array_map('trim', $remarks), static fn($item) => $item !== ''));

        $addType = ManualTaskSwitchService::isEnabled(ManualTaskSwitchService::DY_COMMENT_LEADS_FRIEND_ADD)
            ? (int)($params['add_type'] ?? 0)
            : 0;
        if ($addType === 1 && $wechatId === '') {
            throw new \Exception('请配置添加微信的客服微信');
        }
        $wechatMap = [];
        if ($addType === 1) {
            foreach ($deviceCodes as $device) {
                $wechat = self::findDeviceWechatAccount((string)$device, $wechatId);
                if ($wechat === null) {
                    throw new \Exception('设备' . $device . '未绑定所选加微微信');
                }
                $wechatMap[$device] = $wechat;
            }
        }
        $addRemarkEnable = (int)($params['add_remark_enable'] ?? 0);
        if ($addType !== 1) {
            $addRemarkEnable = 0;
        }
        if ($addRemarkEnable === 1 && $remarks === []) {
            throw new \Exception('请至少配置一条打招呼话术');
        }
        $addRule = (string)($params['add_rule'] ?? 'all');
        if (!in_array($addRule, ['all', 'phone', 'wechat', 'phone_first'], true)) {
            throw new \Exception('加好友规则仅支持全部、仅手机、仅微信或手机优先');
        }
        $addNumber = (int)($params['add_number'] ?? 15);
        if ($addNumber < 1) {
            $addNumber = 15;
        }
        $addInterval = (int)($params['add_interval_time'] ?? 10);
        if ($addInterval < 1) {
            $addInterval = 10;
        }

        return [
            'add_type' => $addType,
            'wechat_id' => $wechatId,
            'add_rule' => $addRule,
            'add_number' => $addNumber,
            'add_interval_time' => $addInterval,
            'add_remark_enable' => $addRemarkEnable,
            'remarks' => $remarks,
            'wechat_map' => $wechatMap,
        ];
    }

    private static function findDeviceWechatAccount(string $deviceCode, string $wechatId): ?SvAccount
    {
        $tokens = DySearchAccountNormalizer::splitWechatIds($wechatId);
        if ($tokens === [] || $deviceCode === '') {
            return null;
        }

        $found = SvAccount::where('type', DeviceEnum::ACCOUNT_TYPE_SPH)
            ->where('user_id', self::$uid)
            ->where('device_code', $deviceCode)
            ->where('account', 'in', $tokens)
            ->findOrEmpty();
        if (!$found->isEmpty()) {
            return $found;
        }

        $ids = [];
        foreach ($tokens as $token) {
            if (ctype_digit($token)) {
                $ids[] = (int)$token;
            }
        }
        if ($ids === []) {
            return null;
        }

        $found = SvAccount::where('type', DeviceEnum::ACCOUNT_TYPE_SPH)
            ->where('user_id', self::$uid)
            ->where('device_code', $deviceCode)
            ->where('id', 'in', $ids)
            ->findOrEmpty();
        return $found->isEmpty() ? null : $found;
    }

    private static function toList(mixed $value): array
    {
        if (is_array($value)) {
            return array_values(array_filter($value, static fn($item) => $item !== '' && $item !== null));
        }
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return array_values($decoded);
            }
            return [$value];
        }
        return [];
    }

    /**
     * @return list<array{start_time:int,end_time:int}>
     */
    private static function buildScheduleWindows(array $dateList, array $timeList): array
    {
        if ($dateList === []) {
            $dateList = [date('Y-m-d')];
        }
        $times = [];
        foreach ($dateList as $date) {
            $date = date('Y-m-d', strtotime((string)$date));
            foreach ($timeList as $time) {
                $parts = explode('-', (string)$time);
                if (count($parts) < 2) {
                    continue;
                }
                $startTime = strtotime($date . ' ' . trim($parts[0]) . ':00');
                $endTime = strtotime($date . ' ' . trim($parts[1]) . ':00');
                if ($endTime < $startTime) {
                    $endTime += 86400;
                }
                $times[] = [
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                ];
            }
        }
        return $times;
    }
}
