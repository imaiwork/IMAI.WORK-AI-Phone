<?php

namespace app\common\model\sv;

use app\common\model\BaseModel;

class SvDevice extends BaseModel
{
    /**
     * 合成场景：m=社媒 w=微信朋友圈
     */
    const SYNTHESIS_SCENE_SOCIAL = 'm';
    const SYNTHESIS_SCENE_WECHAT = 'w';

    /** 24h 节奏：每天跑 */
    const AUTO_SCHEDULE_DAILY = 0;
    /** 24h 节奏：自定义日期 */
    const AUTO_SCHEDULE_CUSTOM = 1;
    const AUTO_CUSTOM_DATE_MAX_COUNT = 60;
    const AUTO_CUSTOM_DATE_MAX_SPAN_DAYS = 90;

    /**
     * 标记设备当天视频合成完成（只设置属性，不落库，调用方负责 save()）
     * 布尔锁与完成日期必须一起写：布尔锁供旧逻辑与白天 reset_video_synthesis 使用，
     * 日期字段(synthesis_m_date/synthesis_w_date)是日期化改造后的判断依据，
     * 漏写日期会导致设备次日被重复挑选生成、重复扣算力
     */
    public function markSynthesisDone(string $scene): void
    {
        $field = $scene === self::SYNTHESIS_SCENE_WECHAT ? 'synthesis_w' : 'synthesis_m';
        $this->{$field} = 1;
        $this->{$field . '_date'} = date('Y-m-d');
    }

    /**
     * 按条件批量标记合成完成（query 形态写入点的统一入口，语义同 markSynthesisDone）
     * @param array $where 查询条件，如 ['device_code' => 'xxx']
     */
    public static function markSynthesisDoneWhere(array $where, string $scene): void
    {
        $field = $scene === self::SYNTHESIS_SCENE_WECHAT ? 'synthesis_w' : 'synthesis_m';
        self::where($where)->update([
            $field => 1,
            $field . '_date' => date('Y-m-d'),
        ]);
    }

    /**
     * 待合成的日期条件（IS NULL 或早于今天视为今天未完成，替代每日重置解锁）
     * 过渡期与旧布尔锁条件取交集使用，返回可拼入 whereRaw 的 SQL 片段
     *
     * 紧急回滚开关：.env 中设置 VIDEO_SYNTHESIS_DATE_MODE = false 时返回恒真条件，
     * 挑选逻辑即刻退回纯布尔锁模式（前提：reset_video_synthesis 定时任务仍在运行）。
     * 详见 docs/24h视频生成日期化改造回滚预案.md
     */
    public static function synthesisPendingDateSql(string $scene, string $alias = ''): string
    {
        if (!env('VIDEO_SYNTHESIS_DATE_MODE', true)) {
            return '1=1';
        }
        $field = ($scene === self::SYNTHESIS_SCENE_WECHAT ? 'synthesis_w' : 'synthesis_m') . '_date';
        $column = ($alias !== '' ? $alias . '.' : '') . $field;
        return "({$column} IS NULL OR {$column} < CURDATE())";
    }

    /**
     * 发布任务下发时读取设备上的 AI 标识开关。1 勾选，其余一律不勾。
     */
    public static function publishAiLabel(string $deviceCode): int
    {
        if ($deviceCode === '') {
            return 0;
        }
        return (int)self::where('device_code', $deviceCode)->value('is_ai_label') === 1 ? 1 : 0;
    }

    public function getAutoCustomDatesAttr($value)
    {
        return self::normalizeCustomDates($value);
    }

    public function setAutoCustomDatesAttr($value)
    {
        return json_encode(self::normalizeCustomDates($value), JSON_UNESCAPED_UNICODE);
    }

    /**
     * 今天是否允许新建 24h 任务流 / 视频。手动设备返回 false。
     */
    public static function allowsAutoCreateToday($device, ?string $ymd = null): bool
    {
        if ((int)(is_array($device) ? ($device['auto_type'] ?? 0) : ($device->auto_type ?? 0)) !== 1) {
            return false;
        }
        $mode = (int)(is_array($device) ? ($device['auto_schedule_mode'] ?? 0) : ($device->auto_schedule_mode ?? 0));
        if ($mode !== self::AUTO_SCHEDULE_CUSTOM) {
            return true;
        }
        $dates = self::normalizeCustomDates(
            is_array($device) ? ($device['auto_custom_dates'] ?? []) : ($device->auto_custom_dates ?? [])
        );
        $day = $ymd ?? date('Y-m-d');
        return in_array($day, $dates, true);
    }

