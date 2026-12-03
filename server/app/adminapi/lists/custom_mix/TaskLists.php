<?php

declare(strict_types=1);

namespace app\adminapi\lists\custom_mix;

use app\adminapi\lists\BaseAdminDataLists;
use app\common\enum\user\AccountLogEnum;
use app\common\lists\ListsSearchInterface;
use app\common\model\customMix\CustomMixSetting;
use app\common\model\customMix\CustomMixTask;
use app\common\model\customMix\CustomMixTemplate;
use app\common\model\ModelConfig;
use app\common\model\user\User;
use app\common\model\user\UserTokensLog;
use app\common\service\FileService;

/**
 * 自定义混剪成片记录（后台）
 */
class TaskLists extends BaseAdminDataLists implements ListsSearchInterface
{
    public function setSearch(): array
    {
        return [];
    }

    public function lists(): array
    {
        $rows = $this->query()
            ->order('id', 'desc')
            ->limit($this->limitOffset, $this->limitLength)
            ->select()
            ->toArray();
        if ($rows === []) {
            return [];
        }

        $userIds = array_values(array_unique(array_map('intval', array_column($rows, 'user_id'))));
        $users = $userIds !== []
            ? User::whereIn('id', $userIds)->column('nickname', 'id')
            : [];

        $settingIds = array_values(array_unique(array_map('intval', array_column($rows, 'setting_id'))));
        $settingRows = $settingIds !== []
            ? CustomMixSetting::withTrashed()->whereIn('id', $settingIds)->field('id,template_id,task_id')->select()->toArray()
            : [];
        $settings = [];
        $billIds = [];
        foreach ($settingRows as $setting) {
            $sid = (int)$setting['id'];
            $settings[$sid] = (int)$setting['template_id'];
            $billIds[$sid] = (string)$setting['task_id'];
        }
        $templateIds = array_values(array_unique(array_values($settings)));
        $templates = $templateIds !== []
            ? CustomMixTemplate::withTrashed()->whereIn('id', $templateIds)->column('name', 'id')
            : [];
        $clipTaskIds = [];
        foreach ($rows as $item) {
            $tid = trim((string)($item['task_id'] ?? ''));
            if ($tid !== '') {
                $clipTaskIds[] = $tid;
            }
        }
        $billTaskIds = array_values(array_unique(array_filter($billIds)));
        $netByBillId = $this->netTokensByTaskId(array_values(array_unique(array_merge($billTaskIds, $clipTaskIds))));
        $unit = (float)ModelConfig::where('scene', 'custom_mix_video')->value('score');
        $taskCountBySetting = [];
        foreach ($rows as $item) {
            $sid = (int)$item['setting_id'];
            $taskCountBySetting[$sid] = ($taskCountBySetting[$sid] ?? 0) + 1;
        }

        foreach ($rows as &$row) {
            $settingId = (int)$row['setting_id'];
            $templateId = (int)($settings[$settingId] ?? 0);
            $row['nickname'] = (string)($users[(int)$row['user_id']] ?? '');
            $row['template_name'] = (string)($templates[$templateId] ?? '');
            $row['status'] = (int)$row['status'];
            $row['duration'] = (int)$row['duration'];
            $billNet = (float)($netByBillId[$billIds[$settingId] ?? ''] ?? 0);
            $clipNet = (float)($netByBillId[(string)($row['task_id'] ?? '')] ?? 0);
            $row['video_token'] = $this->formatVideoToken(
                (float)($row['video_token'] ?? 0),
                max($billNet, $clipNet),
                (int)($taskCountBySetting[$settingId] ?? 1),
                (int)$row['status'],
                (int)$row['duration'],
                $unit
            );
            $row['pic'] = $row['pic'] !== '' ? FileService::getFileUrl((string)$row['pic']) : '';
            $row['video_url'] = $row['video_result_url'] !== ''
                ? FileService::getFileUrl((string)$row['video_result_url'])
                : '';
            unset($row['video_result_url']);
        }
        unset($row);

        return $rows;
    }

    public function count(): int
    {
        return $this->query()->count();
    }

    private function query()
    {
        $query = CustomMixTask::where('id', '>', 0);
        $nickname = trim((string)($this->params['nickname'] ?? ''));
        if ($nickname !== '') {
            $userIds = User::whereLike('nickname', '%' . $nickname . '%')->column('id');
            $query->whereIn('user_id', $userIds !== [] ? $userIds : [0]);
        }
        $name = trim((string)($this->params['name'] ?? ''));
        if ($name !== '') {
            $query->whereLike('name', '%' . $name . '%');
        }
        $templateName = trim((string)($this->params['template_name'] ?? ''));
        if ($templateName !== '') {
            $templateIds = CustomMixTemplate::whereLike('name', '%' . $templateName . '%')->column('id');
            $settingIds = $templateIds === []
                ? []
                : CustomMixSetting::whereIn('template_id', $templateIds)->column('id');
            $query->whereIn('setting_id', $settingIds !== [] ? $settingIds : [0]);
        }
        if (isset($this->params['status']) && $this->params['status'] !== '') {
            $query->where('status', (int)$this->params['status']);
        }
        if (!empty($this->params['start_time']) && !empty($this->params['end_time'])) {
            $query->whereBetween('create_time', [
                strtotime((string)$this->params['start_time']),
                strtotime((string)$this->params['end_time']),
            ]);
        }
        return $query;
    }

    /**
     * @param array<int, string> $taskIds
     * @return array<string, float>
     */
    private function netTokensByTaskId(array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }
        $logs = UserTokensLog::where('change_type', AccountLogEnum::TOKENS_DEC_CUSTOM_MIX_VIDEO)
            ->where(function ($query) use ($taskIds) {
                $query->whereIn('task_id', $taskIds)->whereOr(function ($inner) use ($taskIds) {
                    $inner->whereIn('source_sn', $taskIds);
                });
            })
            ->field('task_id,source_sn,action,change_amount')
            ->select()
            ->toArray();
        $net = [];
        foreach ($logs as $log) {
            $tid = (string)(($log['task_id'] ?? '') !== '' ? $log['task_id'] : ($log['source_sn'] ?? ''));
            if ($tid === '') {
                continue;
            }
            $amount = (float)$log['change_amount'];
            if ((int)$log['action'] === AccountLogEnum::DEC) {
                $net[$tid] = ($net[$tid] ?? 0) + $amount;
            } else {
                $net[$tid] = ($net[$tid] ?? 0) - $amount;
            }
        }
        return $net;
    }

    private function formatVideoToken(float $stored, float $net, int $shareCount, int $status, int $duration, float $unit): string
    {
        if ($stored > 0) {
            return sprintf('%.2f', $stored);
        }
        $share = $shareCount > 1 ? $net / $shareCount : $net;
        if ($share > 0) {
            return sprintf('%.2f', $share);
        }
        if ($status === 3 && $duration > 0 && $unit > 0) {
            return sprintf('%.2f', ((int)ceil($duration / 60)) * $unit);
        }
        return '0';
    }
}
