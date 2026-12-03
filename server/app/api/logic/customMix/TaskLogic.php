<?php

namespace app\api\logic\customMix;

use app\api\logic\ApiLogic;
use app\api\logic\service\TokenLogService;
use app\common\enum\user\AccountLogEnum;
use app\common\logic\AccountLogLogic;
use app\common\model\customMix\CustomMixSetting;
use app\common\model\customMix\CustomMixTask;
use app\common\model\customMix\CustomMixTemplate;
use app\common\model\user\User;
use app\common\model\user\UserTokensLog;
use app\common\service\ConfigService;
use app\common\service\customMix\CustomMixImsBuilder;
use app\common\service\FileService;
use app\common\service\VideoInfoService;
use think\facade\Db;
use think\facade\Log;

class TaskLogic extends ApiLogic
{
    public const SCENE = 'custom_mix_video';

    public static function add(array $params): bool
    {
        $charged = false;
        $taskId = '';
        try {
            $oss = self::ossContext();
            $template = CustomMixTemplate::where('id', (int)($params['template_id'] ?? 0))
                ->where('status', 1)
                ->find();
            if ($template === null) {
                self::setError('模板不存在或已下架');
                return false;
            }
            $materials = [];
            foreach ((array)($params['materials'] ?? []) as $url) {
                $url = trim((string)$url);
                if ($url === '') {
                    continue;
                }
                $materials[] = self::replaceOssDomain($url, $oss['region'], $oss['bucket']);
            }
            $titles = [];
            foreach ((array)($params['title_lines'] ?? []) as $text) {
                $titles[] = trim((string)$text);
            }
            while ($titles !== [] && end($titles) === '') {
                array_pop($titles);
            }
            $titles = array_slice($titles, 0, CustomMixImsBuilder::MAX_TITLE_LINES);
            $count = (int)($params['count'] ?? $template['default_count']);
            $count = max(1, min(20, $count));
            $name = trim((string)($params['name'] ?? ''));
            if ($name === '') {
                $name = $template['name'] . date('mdHis');
            }
            $name = mb_substr($name, 0, 50);

            $durationSec = 0;
            if (isset($materials[0])) {
                try {
                    $info = (new VideoInfoService())->getInfo(FileService::getFileUrl($materials[0]), 20);
                    $durationSec = (int)ceil((float)($info['duration'] ?? 0));
                } catch (\Throwable $e) {
                    Log::write('自定义混剪读取视频时长失败 ' . $e->getMessage());
                }
            }

            $taskId = generate_unique_task_id();
            $mediaUrl = 'https://' . $oss['bucket'] . '.oss-' . $oss['region'] . '.aliyuncs.com/uploads/video/'
                . date('Ymd') . '/' . $taskId . '_{index}.mp4';
            $buildInput = [
                'materials' => $materials,
                'title_lines' => $titles,
                'count' => $count,
                'duration_sec' => $durationSec,
            ];
            if (array_key_exists('keep_original_audio', $params)) {
                $buildInput['keep_original_audio'] = (int)$params['keep_original_audio'] === 1 ? 1 : 0;
            }
            if (array_key_exists('read_titles', $params)) {
                $buildInput['read_titles'] = (int)$params['read_titles'] === 1 ? 1 : 0;
            }
            $built = CustomMixImsBuilder::build($template->toArray(), $buildInput, $mediaUrl, null, $taskId);

            $pic = 'static/images/creationRecord.jpg';
            foreach ($materials as $url) {
                if (!str_contains($url, 'mp4')) {
                    continue;
                }
                try {
                    $thumb = (new VideoInfoService())->commonVideoThumbnail([
                        'video_url' => FileService::getFileUrl($url),
                        'time' => 1.0,
                        'options' => ['quality' => 2],
                    ]);
                    if (!empty($thumb['result']) && !empty($thumb['url'])) {
                        $pic = $thumb['url'];
                    }
                } catch (\Throwable $e) {
                    Log::write('自定义混剪封面生成失败 ' . $e->getMessage());
                }
                break;
            }

            Db::startTrans();
            $setting = CustomMixSetting::create([
                'user_id' => self::$uid,
                'template_id' => (int)$template['id'],
                'name' => $name,
                'pic' => $pic,
                'task_id' => $taskId,
                'status' => 0,
                'video_count' => $count,
                'total_duration' => (int)$built['estimatedDurationSec'],
                'speech_texts' => $titles,
                'materials' => $materials,
                'input_config' => json_encode($built['inputConfig'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'editing_config' => json_encode($built['editingConfig'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'output_config' => json_encode($built['outputConfig'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'create_time' => time(),
                'update_time' => time(),
            ]);

            $request = [
                'InputConfig' => $setting['input_config'],
                'EditingConfig' => $setting['editing_config'],
                'OutputConfig' => $setting['output_config'],
                'region' => $oss['region'],
                'duration' => (int)$built['estimatedDurationSec'],
                'count' => $count,
                'task_id' => $taskId,
                'user_id' => self::$uid,
                'now' => time(),
            ];
            $result = self::submit($request);
            $charged = true;
            $jobId = $result['data']['body']['JobId'] ?? '';
            if ($jobId === '') {
                throw new \Exception('成片任务提交失败');
            }
            $unit = (float)\app\common\model\ModelConfig::where('scene', self::SCENE)->value('score', 0);
            $points = self::prepaidMinutes((int)$request['duration'], $count) * $unit;
            $share = sprintf('%.2f', $count > 0 ? ($points / $count) : $points);
            for ($i = 0; $i < $count; $i++) {
                CustomMixTask::create([
                    'user_id' => self::$uid,
                    'setting_id' => $setting->id,
                    'task_id' => generate_unique_task_id(),
                    'name' => $name . '_' . ($i + 1),
                    'pic' => $pic,
                    'status' => 0,
                    'msg' => implode("\n", $titles),
                    'width' => (string)$built['width'],
                    'height' => (string)$built['height'],
                    'video_token' => $share,
                    'create_time' => time(),
                    'update_time' => time(),
                ]);
            }
            CustomMixSetting::update([
                'status' => 2,
                'result_id' => $jobId,
                'update_time' => time(),
            ], ['id' => $setting->id]);
            Db::commit();
            self::$returnData = [
                'id' => $setting->id,
                'task_id' => $taskId,
                'name' => $name,
            ];
            return true;
        } catch (\think\exception\HttpResponseException $e) {
            Db::rollback();
            if ($charged && $taskId !== '') {
                AccountLogLogic::refundTaskOnce(self::$uid, AccountLogEnum::TOKENS_DEC_CUSTOM_MIX_VIDEO, $taskId);
            }
            throw $e;
        } catch (\Throwable $e) {
            Db::rollback();
            if ($charged && $taskId !== '') {
                AccountLogLogic::refundTaskOnce(self::$uid, AccountLogEnum::TOKENS_DEC_CUSTOM_MIX_VIDEO, $taskId);
            }
            self::setError($e->getMessage() !== '' ? $e->getMessage() : '成片任务提交失败');
            return false;
        }
    }

    public static function lists(int $page, int $size): array
    {
        $count = CustomMixSetting::where('user_id', self::$uid)->count();
        $lists = CustomMixSetting::where('user_id', self::$uid)
            ->order('id', 'desc')
            ->page($page, $size)
            ->select()
            ->toArray();
        foreach ($lists as &$item) {
            $item['tasks'] = CustomMixTask::where('setting_id', $item['id'])->order('id', 'asc')->select()->toArray();
        }
        unset($item);
        return ['count' => $count, 'lists' => $lists];
    }

    public static function detail(int $id): bool
    {
        $row = CustomMixSetting::where('id', $id)->where('user_id', self::$uid)->find();
        if ($row === null) {
            self::setError('任务不存在');
            return false;
        }
        $data = $row->toArray();
        $data['tasks'] = CustomMixTask::where('setting_id', $id)->order('id', 'asc')->select()->toArray();
        self::$returnData = $data;
        return true;
    }

    public static function checkTaskStatus(): bool
    {
        $inProgress = CustomMixSetting::where('status', 2)
            ->where('result_id', '<>', '')
            ->order('id', 'asc')
            ->limit(20)
            ->select()
            ->toArray();
        $recover = CustomMixSetting::where('status', 4)
            ->where('success_num', 0)
            ->where('result_id', '<>', '')
            ->where('create_time', '>', time() - 172800)
            ->order('id', 'desc')
            ->limit(10)
            ->select()
            ->toArray();
        $byId = [];
        foreach (array_merge($inProgress, $recover) as $row) {
            $byId[(int)$row['id']] = $row;
        }
        if ($byId === []) {
            return true;
        }
        $oss = self::ossContext(false);
        if ($oss === null) {
            return false;
        }
        foreach ($byId as $setting) {
            self::syncOne($setting, $oss['region']);
        }
        return true;
    }

    public static function resyncByTaskId(string $taskId): bool
    {
        $row = CustomMixSetting::where('task_id', $taskId)->whereNull('delete_time')->find();
        if ($row === null) {
            return false;
        }
        $oss = self::ossContext(false);
        if ($oss === null) {
            return false;
        }
        self::syncOne($row->toArray(), $oss['region']);
        return true;
    }

    private static function syncOne(array $setting, string $region): void
    {
        $priorStatus = (int)($setting['status'] ?? 0);
        $age = self::settingAgeSec($setting);
        $result = \app\common\service\ToolsService::CustomMix()->status([
            'result_id' => $setting['result_id'],
            'task_id' => $setting['task_id'],
            'region' => $region,
        ]);
        if (empty($result) || (int)($result['code'] ?? 0) !== 10000) {
            if ($priorStatus === 2 && $age >= 86400) {
                self::failAll($setting, '生成超时');
            }
            return;
        }
        $data = $result['data'] ?? [];
        if ((int)($data['statusCode'] ?? 0) !== 200) {
            return;
        }
        $job = $data['body']['EditingBatchJob'] ?? [];
        $status = $job['Status'] ?? '';
        if ($status === 'Init') {
            if ($priorStatus === 2 && $age >= 7200) {
                self::failAll($setting, '生成超时');
            }
            return;
        }
        if ($status === 'Failed') {
            if ($priorStatus === 2) {
                $extend = json_decode($job['Extend'] ?? '', true);
                self::failAll($setting, self::remarkMessage((string)($extend['ErrorMessage'] ?? '')));
            }
            return;
        }
        if ($status !== 'Finished') {
            if ($priorStatus === 2 && $age >= 86400) {
                self::failAll($setting, '生成超时');
            }
            return;
        }
        $jobs = $job['SubJobList'] ?? [];
        $tasks = CustomMixTask::where('setting_id', $setting['id'])->order('id', 'asc')->select();
        $success = 0;
        $error = 0;
        $actualMinutes = 0;
        $index = 0;
        $unit = (float)\app\common\model\ModelConfig::where('scene', self::SCENE)->value('score', 0);
        foreach ($jobs as $sub) {
            $task = $tasks[$index] ?? null;
            $index++;
            if ($task === null) {
                continue;
            }
            $subStatus = $sub['Status'] ?? '';
            if (in_array($subStatus, ['Init', 'Processing', 'Waiting'], true)) {
                return;
            }
            if ($subStatus === 'Success') {
                $duration = (int)($sub['Duration'] ?? 0);
                $mediaUrl = (string)($sub['MediaURL'] ?? '');
                $actualMinutes += (int)ceil($duration / 60);
                $task->save([
                    'status' => 3,
                    'result_id' => (string)($sub['MediaId'] ?? ''),
                    'duration' => $duration,
                    'video_result_url' => self::returnFileUrl($mediaUrl),
                    'video_token' => sprintf('%.2f', ((int)ceil($duration / 60)) * $unit),
                    'remark' => '',
                    'update_time' => time(),
                ]);
                $success++;
            } else {
                $task->save([
                    'status' => 2,
                    'video_token' => '0',
                    'remark' => self::remarkMessage((string)($sub['ErrorMessage'] ?? '')),
                    'update_time' => time(),
                ]);
                $error++;
            }
        }
        $parent = 3;
        if ($success === 0) {
            $parent = 4;
        } elseif ($error > 0) {
            $parent = 5;
        }
        CustomMixSetting::update([
            'status' => $parent,
            'success_num' => $success,
            'error_num' => $error,
            'update_time' => time(),
        ], ['id' => $setting['id']]);

        $userId = (int)$setting['user_id'];
        $typeId = AccountLogEnum::TOKENS_DEC_CUSTOM_MIX_VIDEO;
        $taskId = (string)$setting['task_id'];
        if ($success === 0) {
            if ($priorStatus === 2) {
                AccountLogLogic::refundTaskOnce($userId, $typeId, $taskId);
            }
            return;
        }
        if ($priorStatus === 4) {
            self::rechargeAfterMisrefund($setting);
        }
        $unit = (float)\app\common\model\ModelConfig::where('scene', self::SCENE)->value('score', 0);
        $prepaidMinutes = self::prepaidMinutes((int)$setting['total_duration'], (int)($setting['video_count'] ?? 1));
        if ($prepaidMinutes === $actualMinutes || $unit <= 0) {
            return;
        }
        $chargeCount = UserTokensLog::where('user_id', $userId)->where('change_type', $typeId)->where('action', 2)->where('task_id', $taskId)->count();
        $refundCount = UserTokensLog::where('user_id', $userId)->where('change_type', $typeId)->where('action', 1)->where('task_id', $taskId)->count();
        if ($refundCount >= $chargeCount) {
            return;
        }
        $cost = (float)UserTokensLog::where('user_id', $userId)->where('change_type', $typeId)->where('task_id', $taskId)->where('action', 2)->value('change_amount');
        if ($prepaidMinutes < $actualMinutes) {
            $points = ($actualMinutes - $prepaidMinutes) * $unit;
            $teamId = \app\common\service\TeamBillingService::deductByOriginalLog($userId, $points, $typeId, $taskId);
            AccountLogLogic::recordUserTokensLog(true, $userId, $typeId, $points, $taskId, [
                '扣费项目' => '自定义新闻体差额补扣',
                '算力单价' => $unit,
                '原扣' => $cost,
                '补扣' => $points,
            ], $teamId);
        } else {
            $points = ($prepaidMinutes - $actualMinutes) * $unit;
            AccountLogLogic::recordUserTokensLog(false, $userId, $typeId, $points, $taskId, [
                '退费项目' => '自定义新闻体差额返还',
                '算力单价' => $unit,
                '原扣' => $cost,
                '退费' => $points,
            ]);
        }
    }

    /**
     * 成片已成功但曾被误标失败并退费时，按提交预估时长补扣一笔。
     */
    private static function settingAgeSec(array $setting): int
    {
        $raw = $setting['create_time'] ?? 0;
        if (is_numeric($raw)) {
            $ts = (int)$raw;
            if ($ts > 946684800) {
                return max(0, time() - $ts);
            }
        }
        if (is_string($raw) && trim($raw) !== '') {
            $ts = strtotime($raw);
            if ($ts !== false && $ts > 0) {
                return max(0, time() - $ts);
            }
        }
        return 0;
    }

    private static function rechargeAfterMisrefund(array $setting): void
    {
        $userId = (int)$setting['user_id'];
        $taskId = (string)$setting['task_id'];
        $typeId = AccountLogEnum::TOKENS_DEC_CUSTOM_MIX_VIDEO;
        $chargeCount = UserTokensLog::where('user_id', $userId)->where('change_type', $typeId)->where('task_id', $taskId)->where('action', AccountLogEnum::DEC)->count();
        $refundCount = UserTokensLog::where('user_id', $userId)->where('change_type', $typeId)->where('task_id', $taskId)->where('action', AccountLogEnum::INC)->count();
        if ($refundCount === 0 || $chargeCount > $refundCount) {
            return;
        }
        $minutes = self::prepaidMinutes((int)$setting['total_duration'], (int)($setting['video_count'] ?? 1));
        $unit = (float)\app\common\model\ModelConfig::where('scene', self::SCENE)->value('score', 0);
        if ($unit <= 0) {
            return;
        }
        $points = $minutes * $unit;
        User::userTokensChange($userId, $points);
        AccountLogLogic::recordUserTokensLog(true, $userId, $typeId, $points, $taskId, [
            '扣费项目' => '自定义新闻体',
            '算力单价' => $unit,
            '实际消耗算力' => $points,
            '备注' => '误失败回收后补扣',
        ]);
    }

    private static function failAll(array $setting, string $remark): void
    {
        if ((int)($setting['status'] ?? 0) !== 2) {
            return;
        }
        CustomMixTask::where('setting_id', $setting['id'])->where('status', '<>', 3)->update([
            'status' => 2,
            'video_token' => '0',
            'remark' => $remark,
            'update_time' => time(),
        ]);
        $error = CustomMixTask::where('setting_id', $setting['id'])->where('status', 2)->count();
        CustomMixSetting::update([
            'status' => 4,
            'error_num' => $error,
            'update_time' => time(),
        ], ['id' => $setting['id']]);
        AccountLogLogic::refundTaskOnce((int)$setting['user_id'], AccountLogEnum::TOKENS_DEC_CUSTOM_MIX_VIDEO, (string)$setting['task_id']);
    }

    /** 每条成片按分钟向上取整后再乘条数，避免 2 条 30 秒被合成 1 分钟预扣、结算再补扣。 */
    private static function prepaidMinutes(int $totalDurationSec, int $count): int
    {
        $count = max(1, $count);
        $clipSec = (int)max(1, (int)round($totalDurationSec / $count));
        return (int)ceil($clipSec / 60) * $count;
    }

    private static function submit(array $request): array
    {
        $count = max(1, (int)($request['count'] ?? 1));
        $minutes = self::prepaidMinutes((int)$request['duration'], $count);
        $unit = TokenLogService::checkToken((int)$request['user_id'], self::SCENE, $minutes);
        $response = \app\common\service\ToolsService::CustomMix()->create($request);
        Log::write('自定义混剪提交 ' . json_encode($response, JSON_UNESCAPED_UNICODE));
        if ((int)($response['code'] ?? 0) !== 10000) {
            $message = trim((string)($response['message'] ?? $response['msg'] ?? ''));
            if (is_array($response['data'] ?? null)) {
                $nested = trim((string)($response['data']['message'] ?? $response['data']['msg'] ?? $response['data']['error'] ?? ''));
                if ($nested !== '' && $nested !== $message) {
                    $message = $message === '' ? $nested : ($message . '：' . $nested);
                }
            }
            if ($message === '') {
                $message = '成片任务提交失败';
            }
            throw new \Exception($message);
        }
        $points = $minutes * $unit;
        if ($points > 0) {
            User::userTokensChange((int)$request['user_id'], $points);
            AccountLogLogic::recordUserTokensLog(true, (int)$request['user_id'], AccountLogEnum::TOKENS_DEC_CUSTOM_MIX_VIDEO, $points, (string)$request['task_id'], [
                '扣费项目' => '自定义新闻体',
                '算力单价' => $unit,
                '成片条数' => $count,
                '实际消耗算力' => $points,
            ]);
        }
        return $response;
    }

    private static function ossContext(bool $throw = true): ?array
    {
        $default = ConfigService::get('storage', 'default', 'local');
        $config = ConfigService::get('storage', 'aliyun');
        $region = '';
        if ($default === 'aliyun' && !empty($config['Location']) && !empty($config['bucket'])) {
            foreach (['cn-beijing', 'cn-hangzhou', 'cn-shenzhen', 'cn-shanghai'] as $item) {
                if (str_contains((string)$config['Location'], $item)) {
                    $region = $item;
                    break;
                }
            }
        }
        if ($region === '') {
            if ($throw) {
                throw new \Exception($default !== 'aliyun' ? '该功能仅限开启阿里云oss后使用' : '仅限华东2（上海）、华北2（北京）、华东1（杭州）、华南1（深圳）区域的oss才可使用');
            }
            return null;
        }
        return ['region' => $region, 'bucket' => $config['bucket']];
    }

    public static function replaceOssDomain(string $url, string $ossRegion, string $ossBucket): string
    {
        $pos = strpos($url, 'uploads');
        if ($pos === false) {
            return $url;
        }
        $region = str_starts_with($ossRegion, 'oss-') ? substr($ossRegion, 4) : $ossRegion;
        $host = $ossBucket . '.oss-' . $region . '.aliyuncs.com';
        $current = parse_url($url, PHP_URL_HOST);
        if (is_string($current) && strcasecmp($current, $host) === 0) {
            return $url;
        }
        return 'https://' . $host . '/' . substr($url, $pos);
    }

    public static function returnFileUrl(string $url): string
    {
        $pos = strpos($url, 'uploads');
        if ($pos === false) {
            return $url;
        }
        return substr($url, $pos);
    }

    public static function remarkMessage(string $message): string
    {
        if (str_contains($message, 'The prefix of the specified')) {
            return '仅支持阿里云存储的素材';
        }
        if (str_contains($message, 'AccessDenied')) {
            return '阿里云oss拒绝访问，请检查oss设置';
        }
        return '系统繁忙，视频生成失败，请稍后重试';
    }
}