    public static function autoCreateTodaySql(string $alias = ''): string
    {
        $col = $alias === '' ? '' : $alias . '.';
        $today = addslashes(date('Y-m-d'));
        return "({$col}auto_schedule_mode IS NULL OR {$col}auto_schedule_mode = 0 OR {$col}auto_custom_dates LIKE '%\"{$today}\"%')";
    }

    /**
     * @param mixed $raw
     * @return array<int, string>
     */
    public static function normalizeCustomDates($raw): array
    {
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : (preg_split('/[,\s]+/', $raw) ?: []);
        }
        if (!is_array($raw)) {
            return [];
        }
        $dates = [];
        foreach ($raw as $item) {
            $day = trim((string)$item);
            if ($day === '') {
                continue;
            }
            $time = strtotime($day);
            if ($time === false) {
                continue;
            }
            $dates[date('Y-m-d', $time)] = date('Y-m-d', $time);
        }
        $list = array_values($dates);
        sort($list);
        return $list;
    }

    /**
     * 把请求里的 24h 节奏写进 $params，失败返回错误文案。
     *
     * @param array<string, mixed> $params
     */
    public static function fillAutoSchedule(self $device, array &$params): string
    {
        $modeFromRequest = array_key_exists('auto_schedule_mode', $params);
        $datesFromRequest = array_key_exists('auto_custom_dates', $params);
        if (!$modeFromRequest && !$datesFromRequest) {
            return '';
        }
        $autoType = array_key_exists('auto_type', $params)
            ? ((int)$params['auto_type'] === 1 ? 1 : 0)
            : (int)($device->auto_type ?? 0);
        $mode = $modeFromRequest
            ? ((int)$params['auto_schedule_mode'] === 1 ? self::AUTO_SCHEDULE_CUSTOM : self::AUTO_SCHEDULE_DAILY)
            : (int)($device->auto_schedule_mode ?? 0);
        $dates = $datesFromRequest
            ? self::normalizeCustomDates($params['auto_custom_dates'])
            : self::normalizeCustomDates($device->auto_custom_dates ?? []);
        $dates = self::dropExpiredCustomDates($dates);

        if ($autoType === 1 && $mode === self::AUTO_SCHEDULE_CUSTOM) {
            if ($dates === []) {
                return '请选择24h自定义日期';
            }
            $err = self::validateCustomDateWindow($dates);
            if ($err !== '') {
                return $err;
            }
        }

        $params['auto_schedule_mode'] = $mode;
        $params['auto_custom_dates'] = $dates;
        return '';
    }

    /**
     * 过期日期不再生成，也不占用 60 天名额和 90 天跨度。
     *
     * @param array<int, string> $dates
     * @return array<int, string>
     */
    public static function dropExpiredCustomDates(array $dates, ?string $ymd = null): array
    {
        $day = $ymd ?? date('Y-m-d');
        $kept = [];
        foreach ($dates as $item) {
            if ($item >= $day) {
                $kept[] = $item;
            }
        }
        return $kept;
    }

    /**
     * @param array<int, string> $dates
     */
    public static function validateCustomDateWindow(array $dates): string
    {
        if (count($dates) > self::AUTO_CUSTOM_DATE_MAX_COUNT) {
            return '自定义日期最多选择60天';
        }
        $times = [];
        foreach ($dates as $day) {
            $time = strtotime($day . ' 00:00:00');
            if ($time === false) {
                return '自定义日期格式不正确';
            }
            $times[] = $time;
        }
        if ($times === []) {
            return '';
        }
        $span = (int)round((max($times) - min($times)) / 86400);
        if ($span > self::AUTO_CUSTOM_DATE_MAX_SPAN_DAYS - 1) {
            return '自定义日期跨度不能超过90天';
        }
        $latest = strtotime(date('Y-m-d') . ' 00:00:00') + (self::AUTO_CUSTOM_DATE_MAX_SPAN_DAYS - 1) * 86400;
        if (max($times) > $latest) {
            return '自定义日期不能超过未来90天';
        }
        return '';
    }
}
