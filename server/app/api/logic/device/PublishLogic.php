<?php

namespace app\api\logic\device;

use app\common\model\sv\SvDeviceTask;
use think\facade\Db;
use app\api\logic\sv\SvBaseLogic;
use app\common\model\sv\SvPublishSetting;
use app\common\model\sv\SvPublishSettingAccount;
use app\common\model\sv\SvPublishSettingDetail;
use app\common\model\sv\SvAccount;
use app\common\model\sv\SvDevice;
use app\common\service\FileService;
use app\common\model\sv\SvDeviceRpa;
use app\common\model\wechat\AiWechat;
use app\common\model\shanjian\ShanjianVideoSetting;
use app\common\model\shanjian\ShanjianVideoTask;
use app\common\model\sv\SvMatrixMediaSetting;
use app\common\enum\DeviceEnum;
use app\common\service\ManualTaskSwitchService;
use Channel\Client as ChannelClient;

/**
 * PublishLogic
 * @desc 任务发布计划
 * @author Qasim
 */
class PublishLogic extends SvBaseLogic
{

    protected static $interval = 3600; //视频发布间隔时间（秒）

    /**
     * 手动发布视频号账号开关校验。
     * sph_publish 关闭时,任何 type=1(视频号)的账号都不允许创建/编辑发布任务。
     */
    private static function assertSphPublishAllowed(array $params): void
    {
        if (ManualTaskSwitchService::isEnabled(ManualTaskSwitchService::SPH_PUBLISH)) {
            return;
        }
        $accounts = $params['accounts'] ?? [];
        if (is_string($accounts)) {
            $accounts = json_decode($accounts, true) ?: [];
        }
        if (!is_array($accounts)) {
            return;
        }
        foreach ($accounts as $a) {
            if ((int)($a['type'] ?? 0) === DeviceEnum::ACCOUNT_TYPE_SPH) {
                throw new \Exception(ManualTaskSwitchService::disabledMessage());
            }
        }
    }

    /**
     * @desc 添加任务发布计划
     * @param array $params
     * @return bool
     */
    public static function add(array $params)
    {

        // 启动事务
        Db::startTrans();
        try {
            $params['user_id'] = self::$uid;

            self::assertSphPublishAllowed($params);

            $is_overlap = $params['task_exec_type'] ?? 0;
            if ((int)$is_overlap === 1) {
                // 立即执行=覆盖同设备即将开始/进行中的任务。GEO 等入口常只传
                // task_exec_type=1、task_ids=[]，若不补查冲突 ID，旧任务会继续待执行。
                \app\api\logic\device\TaskLogic::updateTaskStatusByIds(self::resolveOverwriteTaskIds($params));

                $timeConfigs = $params['time_config'];
                foreach ($timeConfigs as $ck => $config) {
                    foreach ($config['times'] as $tk => $time) {
                        if ((int)$time === 1 && strpos($time, ':') === false) {
                            $st = date('H:i', time() + 60);
                            $et = date('H:i', (time() + 1800));
                            if (isset($config['times'][$tk + 1])) {
                                list($nst, $net) = explode('-', $config['times'][$tk + 1]);
                                $_et = str_replace(':', '', $et);
                                $_nst = str_replace(':', '', $nst);
                                if ($_et > $_nst) {
                                    $et = $nst;

                                    // $dst = strtotime($config['date'] . ' ' . $st);
                                    // $det = strtotime($config['date'] . ' ' . $et);
                                    // if(($det - $dst) < 1200){
                                    //     throw new \Exception('发布时间间隔不能小于20分钟');
                                    // }
                                }
                            }
                            $config['times'][$tk] = $st . '-' . $et;
                        }
                    }
                    $timeConfigs[$ck] = $config;
                }
                $params['time_config'] = $timeConfigs;
                unset($params['task_ids']);
            }
            //print_r($params);die;

            self::checkAutoDevice($params);
            self::checkPublishTime($params);
            if (isset($params['accounts']) && is_array($params['accounts'])) {
                $params['accounts'] = json_encode($params['accounts'], JSON_UNESCAPED_UNICODE);
            }

            if (isset($params['publish_json']) && is_array($params['publish_json'])) {
                $params['publish_json'] = json_encode($params['publish_json'], JSON_UNESCAPED_UNICODE);
            }

            $params['video_setting_id'] = $params['video_setting_id'] ?? 0;
            $params['matrix_media_setting_id'] = $params['matrix_media_setting_id'] ?? 0;
            $params['task_type'] = 3;
            $params['publish_frep'] = $params['publish_frep'] ?? 2;
            $params['publish_start'] = min(array_column($params['time_config'], 'date'));
            $params['publish_end'] = max(array_column($params['time_config'], 'date'));
            $params['type'] = 0;

            if (isset($params['time_config']) && is_array($params['time_config'])) {
                $params['time_config'] = json_encode($params['time_config'], JSON_UNESCAPED_UNICODE);
            }
            //print_r($params);die;
            // 添加
            $publish = SvPublishSetting::create($params);
            if (!$publish->isEmpty()) {
                if (!isset($params['accounts'])) {
                    //创建空任务
                    SvPublishSettingAccount::create([
                        'publish_id' => $publish->id,
                        'user_id' => self::$uid,
                        'name' => $params['name'],
                        'published_count' => 0,
                        'video_setting_id' => $params['video_setting_id'],
                        'matrix_media_setting_id' => $params['matrix_media_setting_id'],
                        'media_type' => $params['media_type'],
                        'poi' => $params['poi'] ?? '',
                        'publish_start' => $params['publish_start'] ?? date('Y-m-d', time()),
                        'publish_end' => $params['publish_end'] ?? date('Y-m-d', time()),
                        'status' => 0,
                        'created_time' => time(),
                    ]);
                } else {
                    self::batchPushlishAccount($publish, $params);
                }
            }
            // 提交事务
            Db::commit();
            self::$returnData = $publish->toArray();
            return true;
        } catch (\Exception $e) {
            // 回滚事务
            Db::rollback();
            // print_r($e->__toString());
            // die;
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @desc 更新任务发布计划
     * @param array $params
     * @return bool
     */
    public static function update(array $params)
    {

        Db::startTrans();
        try {
            // 检查任务发布计划是否存在
            $publish = SvPublishSetting::where('id', $params['id'])->where('user_id', self::$uid)->findOrEmpty();
            if ($publish->isEmpty()) {
                self::setError('任务不存在');
                return false;
            }
            self::assertSphPublishAllowed($params);
            //查询任务明细是否存在
            $publishDetial = SvPublishSettingDetail::where('publish_id', $params['id'])->where('user_id', self::$uid)->findOrEmpty();
            if (!$publishDetial->isEmpty() && $publishDetial['status'] !== 0) {
                self::setError('任务正在执行中，不能修改');
                return false;
            }

            if (is_array($params['accounts'])) {
                $params['accounts'] = json_encode($params['accounts'], JSON_UNESCAPED_UNICODE);
            }
            if (is_array($params['time_config'])) {
                $params['time_config'] = json_encode($params['time_config'], JSON_UNESCAPED_UNICODE);
            }

            $params['publish_start'] = date('Y-m-d', strtotime('+1 day'));
            $params['update_time'] = time();
            // 更新
            SvPublishSetting::where('id', $publish->id)->update($params);
            SvPublishSettingAccount::where('publish_id', $publish->id)->select()->delete();
            SvPublishSettingDetail::where('publish_id', $publish->id)->select()->delete();
            self::batchPushlishAccount($publish, $params);
            Db::commit();
            self::$returnData = $publish->refresh()->toArray();
            return true;
        } catch (\Exception $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * 立即执行时收集要覆盖的设备任务 ID。
     * 前端可能已通过 /device.task/check 传入 task_ids；为空时按账号设备
     * 在「现在 ~ 30 分钟」窗口补查（立即槽位从 now+1min 才开始，零宽度窗口会漏）。
     */
    private static function resolveOverwriteTaskIds(array $params): array
    {
        $taskIds = $params['task_ids'] ?? [];
        if (!is_array($taskIds)) {
            $taskIds = [];
        }
        $taskIds = array_values(array_filter(array_map('intval', $taskIds), static function ($id) {
            return $id > 0;
        }));

        $accounts = $params['accounts'] ?? [];
        if (is_string($accounts)) {
            $accounts = json_decode($accounts, true) ?: [];
        }
        $accNos = [];
        if (is_array($accounts)) {
            foreach ($accounts as $a) {
                $acc = trim((string)($a['account'] ?? ''));
                if ($acc !== '') {
                    $accNos[] = $acc;
                }
            }
        }
        $accNos = array_values(array_unique($accNos));
        if ($accNos) {
            $deviceCodes = array_values(array_unique(array_filter(
                SvAccount::where('account', 'in', $accNos)->column('device_code')
            )));
            if ($deviceCodes) {
                [, , $found] = TaskLogic::checkTaskExecTime($deviceCodes, time(), time() + 1800);
                foreach ((array)$found as $id) {
                    $id = (int)$id;
                    if ($id > 0) {
                        $taskIds[] = $id;
                    }
                }
            }
        }
        return array_values(array_unique($taskIds));
    }

    private static function checkPublishTime($params)
    {
        try {
            if (isset($params['custom_date']) && !empty($params['custom_date'])) {
                foreach ($params['time_config'] as $config) {
                    if (count($config['times']) != (int)$params['publish_frep']) {
                        throw new \Exception('任务执行时间区间数量与发布频率不一致');
                    }
                }
            }

            $is_overlap = $params['task_exec_type'] ?? 0;


            $accounts = $params['accounts'] ?? [];
            $mediaSettings = SvMatrixMediaSetting::where('id',  $params['matrix_media_setting_id'])->where('user_id', self::$uid)->select()->toArray();
            if (empty($mediaSettings)) {
                throw new \Exception('视频任务不存在');
            }
            $mediaCount = array_sum(array_column($mediaSettings, 'media_count'));
            // 实现媒体分配逻辑
            $allocatedAccounts = self::allocateMediaToAccounts($accounts, null, $mediaCount);
            //            print_r($allocatedAccounts);die;
            foreach ($allocatedAccounts as $account) {
                if ($account['count'] == 0) {
                    continue;
                }
                $days = ceil($account['count'] / $params['publish_frep']);
                $times = \app\api\logic\device\TaskLogic::getTimes($params['time_config'], date('Y-m-d', time()), $days, $params['custom_date'] ?? [], 1);
                $find = SvAccount::where('account', $account['account'])->where('user_id', self::$uid)->limit(1)->find()->toArray();
                $account = array_merge($account, $find);
                foreach ($times as $index => $time) {
                    if ($index == 0 && (int)$is_overlap === 1) {
                        continue;
                    }
                    list($isOverlap, $lap) = \app\api\logic\device\TaskLogic::isTaskTimeOverlapping($account['device_code'], DeviceEnum::TASK_TYPE_PUBLISH, $time['start_time'], $time['end_time'], self::$uid);
                    if (!$isOverlap) {
                        $timeMsg = "【" . date('Y-m-d H:i', $lap['start_time']) . "-" . date('Y-m-d H:i', $lap['end_time']) . "】";
                        $msg = "您在{$timeMsg}的【" . DeviceEnum::getAccountTypeDesc($lap['account_type']) . DeviceEnum::getTaskTypeDesc($lap['task_type'])  . "】与当前所选时间冲突";
                        throw new \Exception($msg);
                    }
                }
            }
        } catch (\Throwable $th) {
            throw new \Exception($th->getMessage());
        }
    }

    private static function batchPushlishAccount($publish, $params)
    {
        try {
            //print_r($params);die;
            $time_config = json_decode($params['time_config'], true);
            $accounts = json_decode($params['accounts'], true);
            $accountTypes = array_count_values(array_column($accounts, 'type'));
            $mediaSettings = SvMatrixMediaSetting::where('id',  $params['matrix_media_setting_id'])->where('user_id', self::$uid)->findOrEmpty();
            if ($mediaSettings->isEmpty()) {
                return;
            }
            $mediaCount = $mediaSettings->media_count;
            // 实现媒体分配逻辑
            $allocatedAccountsByMate = self::allocateMediaToAccounts($accounts, $accountTypes, $mediaCount);

            $tmp = $time_config[0];
            $stDate = $tmp['date'] ?? date('Y-m-d', time());
            $stTime = explode('-', $tmp['times'][0]);

            $media_urls = json_decode($mediaSettings['media_url'], true);
            $copywritings = json_decode($mediaSettings['copywriting'], true);

            $allocations = self::allocateAllToTimeSlots($time_config, $allocatedAccountsByMate, $media_urls, $copywritings);
            foreach ($allocations as $timeKey => $allocation) {
                if(empty($allocation['accounts'])){
                    continue;
                }
                $media = $allocation['media'];
                $copywriting = $allocation['copywriting'];
                foreach ($allocation['accounts'] as $ai => $account) {
                    if ($account['count'] == 0) {
                        continue;
                    }
                    $_timeKey = explode(' ', $timeKey);
                    $date = $_timeKey[0];
                    list($st, $et) = explode('-', $_timeKey[1]);
                    $startStr = strtotime(date('Y-m-d H:i:s', strtotime($date . ' ' . trim($st))));
                    $endStr   = strtotime(date('Y-m-d H:i:s', strtotime($date . ' ' . trim($et))));
                    $find = SvAccount::where('account', $account['account'])->where('type', $account['type'])->where('user_id', self::$uid)->limit(1)->findOrEmpty();
                    if ($find->isEmpty()) {
                        throw new \Exception('帐号不存在');
                    }
                    $find = $find->toArray();
                    $account = array_merge($account, $find);
                    $pubAccount =  SvPublishSettingAccount::create([
                        'publish_id' => $publish->id,
                        'user_id' => self::$uid,
                        'task_type' => 3,
                        'name' => $params['name'],
                        'account' => $account['account'],
                        'account_type' => $account['type'],
                        'nickname' => $account['nickname'],
                        'avatar' => $account['avatar'],
                        'device_code' => $account['device_code'],
                        'matrix_media_setting_id' => $params['matrix_media_setting_id'],
                        'video_setting_id' => 0,
                        'poi' => $params['poi'] ?? '',
                        'media_type' => $params['media_type'],
                        'publish_start' => min(array_column($time_config, 'date')),
                        'publish_end' => max(array_column($time_config, 'date')),
                        'next_publish_time' => $account['publish_time'],  //视频发布时间
                        'count' => $account['count'],
                        'published_count' => 0,
                        'status' => 0,
                        'scene' => $params['scene'],
                        'created_time' => time(),
                    ]);

                    $detail = SvPublishSettingDetail::where('publish_id', $publish->id)
                        ->where('publish_account_id', $pubAccount->id)
                        ->where('user_id', $account['user_id'])
                        ->where('task_type', 3)
                        ->where('account', $account['account'])
                        ->where('publish_time', $account['publish_time'])
                        ->find();
                    if (empty($detail)) {
                        $detailData = [
                            'publish_id' => $publish->id,
                            'publish_account_id' => $pubAccount->id,
                            'video_task_id' => 0, //视频任务id，关联sv_video_tas
                            'matrix_media_setting_id' => $params['matrix_media_setting_id'],
                            'user_id' => $account['user_id'],
                            'account' => $account['account'],
                            'account_type' => $account['type'],
                            'device_code' => $account['device_code'],
                            'material_id' => 0,
                            'material_type' => $mediaSettings['media_type'],
                            'material_url' => (int)$mediaSettings['media_type'] === 1 ? self::_getMaterialUrl($media['url'][1]) : self::_getMaterialUrl($media['url']),
                            'material_title' => $copywriting['title'],
                            'material_tag' => implode(',', $copywriting['topic']),
                            'pic' => $media['url'][0] ?? '',
                            'poi' => $params['poi'] ?? '',
                            'scene' => $params['scene'],
                            'material_subtitle' => $copywriting['content'],
                            'task_id' => generate_unique_task_id(),
                            'sub_task_id' => time() . rand(100, 999),
                            'platform' => $account['type'],
                            'status' => 0,
                            'publish_time' => $account['publish_time'],
                            'create_time' => time(),
                            'task_type' => 3
                        ];
                        $add = SvPublishSettingDetail::create($detailData);
                        $task_name = $params['media_type'] == 1 ? '矩阵自动发视频' : '矩阵自动发图文';

                        SvDeviceTask::create([
                            'user_id' => self::$uid,
                            'device_code' => $pubAccount->device_code,
                            'task_type' => DeviceEnum::TASK_TYPE_PUBLISH,
                            'account' => $account['account'],
                            'account_type' => $account['type'],
                            'nickname' => $account['nickname'],
                            'avatar' => $account['avatar'],
                            'task_name' => $task_name,
                            'status' => 0,
                            'day' => date('Y-m-d', $startStr),
                            'time_config' => json_encode(array($_timeKey[1]), JSON_UNESCAPED_UNICODE),
                            'start_time' => $startStr,
                            'end_time' => $endStr,
                            'sub_task_id' => $pubAccount->id,
                            'sub_data_id' => $add->id,
                            'task_scene' => DeviceEnum::AUTO_TASK_SCENE_CONTENT_PUBLISH,
                            'source' => DeviceEnum::TASK_SOURCE_PUBLISH, //sv_publish_setting_account
                            'create_time' => time(),
                        ]);
                        \app\api\logic\device\TaskLogic::updateWechatRpaTaskTime($pubAccount->device_code, $startStr);
                    }



                    //$pubAccount->refresh();
                    //self::setPublishDetail($pubAccount->id);
                }
            }
        } catch (\Throwable $th) {
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }


    private static function batchPushlishAccount1($publish, $params)
    {
        try {
            //print_r($params);die;
            $time_config = json_decode($params['time_config'], true);
            $accounts = json_decode($params['accounts'], true);
            $accountTypes = array_count_values(array_column($accounts, 'type'));
            $mediaSettings = SvMatrixMediaSetting::where('id',  $params['matrix_media_setting_id'])->where('user_id', self::$uid)->select()->toArray();
            if (empty($mediaSettings)) {
                return;
            }
            $mediaCount = array_sum(array_column($mediaSettings, 'media_count'));
            // 实现媒体分配逻辑
            $allocatedAccounts = self::allocateMediaToAccounts($accounts, $accountTypes, $mediaCount);
            $tmp = $time_config[0];
            $stDate = $tmp['date'] ?? date('Y-m-d', time());
            $stTime = explode('-', $tmp['times'][0]);
            $nextPublishTime = date('Y-m-d H:i:s', strtotime($stDate . ' ' . $stTime[0]));


            $allTaskInstall = [];
            foreach ($allocatedAccounts as $key => $account) {
                if ($account['count'] == 0) {
                    continue;
                }

                $days = ceil($account['count'] / $params['publish_frep']);
                $times = \app\api\logic\device\TaskLogic::getTimes($time_config, date('Y-m-d', time()), $days, $params['custom_date'] ?? [], 1);
                $find = SvAccount::where('account', $account['account'])->where('type', $account['type'])->where('user_id', self::$uid)->limit(1)->findOrEmpty();
                if ($find->isEmpty()) {
                    throw new \Exception('帐号不存在');
                }
                $find = $find->toArray();
                $account = array_merge($account, $find);

                $pubAccount =  SvPublishSettingAccount::create([
                    'publish_id' => $publish->id,
                    'user_id' => self::$uid,
                    'task_type' => 3,
                    'name' => $params['name'],
                    'account' => $account['account'],
                    'account_type' => $account['type'],
                    'nickname' => $account['nickname'],
                    'avatar' => $account['avatar'],
                    'device_code' => $account['device_code'],
                    'matrix_media_setting_id' => $params['matrix_media_setting_id'],
                    'video_setting_id' => 0,
                    'poi' => $params['poi'] ?? '',
                    'media_type' => $params['media_type'],
                    'publish_start' => min(array_column($time_config, 'date')),
                    'publish_end' => max(array_column($time_config, 'date')),
                    'next_publish_time' => $nextPublishTime, //视频发布时间
                    'count' => $account['count'],
                    'published_count' => 0,
                    'status' => 0,
                    'scene' => $params['scene'],
                    'created_time' => time(),
                ]);
                $task_name = $params['media_type'] == 1 ? '矩阵自动发视频' : '矩阵自动发图文';
                $num = 1;
                foreach ($times as $time) {
                    if ($num > $account['count']) {
                        break;
                    }
                    $num++;
                    list($isOverlap, $lap) = \app\api\logic\device\TaskLogic::isTaskTimeOverlapping($account['device_code'], DeviceEnum::TASK_TYPE_PUBLISH, $time['start_time'], $time['end_time'], self::$uid);
                    if (!$isOverlap) {
                        $timeMsg = "【" . date('Y-m-d H:i', $lap['start_time']) . "-" . date('Y-m-d H:i', $lap['end_time']) . "】";
                        $msg = "您在{$timeMsg}的【" . DeviceEnum::getAccountTypeDesc($lap['account_type']) . DeviceEnum::getTaskTypeDesc($lap['task_type'])  . "】与当前所选时间冲突";
                        throw new \Exception($msg);
                    }

                    array_push($allTaskInstall, [
                        'user_id' => self::$uid,
                        'device_code' => $pubAccount->device_code,
                        'task_type' => DeviceEnum::TASK_TYPE_PUBLISH,
                        'account' => $account['account'],
                        'account_type' => $account['type'],
                        'nickname' => $account['nickname'],
                        'avatar' => $account['avatar'],
                        'task_name' => $task_name,
                        'status' => 0,
                        'day' => date('Y-m-d', $time['start_time']),
                        'time_config' => json_encode(array(date('H:i', $time['start_time']) . "-" . date('H:i', $time['end_time'])), JSON_UNESCAPED_UNICODE),
                        'start_time' => $time['start_time'],
                        'end_time' => $time['end_time'],
                        'sub_task_id' => $pubAccount->id,
                        'task_scene' => DeviceEnum::AUTO_TASK_SCENE_CONTENT_PUBLISH,
                        'source' => DeviceEnum::TASK_SOURCE_PUBLISH, //sv_publish_setting_account
                        'create_time' => time(),
                    ]);
                    \app\api\logic\device\TaskLogic::updateWechatRpaTaskTime($pubAccount->device_code, $time['start_time']);
                }
                $pubAccount->refresh();
                self::setPublishDetail($pubAccount->id);
            }
            //print_r($allTaskInstall);die;
            \app\api\logic\device\TaskLogic::add($allTaskInstall);
        } catch (\Throwable $th) {
            // print_r($th->__toString());
            // die;
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }

    /**
     * 将账号分配到时间段（考虑每个账号的使用次数限制）
     *
     * - 每个账号最多被使用 count 次（count 为 0 则不可用）
     * - 每个时间段最多分配 4 个账号，且 type 互不相同
     * - 允许账号在不同时段复用，但总次数不能超过其 count
     */
    private static function allocateAllToTimeSlots(array $timeConfig, array $accounts, array $medias, array $copywriting): array
    {
        // 1. 展平所有时间段
        $slots = [];
        foreach ($timeConfig as $day) {
            $date = $day['date'];
            foreach ($day['times'] as $time) {
                $slots[] = [
                    'date' => $date,
                    'time' => $time,
                    'key'  => $date . ' ' . $time,
                ];
            }
        }

        // 2. 账号预处理
        $accountsRemaining = [];
        foreach ($accounts as $acc) {
            $accountsRemaining[$acc['id']] = max(0, (int)($acc['count'] ?? 0));
        }

        $accountsByType = [];
        foreach ($accounts as $acc) {
            $accountsByType[$acc['type']][] = $acc;
        }

        $typePointers = [];
        foreach ($accountsByType as $type => $list) {
            $typePointers[$type] = 0;
        }

        $usageCount = [];
        $allocation = [];

        // 3. 第一阶段：为每个时段分配账号、视频、文案（暂不设置时间点）
        foreach ($slots as $idx => $slot) {
            $key = $slot['key'];
            $allocation[$key] = [
                'accounts'    => [],
                'media'       => null,
                'copywriting' => null,
            ];

            // 分配账号
            $countInSlot = 0;
            foreach ($accountsByType as $type => $accList) {
                if ($countInSlot >= 4) {
                    break;
                }
                $n = count($accList);
                if ($n === 0) continue;

                $ptr = $typePointers[$type];
                for ($i = 0; $i < $n; $i++) {
                    $index = ($ptr + $i) % $n;
                    $account = $accList[$index];
                    $remaining = $accountsRemaining[$account['id']] ?? 0;
                    if ($remaining > 0) {
                        $allocation[$key]['accounts'][] = $account;
                        $accountsRemaining[$account['id']] = $remaining - 1;
                        $usageCount[$account['id']] = ($usageCount[$account['id']] ?? 0) + 1;
                        $typePointers[$type] = ($index + 1) % $n;
                        $countInSlot++;
                        break;
                    }
                }
            }

            // 分配视频（循环使用）
            if (!empty($medias)) {
                $allocation[$key]['media'] = $medias[$idx % count($medias)];
            }

            // 分配文案（循环使用）
            if (!empty($copywriting)) {
                $allocation[$key]['copywriting'] = $copywriting[$idx % count($copywriting)];
            }
        }

        // 4. 第二阶段：为每个时段的每个账号计算并设置 publish_time
        foreach ($slots as $slot) {
            $key = $slot['key'];
            $accountsInSlot = &$allocation[$key]['accounts'];
            $accountCount = count($accountsInSlot);

            if ($accountCount === 0) continue;

            // 解析时间段，如 "13:59-14:29"
            $timeRange = $slot['time'];
            $parts = explode('-', $timeRange);
            if (count($parts) !== 2) continue;

            $date = $slot['date'];
            $startStr = $date . ' ' . trim($parts[0]) . ':00';   // 补上秒数
            $endStr   = $date . ' ' . trim($parts[1]) . ':00';

            $startTimestamp = strtotime($startStr);
            $endTimestamp   = strtotime($endStr) > $startTimestamp ? strtotime($endStr) : (strtotime($endStr) + 86400);
            if ($startTimestamp === false || $endTimestamp === false) continue;

            $duration = $endTimestamp - $startTimestamp; // 秒
            $interval = $duration / $accountCount;

            // 为每个账号设置 publish_time（均匀分布在时段内）
            for ($i = 0; $i < $accountCount; $i++) {
                $publishTimestamp = $startTimestamp + ($i * $interval);
                $accountsInSlot[$i]['publish_time'] = date('Y-m-d H:i:s', (int)$publishTimestamp);
            }
        }
        return $allocation;
    }

    // 添加分配媒体的静态方法
    private static function allocateMediaToAccounts($accounts, $accountTypes, $mediaCount)
    {
        $allocatedAccounts = [];
        // 按账号类型分组
        $accountsByType = [];
        foreach ($accounts as $account) {
            $type = $account['type'];
            if (!isset($accountsByType[$type])) {
                $accountsByType[$type] = [];
            }
            $accountsByType[$type][] = $account;
        }
        // 为每个账号类型分配媒体
        foreach ($accountsByType as $type => $typeAccounts) {
            $typeAccountCount = count($typeAccounts);

            // 如果媒体数量远少于账号数量（1条视频多个同类型账号），随机选一个账号分配
            if ($mediaCount < $typeAccountCount) {
                //$randomIndex = array_rand($typeAccounts);
                foreach ($typeAccounts as $index => $account) {
                    $account['count'] = ($index < $mediaCount) ? 1 : 0;
                    $allocatedAccounts[] = $account;
                }
            } else {
                // 媒体数量充足，同类型账号平均分配
                $baseCount = floor($mediaCount / $typeAccountCount);
                $remainder = $mediaCount % $typeAccountCount;

                foreach ($typeAccounts as $index => $account) {
                    $account['count'] = $baseCount + ($index < $remainder ? 1 : 0);
                    $allocatedAccounts[] = $account;
                }
            }
        }

        return $allocatedAccounts;
    }

    public static function change(array $params)
    {
        $find = SvPublishSetting::where('id', $params['id'])->findOrEmpty();
        if ($find->isEmpty()) {
            self::setError('任务不存在');
            return false;
        }
        $find->status = $params['status'];
        $find->updated_time = time();
        $find->save();
        self::$returnData = $find->refresh()->toArray();
        return true;
    }

    /**
     * @desc 获取任务详情
     * @param array $params
     * @return bool
     */
    public static function detail(array $params)
    {
        try {
            // 检查机器人是否存在
            $publish = SvPublishSetting::field('*')
                ->where('id', $params['id'])
                ->where('user_id', self::$uid)
                ->findOrEmpty();
            if ($publish->isEmpty()) {
                self::setError('任务不存在');
                return false;
            }
            $publish['accounts'] = is_null($publish['accounts']) ? [] : json_decode($publish['accounts'], true);
            $publish['time_config'] = is_null($publish['time_config']) ? [] : json_decode($publish['time_config'], true);
            $publish['publish_json'] = is_null($publish['publish_json']) ? [] : json_decode($publish['publish_json'], true);
            self::$returnData = $publish->toArray();
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @desc 获取账号详情
     * @param array $params
     * @return bool
     */
    public static function accountDetail(array $params)
    {
        try {
            // 检查机器人是否存在
            $publishAccount = SvPublishSettingAccount::field('*')
                ->where('id', $params['id'])
                ->where('user_id', self::$uid)
                ->findOrEmpty();
            if ($publishAccount->isEmpty()) {
                self::setError('账号不存在');
                return false;
            }
            $device = SvDevice::where('device_code', $publishAccount['device_code'])->findOrEmpty();
            $publishAccount->device_name = $device->isEmpty() ? '' : (is_null($device['device_name']) ? $device['device_model'] : $device['device_name']);
            $publishAccount->task_category = \app\common\enum\DeviceEnum::getAccountTypeDesc($publishAccount['account_type']) . ($publishAccount->media_type == 1 ? '视频' : '图文') . '发布';
            $publishAccount->account_name = SvAccount::where('account', $publishAccount->account)->where('type', $publishAccount->account_type)->value('nickname');
            self::$returnData = $publishAccount->toArray();
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @desc 删除任务发布计划
     * @param array $params
     * @return bool
     */
    public static function accountDelete($id)
    {
        Db::startTrans();
        try {

            if (is_string($id)) {
                $task = SvPublishSettingAccount::where('id', $id)->where('user_id', self::$uid)->findOrEmpty();
                if ($task->isEmpty()) {
                    self::setError('任务不存在');
                    return false;
                }

                SvPublishSetting::where('id', $task['publish_id'])->where('user_id', self::$uid)->select()->delete();
                SvPublishSettingDetail::where('publish_id', $task['publish_id'])->where('user_id', self::$uid)->select()->delete();
                SvDeviceTask::where('sub_task_id', $task['id'])->where('device_code', $task['device_code'])->where('task_type', DeviceEnum::TASK_TYPE_PUBLISH)->select()->delete();
                $task->delete();
            } else {

                foreach ($id as $_id) {
                    $task = SvPublishSettingAccount::where('id', $_id)->where('user_id', self::$uid)->findOrEmpty();
                    if ($task->isEmpty()) {
                        self::setError('账号不存在');
                        return false;
                    }
                    SvPublishSetting::where('id', $task['publish_id'])->where('user_id', self::$uid)->select()->delete();
                    SvPublishSettingDetail::where('publish_id', $task['publish_id'])->where('user_id', self::$uid)->select()->delete();
                    SvDeviceTask::where('sub_task_id', $task['id'])->where('device_code', $task['device_code'])->where('task_type', DeviceEnum::TASK_TYPE_PUBLISH)->select()->delete();
                    $task->delete();
                }
            }
            Db::commit();
            return true;
        } catch (\Exception $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function accountUpdate(array $params)
    {
        try {
            // 检查机器人是否存在
            $publishAccount = SvPublishSettingAccount::where('id', $params['id'])->where('user_id', self::$uid)->findOrEmpty();
            if ($publishAccount->isEmpty()) {
                self::setError('账号任务不存在');
                return false;
            }
            $publishAccount->save($params);
            self::$returnData = $publishAccount->toArray();
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }


    /**
     * @desc 删除任务发布计划
     * @param array $params
     * @return bool
     */
    public static function delete($id)
    {
        Db::startTrans();
        try {

            if (is_string($id)) {
                $task = SvPublishSetting::where('id', $id)->where('user_id', self::$uid)->findOrEmpty();
                if ($task->isEmpty()) {
                    self::setError('任务不存在');
                    return false;
                }
                $task->delete();
                SvPublishSettingAccount::where('publish_id', $task['id'])->where('user_id', self::$uid)->select()->delete();
                SvPublishSettingDetail::where('publish_id', $task['id'])->where('user_id', self::$uid)->select()->delete();
            } else {
                $task = SvPublishSetting::whereIn('id', $id)->where(['user_id' => self::$uid])
                    ->column('id');
                if (!$task) {
                    self::setError('视频任务不存在或状态不允许删除');
                    return false;
                }
                SvPublishSetting::whereIn('id', $id)->select()->delete();
                SvPublishSettingAccount::whereIn('publish_id', $id)->where('user_id', self::$uid)->select()->delete();
                SvPublishSettingDetail::whereIn('publish_id', $id)->where('user_id', self::$uid)->select()->delete();
            }
            Db::commit();
            return true;
        } catch (\Exception $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }


    public static function recordDetail(array $params)
    {
        try {
            // 检查任务发布计划是否存在
            $record = SvPublishSettingDetail::field('*')
                ->where('id', $params['id'])
                ->where('user_id', self::$uid)
                ->findOrEmpty();
            if ($record->isEmpty()) {
                self::setError('任务记录不存在');
                return false;
            }
            $result = $record->toArray();
            if ($result['account_type'] === 1) {
                $account = AiWechat::alias('a')
                    ->join('ai_wechat_device d', 'a.device_code = d.device_code and a.user_id = d.user_id')
                    ->where('a.user_id', $result['user_id'])
                    ->where('a.wechat_id', $result['account'])
                    ->where('a.device_code', $result['device_code'])
                    ->field('a.wechat_nickname as nickname, a.wechat_avatar as avatar, d.device_model, d.sdk_version')
                    ->findOrEmpty();
            } elseif ($result['account_type'] === 3) {
                $account = SvAccount::alias('a')
                    ->join('sv_device d', 'a.device_code = d.device_code and a.user_id = d.user_id')
                    ->where('a.user_id', $result['user_id'])
                    ->where('a.account', $result['account'])
                    ->where('a.device_code', $result['device_code'])
                    ->field('a.nickname, a.avatar, d.device_model, d.sdk_version')
                    ->findOrEmpty();
            }
            if ($account->isEmpty()) {
                $result['nickname'] = '';
                $result['avatar'] = '';
                $result['device_model'] = '';
                $result['sdk_version'] = '';
            } else {
                $result['nickname'] = $account['nickname'];
                $result['avatar'] = $account['avatar'];
                $result['device_model'] = $account['device_model'];
                $result['sdk_version'] = $account['sdk_version'];
            }

            self::$returnData = $result;
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }


    public static function recordDelete($id)
    {

        if (is_string($id)) {
            $task = SvPublishSettingDetail::where('id', $id)->where('user_id', self::$uid)->findOrEmpty();
            if ($task->isEmpty()) {
                self::setError('任务不存在');
                return false;
            }
            $account  = SvPublishSettingAccount::where('publish_id', $task['publish_id'])->where('account', $task['account'])->where('user_id', self::$uid)->findOrEmpty();

            if ($account->isEmpty()) {
                self::setError('账号发布信息');
                return false;
            }
            SvDeviceTask::where('sub_task_id', $account['id'])->where('source', DeviceEnum::TASK_SOURCE_PUBLISH)->where('account', $task['account'])->where('user_id', self::$uid)->select()->delete();
            $account->delete();
            $task->delete();
        } else {
            self::setError('不可以批量删除');
            return false;
            $task = SvPublishSettingDetail::whereIn('id', $id)->where(['user_id' => self::$uid])
                ->column('id');
            if (!$task) {
                self::setError('视频任务不存在或状态不允许删除');
                return false;
            }
            SvPublishSettingDetail::whereIn('id', $id)->select()->delete();
        }

        return true;
    }
    public static function recordRetry(array $params)
    {
        try {
            if (time() > strtotime($params['retry_time'])) {
                self::setError('重试时间不能小于当前时间');
                return false;
            }
            // 检查任务发布计划是否存在
            $record = SvPublishSettingDetail::field('*')
                ->where('id', $params['id'])
                ->where('user_id', self::$uid)
                ->findOrEmpty();
            if ($record->isEmpty()) {
                self::setError('任务记录不存在');
                return false;
            }

            $setting = SvPublishSetting::where('id', $record['publish_id'])->limit(1)->find();
            if (empty($setting)) {
                self::setError('任务配置不存在');
                return false;
            }
            $time_config = json_decode($setting['time_config'], true);
            if (empty($time_config)) {
                $time_config = [
                    [
                        'start_time' => date('H:i', time() + 600), // 开始时间
                        'end_time' => '23:59' // 结束时间
                    ]
                ];
            }
            $periods = array_map(function ($item) use ($setting) {
                return [
                    'start' => strtotime("{$setting['publish_start']} {$item['start_time']}:00"),
                    'end' => strtotime("{$setting['publish_end']} {$item['end_time']}:00")
                ];
            }, $time_config);
            //print_r($periods);die;
            if (strtotime($params['retry_time']) > $periods[0]['end']) {
                self::setError('重试时间不在任务时间段内');
                return false;
            }
            $record->status = 0;
            $record->publish_time = $params['retry_time'];
            $record->save();

            self::$returnData = $record->toArray();
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }


    public static function recordRepublish(array $params)
    {
        try {
            $record = SvPublishSettingDetail::field('*')
                ->where('id', $params['id'])
                ->where('user_id', self::$uid)
                ->findOrEmpty();
            if ($record->isEmpty()) {
                self::setError('任务记录不存在');
                return false;
            }

            if (isset($params['time']) && !empty($params['time']) && strtotime($params['time']) < time()) {
                self::setError('重新发布时间不能小于当前时间');
                return false;
            }

            $record->status = 5; //重新发布
            $record->publish_time = $params['time'] != '' ? $params['time'] : date('Y-m-d H:i:s', time() + 90);
            $record->save();

            self::$returnData = $record->toArray();
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function testAdd(array $params)
    {
        Db::startTrans();
        try {
            $device = SvDevice::where('status', 1)->where('user_id', self::$uid)->order('id asc')->limit(1)->findOrEmpty();
            if ($device->isEmpty()) {
                self::setError('没有在线设备');
                return false;
            }

            if (mb_strlen($params['title'], 'utf-8') > 150) {
                self::setError('标题不能超过150个字');
                return false;
            }

            if (mb_strlen($params['subtitle'], 'utf-8') > 150) {
                self::setError('正文不能超过150个字');
                return false;
            }


            $publish = SvPublishSetting::create([
                'user_id' => self::$uid,
                'name' => empty($params['title']) ? '模拟发布' : $params['title'],
                'accounts' => implode(',', $params['accounts']),
                'video_setting_id' => 0,
                'type' => 3,
                'publish_start' => date('Y-m-d', time()),
                'publish_end'  => date('Y-m-d', time()),
                'time_config' => '[]',
                'data_type' => 1,
                'create_time' => time(),
                'update_time' => time(),
                'date_type' => 1,
                'poi' => $params['poi']
            ]);

            $url = $params['url'] ?? config('app.app_host') . '/uploads/video/20250517/7b300711-d826-4b46-8b1a-c6eaaa58cbce.mp4';
            $insertData = array();
            $count = count($params['accounts']);
            foreach ($params['accounts'] as $key => $account) {
                $account = SvAccount::where('account', $account)->where('user_id', self::$uid)->limit(1)->findOrEmpty();
                if ($account->isEmpty()) {
                    self::setError("{$account}该账号信息不存在");
                    return false;
                }
                $publishAccount = SvPublishSettingAccount::create([
                    'publish_id' => $publish->id,
                    'user_id' => self::$uid,
                    'name' => empty($params['title']) ? '模拟发布' : $params['title'],
                    'account' => $account['account'],
                    'account_type' => $account['type'],
                    'device_code' => $account['device_code'],
                    'video_setting_id' => 0,
                    'publish_start' => date('Y-m-d', time()),
                    'publish_end' => date('Y-m-d', time()),
                    'next_publish_time' => date('Y-m-d H:i:s', time()), //视频发布时间
                    'count' => $count,
                    'published_count' => 0,
                    'status' => 1,
                    'data_type' => 1,
                    'created_time' => time(),
                    'poi' => $params['poi']
                ]);

                array_push($insertData, [
                    'publish_id' => $publish->id,
                    'publish_account_id' => $publishAccount->id,
                    'video_task_id' => 0, //视频任务id，关联sv_video_tas
                    'user_id' => self::$uid,
                    'account' => $account['account'],
                    'account_type' => $account['type'],
                    'device_code' => $account['device_code'],
                    'matrix_media_setting_id' => $account['matrix_media_setting_id'],
                    'material_id' => 0,
                    'material_type' => $params['material_type'],
                    'material_url' => $url,
                    'material_title' => empty($params['title']) ? ' ' : $params['title'],
                    'material_tag' => $params['topic'],
                    'poi' => $params['poi'],
                    'material_subtitle' => empty($params['subtitle']) ? ' ' : $params['subtitle'],
                    'task_id' => generate_unique_task_id(),
                    'platform' => $account['type'],
                    'status' => 0,
                    'publish_time' => date('Y-m-d H:i:s', time()), //视频发布时间
                    'create_time' => time(),
                    'data_type' => 1
                ]);
            }
            //print_r($insertData);die;
            if (!empty($insertData)) {
                $model = new SvPublishSettingDetail();
                $model->saveAll($insertData);
            }
            Db::commit();
            self::$returnData = [];
            return true;
        } catch (\Exception $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }


    public static function setPublishDetail(int $id)
    {
        //print_r('执行发布记录拉取任务');
        ini_set('max_execution_time', 0);
        try {
            $accounts = SvPublishSettingAccount::alias('pa')
                ->field('pa.*, ps.time_config, ps.publish_frep,pa.device_code as devicecode, ps.custom_date')
                ->field('vs.id as matrix_media_setting_id, vs.media_count, vs.media_url, vs.media_type, vs.copywriting as media_copywriting')
                ->join('sv_matrix_media_setting vs', 'vs.id = pa.matrix_media_setting_id and vs.user_id = pa.user_id and vs.media_type = pa.media_type')
                ->join('sv_publish_setting ps', 'ps.id = pa.publish_id and ps.user_id = pa.user_id')
                ->where('pa.task_type', 3)
                ->where('ps.status', 'in', [1, 2])
                ->where('pa.id', $id)
                ->where('pa.id', 'NOT IN', function ($query) {
                    $query->name('sv_publish_setting_detail')
                        ->field('publish_account_id')
                        ->where('delete_time is null')
                        ->where('publish_account_id', '>', 0)
                        ->where('task_type', 3)
                        ->group('publish_account_id')->select();
                })
                ->select()->toArray();

            // die;
            //print_r($accounts);die;
            // print_r("count: " . count($accounts));
            $insertData = [];
            $videoIds = [];
            foreach ($accounts as $ak => $account) {
                $videoKey = $account['publish_id'] . '_' . $account['account_type'];

                if (!isset($videoIds[$videoKey])) {
                    $videoIds[$videoKey] = [];
                }

                $timeConfig = json_decode($account['time_config'], true);
                $medias = self::_getMedias($account, $videoIds[$videoKey]);
                $status = 2;
                foreach ($timeConfig as $tk => $timeDict) {
                    if ($timeDict['date'] !== $account['publish_start']) {
                        continue;
                    }
                    $date = $timeDict['date'];
                    $times = $timeDict['times'];
                    foreach ($times as $ik => $time) {

                        $mediaIndex = empty($videoIds[$videoKey]) ? 0 : count($videoIds[$videoKey]);
                        $media = $medias[$tk] ?? [];
                        if (empty($media)) {
                            continue;
                        }

                        $timeItems = self::getTimeItems($date, $time, $account);
                        $publishTime = $timeItems[0];

                        if (empty($medias) || empty($timeItems)) {
                            $add = SvPublishSettingDetail::create([
                                'publish_id' => $account['publish_id'],
                                'publish_account_id' => $account['id'],
                                'video_task_id' => 0, //视频任务id，关联sv_video_tas
                                'video_setting_id' => 0,
                                'matrix_media_setting_id' => $account['matrix_media_setting_id'],
                                'user_id' => $account['user_id'],
                                'account' => $account['account'],
                                'account_type' => $account['account_type'],
                                'device_code' => $account['device_code'],
                                'scene' => $account['scene'],
                                'material_id' => 0,
                                'material_type' => 1,
                                'material_url' => '',
                                'material_title' => '-',
                                'material_tag' => '',
                                'pic' => '',
                                'poi' => '',
                                'material_subtitle' => '-',
                                'task_id' => generate_unique_task_id(),
                                'sub_task_id' => '',
                                'platform' => $account['account_type'],
                                'status' => 2,
                                'remark' => '发布记录生成失败',
                                'publish_time' => date('Y-m-d H:i:s', time()),
                                'create_time' => time(),
                                'task_type' => 3
                            ]);
                            $add->refresh();
                            SvPublishSettingAccount::where('id', $account['id'])->update(['status' => 2, 'publish_end' => date('Y-m-d', time()), 'update_time' => time()]);
                            SvPublishSetting::where('id', $account['publish_id'])->update(['status' => 3, 'publish_end' => date('Y-m-d', time()), 'update_time' => time()]);
                            continue;
                        }

                        //print_r($timeItems);die;
                        $detail = SvPublishSettingDetail::where('publish_id', $account['publish_id'])
                            ->where('publish_account_id', $account['id'])
                            ->where('video_task_id',  $media['id'])
                            ->where('user_id', $account['user_id'])
                            ->where('task_type', 3)
                            ->where('account', $account['account'])
                            ->where('publish_time', $publishTime)
                            ->find();
                        if (empty($detail)) {
                            $detailData = [
                                'publish_id' => $account['publish_id'],
                                'publish_account_id' => $account['id'],
                                'video_task_id' => 0, //视频任务id，关联sv_video_tas
                                'matrix_media_setting_id' => $account['matrix_media_setting_id'],
                                'user_id' => $account['user_id'],
                                'account' => $account['account'],
                                'account_type' => $account['account_type'],
                                'device_code' => $account['device_code'],
                                'material_id' => 0,
                                'material_type' => $media['material_type'],
                                'material_url' => self::_getMaterialUrl($media),
                                'material_title' => $media['material_title'],
                                'material_tag' => $media['topic'],
                                'pic' => $media['pic'] ?? '',
                                'poi' => $media['poi'],
                                'scene' => $account['scene'],
                                'material_subtitle' => $media['material_subtitle'],
                                'task_id' => $media['task_id'],
                                'sub_task_id' => $media['sub_task_id'] ?? '',
                                'platform' => $account['account_type'],
                                'status' => 0,
                                'publish_time' => $publishTime,
                                'create_time' => time(),
                                'task_type' => 3
                            ];
                            $add = SvPublishSettingDetail::create($detailData);
                            $add->refresh();
                            array_push($videoIds[$videoKey], $mediaIndex);
                            $status = 1;
                            //sleep(1);
                        }
                    }
                }
                // SvPublishSettingAccount::where('id', $account['id'])->update([
                //     'status' => $status,
                //     'update_time' => time()
                // ]);
                SvPublishSetting::where('id', $account['publish_id'])->update([
                    //'status' => 2,
                    'publish_end' => max(array_column($timeConfig, 'date')),
                    'update_time' => time()
                ]);
            }
            //self::$returnData = $insertData;
            return true;
        } catch (\Exception $e) {
            \think\facade\Log::channel('device')->write($e->__toString(), 'publish');
            return false;
        }
    }

    private static function getTimeItems($date, $time, $account)
    {
        $startDate = $date;
        $tmps = explode('-', $time);
        $st = strtotime(date('Y-m-d H:i:s', strtotime("{$startDate} {$tmps[0]}")));
        $et = strtotime(date('Y-m-d H:i:s', strtotime("{$startDate} {$tmps[1]}")));
        $interval = floor(($et - $st) / 4);

        $times = array();
        $existTimes = SvPublishSettingDetail::where('device_code', $account['device_code'])
            ->where('task_type', 3)
            ->where('publish_time', 'between', [date('Y-m-d H:i:s', $st), date('Y-m-d H:i:s', $et)])
            ->column('publish_time');
        for ($i = 0; $i < 4; $i++) {
            $publishTime = date('Y-m-d H:i:s', $st + ($interval * $i));

            // if (strtotime($publishTime) <= time()) {
            //     continue;
            // }

            if (in_array($publishTime, $existTimes)) {
                continue;
            }
            array_push($times, $publishTime);
        }
        sort($times);
        return $times;
    }

    private static function _getMedias(array $account, array $indexIds)
    {
        try {
            // 合并后的新数组
            $mergedArray = [];
            $media_url = json_decode($account['media_url'], true);
            $media_copywriting = json_decode($account['media_copywriting'], true);
            //print_r($account);die;
            // $timeDict = self::getTimes($account);
            // //print_r($timeDict);die;
            // $times = $timeDict;
            // if (empty($timeDict)) {
            //     return [];
            // }
            // $timesCount = count($times);
            // 获取各数组长度
            $mediaUrlCount = count($media_url);
            $copywritingCount = count($media_copywriting);
            if ($mediaUrlCount == 0) {
                return [];
            }
            // 循环匹配（以media_url的长度为基准）
            for ($i = 0; $i < $mediaUrlCount; $i++) {
                if (in_array($i, $indexIds)) {
                    continue;
                }
                // if (count($mergedArray) == $account['count']) {
                //     continue;
                // }
                $topic =  $copywritingCount == 0 ? [] : ($media_copywriting[$i % $copywritingCount]['topic'] ?? []);
                $topic = count($topic) == 0  ? ' ' : implode(',', $topic);
                $pic = $media_url[$i]['url'][0] ?? '';
                if ($account['media_type'] == 1) {
                    $mediaUrl = $media_url[$i]['url'][1];
                } else {
                    $mediaUrl = isset($media_url[$i]['url']) ? $media_url[$i]['url'] : $media_url[$i];
                }
                if ($pic) {
                    $pic = FileService::getFileUrl($pic);
                }
                $mergedArray[$i] = [
                    'material_index' => $i,
                    'material_url' => $mediaUrl,
                    'material_title' => $copywritingCount == 0 ? ' ' : ($media_copywriting[$i % $copywritingCount]['title'] ?? ' '), // 循环匹配title
                    'material_subtitle' => $copywritingCount == 0 ? ' ' : ($media_copywriting[$i % $copywritingCount]['content'] ?? ' '), //
                    'topic' => $topic,
                    'pic' => $pic,
                    'material_type' => $account['media_type'],
                    'publish_time' => '', //,
                    'poi' => $account['poi'],
                    'id' => $account['id'],
                    'matrix_media_setting_id' => $account['matrix_media_setting_id'],
                    'publish_id' => $account['publish_id'],
                    'publish_account_id' => $account['id'],
                    'user_id' => $account['user_id'],
                    'account' => $account['account'],
                    'account_type' => $account['account_type'],
                    'device_code' => $account['devicecode'],
                    'task_id' => generate_unique_task_id(),
                    'sub_task_id' => time() . rand(100, 999),

                ];
            }
            return $mergedArray;
        } catch (\Throwable $th) {
            //throw $th;
            \think\facade\Log::channel('publish')->write("_getMedias " . $th->__toString());
        }
        return [];
    }


    private static function _getMaterialUrl($material_url)
    {
        try {
            if (!is_array($material_url)) {
                return FileService::getFileUrl($material_url);
            } else {
                $urls = $material_url;
                return implode(',', array_map(function ($url) {
                    return FileService::getFileUrl($url);
                }, $urls));
            }
        } catch (\Throwable $th) {
            \think\facade\Log::channel('publish')->write("_getMaterialUrl" . $th->__toString());
        }
    }

    private static function getTimes(array $account)
    {
        // $maxTime = SvPublishSettingDetail::where('publish_id', $account['publish_id'])
        //     ->where('publish_account_id', $account['id'])
        //     ->where('account_type', $account['account_type'])
        //     ->where('task_type', 3)
        //     ->order('publish_time desc')
        //     ->limit(1)
        //     ->value('publish_time');
        //print_r($account);die;
        $timeConfig = json_decode($account['time_config'], true);
        $times = array();

        foreach ($timeConfig as $config) {
            $date = $config['date'];
            $_times = $config['times'];
            foreach ($_times as $time) {

                $startDate = $date;
                $tmps = explode('-', $time);
                $st = strtotime(date('Y-m-d H:i:s', strtotime("{$startDate} {$tmps[0]}")));
                $et = strtotime(date('Y-m-d H:i:s', strtotime("{$startDate} {$tmps[1]}")));
                $interval = floor(($et - $st) / 4);


                $existTimes = SvPublishSettingDetail::where('device_code', $account['device_code'])
                    ->where('task_type', 3)
                    ->where('publish_time', 'between time', [$st, $et])
                    ->column('publish_time');
                //print_r($existTimes);die;
                for ($i = 0; $i < 4; $i++) {
                    $publishTime = date('Y-m-d H:i:s', $st + ($interval * $i));

                    if (strtotime($publishTime) <= time()) {
                        continue;
                    }

                    if (in_array($publishTime, $existTimes)) {
                        continue;
                    }
                    array_push($times, $publishTime);
                }
            }
        }
        sort($times);
        return $times;
    }


    private static function getTimes1(array $account)
    {
        $maxTime = SvPublishSettingDetail::where('publish_id', $account['publish_id'])
            ->where('publish_account_id', $account['id'])
            ->where('account_type', $account['account_type'])
            ->where('task_type', 3)
            ->order('publish_time desc')
            ->limit(1)
            ->value('publish_time');

        //print_r($maxTime);die;
        $times = array(
            1 => [], //视频号
            3 => [], //小红书
            4 => [], //抖音
            5 => [], //快手
        );
        $timeConfig = json_decode($account['time_config'], true);
        foreach ($timeConfig as $config) {
            $date = $config['date'];
            $_times = $config['times'];
            foreach ($_times as $time) {
                $startDate = $date;
                $tmps = explode('-', $time);
                $st = strtotime(date('Y-m-d H:i:s', strtotime("{$startDate} {$tmps[0]}")));
                $et = strtotime(date('Y-m-d H:i:s', strtotime("{$startDate} {$tmps[1]}")));
                $interval = floor(($et - $st) / 4);
                $xhsPublishTime = date('Y-m-d H:i:s', $st + ($interval * 0));
                $dyPublishTime = date('Y-m-d H:i:s', $st + ($interval * 1));
                $ksPublishTime = date('Y-m-d H:i:s', $st + ($interval * 2));
                $vtPublishTime = date('Y-m-d H:i:s', $st + ($interval * 3));
                if ($maxTime) {
                    if (strtotime($xhsPublishTime) <= strtotime($maxTime) || strtotime($xhsPublishTime) <= time()) {
                        continue;
                    }
                    if (strtotime($dyPublishTime) <= strtotime($maxTime) || strtotime($dyPublishTime) <= time()) {
                        continue;
                    }
                    if (strtotime($ksPublishTime) <= strtotime($maxTime) || strtotime($ksPublishTime) <= time()) {
                        continue;
                    }
                    if (strtotime($vtPublishTime) <= strtotime($maxTime) || strtotime($vtPublishTime) <= time()) {
                        continue;
                    }
                }

                $times[3][] = $xhsPublishTime;
                $times[4][] = $dyPublishTime;
                $times[5][] = $ksPublishTime;
                $times[1][] = $vtPublishTime;
            }
        }
        sort($times[3]);
        sort($times[4]);
        sort($times[5]);
        sort($times[1]);


        return $times;
    }

    private static function execDeduction(int $userId, string $task_id)
    {
        $tokenScene = "coze_publish_content_generated";
        $tokenCode = \app\common\enum\user\AccountLogEnum::TOKENS_DEC_COZE_PUBLISH_CONTENT_GENERATED;
        $unit = \app\api\logic\service\TokenLogService::checkToken($userId, $tokenScene);
        $points = $unit;
        $extra = ['算力单价' => $unit . '算力/条', '实际消耗算力' => $points];
        \app\common\model\user\User::userTokensChange($userId, $points);
        \app\common\logic\AccountLogLogic::recordUserTokensLog(true, $userId, $tokenCode, $points, $task_id, $extra);
    }




    public static function SphPublishCron()
    {
        try {

            $publishes = SvPublishSettingDetail::alias('ps')
                ->field('ps.*')
                ->join('sv_publish_setting ss', 'ps.publish_id = ss.id')
                ->where('ps.device_code', 'in', function ($query) {
                    $query->name('ai_wechat_device')->where('device_status', 1)->field('device_code');
                })
                ->where('ps.status', 'in', [0, 5])
                ->where('ss.status', 'in', [1, 2])
                ->where('ps.account_type', 1)
                ->where('ps.publish_time', '<=', date('Y-m-d H:i:s', time()))
                ->order('ps.publish_time asc')
                ->limit(10)
                ->select()->toArray();
            print_r('视频号发布：' . count($publishes));
            foreach ($publishes as $publish) {
                sleep(1);
                $interval_find = \app\common\model\wechat\AiWechatLog::where('user_id', $publish['user_id'])
                    ->where('log_type', \app\common\model\wechat\AiWechatLog::TYPE_SPH_POST)
                    ->where('wechat_id', $publish['account'])
                    ->order('id', 'desc')
                    ->limit(1)
                    //->fetchSql(true)
                    ->findOrEmpty();
                if (!$interval_find->isEmpty() && ((time() - strtotime($interval_find->create_time)) < 150)) {
                    print_r('间隔时间未到');
                    continue;
                }
                $payload = [
                    'WeChatId' => $publish['account'],
                    'Content' => $publish['material_subtitle'],
                    'MediaType' => 1,
                    'Medias' => [
                        FileService::getFileUrl($publish['material_url']),
                    ],
                    'Cover' => FileService::getFileUrl($publish['pic']),
                    'TaskId' => $publish['sub_task_id'],
                    'Poi' => [],
                ];
                //print_r($payload);
                // 3. 构建消息发送请求
                $content = \app\common\workerman\wechat\handlers\client\SphPostTaskHandler::handle($payload);
                //print_r($content);
                // 4. 构建protobuf消息
                $message = new \Jubo\JuLiao\IM\Wx\Proto\TransportMessage();
                $message->setMsgType($content['MsgType']);
                $any = new \Google\Protobuf\Any();
                $any->pack($content['Content']);
                $message->setContent($any);
                $data = $message->serializeToString();
                //print_r($data);
                // 5. 发送到设备端
                $channel = "socket.{$publish['device_code']}.message";
                \Channel\Client::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
                \Channel\Client::publish($channel, [
                    'data' => $data
                ]);
                // 6. 更新发布记录
                SvPublishSettingDetail::where('id', $publish['id'])->update([
                    'status' => 3,
                    'exec_time' => time(),
                    'update_time' => time(),
                ]);
                \app\common\model\wechat\AiWechatLog::create([
                    'user_id' => $publish['user_id'],
                    'wechat_id' => $publish['account'],
                    'log_type' => \app\common\model\wechat\AiWechatLog::TYPE_SPH_POST,
                    'friend_id' => $payload['WeChatId'],
                    'create_time' => time()
                ]);
            }
        } catch (\Exception $e) {
            print_r($e->__toString());
            die;
        }
    }



    public static function aiNotePushCron(int $dataType = 0)
    {
        try {
            $deviceids = SvDevice::where('status', 1)->column('device_code');
            if (empty($deviceids)) {
                return;
            }
            //print_r($deviceids);die;

            foreach ($deviceids as $deviceid) {
                $publishes = SvPublishSettingDetail::alias('ps')
                    ->field('ps.*')
                    // ->join('sv_video_task v', 'v.id = ps.video_task_id')
                    ->join('sv_publish_setting_account s', 's.id = ps.publish_account_id')
                    ->where('ps.device_code', 'in', $deviceid)
                    ->where('ps.status', 'in', [0, 5])
                    ->where('s.status', 'in', [1])
                    ->where('ps.data_type', $dataType)
                    ->where('ps.publish_time', '<', date('Y-m-d H:i:s', time()))
                    ->order('ps.publish_time asc')
                    ->limit(1)
                    ->select()->toArray();

                foreach ($publishes as $publish) {
                    //判断当前rpa是否在操作小红书
                    $app = SvDeviceRpa::where('device_code', $publish['device_code'])
                        ->where('app_type', 3)
                        ->where('status', 1)
                        ->findOrEmpty();
                    if ($app->isEmpty()) {
                        //将执行app直接改为小红书
                        self::sendAppExec($publish['device_code'], 3);
                        sleep(30);
                    }

                    $material_url = explode(',', $publish['material_url']);
                    if (count($material_url) > 12) {
                        $material_url = array_slice($material_url, 0, 12);
                    }
                    $payload = array(
                        'appType' => 3,
                        'messageId' => 0,
                        'type' => 5,
                        'deviceId' => $publish['device_code'],
                        'appVersion' => \app\common\enum\DeviceEnum::APP_VERSION,
                        'code' => 200,
                        'action' => 'send',
                        'content' => json_encode(array(
                            'title' => $publish['material_title'],
                            'type' => $publish['material_type'] ?? 1,
                            'list' => $material_url,
                            'isLocation' => !empty($publish['poi']) ? 1 : 0,
                            'location' => $publish['poi'],
                            'isScheduledTime' => true,
                            'scheduledTime' => $publish['publish_time'],
                            'taskId' => $publish['task_id'],
                            'body' => $publish['material_subtitle'],
                            'tag' => $publish['material_tag'] ?? '',
                            'material_id' => $publish['id'],
                            'is_ai_label' => \app\common\model\sv\SvDevice::publishAiLabel((string)$publish['device_code']),
                        ),  JSON_UNESCAPED_UNICODE)
                    );
                    print_r($payload);
                    $channel = "device.{$publish['device_code']}.message";
                    ChannelClient::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
                    ChannelClient::publish($channel, [
                        'data' => json_encode($payload)
                    ]);

                    self::_setPublishStatus($publish);
                }
            }
        } catch (\Exception $e) {
            print_r($e->__toString());
        }
    }

    private function sendAppExec($deviceid, $appType)
    {
        try {
            $app = SvDeviceRpa::where('device_code', $deviceid)->where('app_type', $appType)->findOrEmpty();
            if ($app->isEmpty()) {
                throw new \Exception('当前设备未绑定app');
            }
            $payload = [
                "messageId" => 2,
                "type" => 90, //执行那个app指令
                "appType" => $appType,
                "content" => json_encode([
                    "deviceId" => $deviceid,
                    "appType" => $appType,
                    'msg' => '小红书',
                    'task_id' => $app->id
                ], JSON_UNESCAPED_UNICODE),
                "deviceId" => $deviceid,
                "appVersion" => \app\common\enum\DeviceEnum::APP_VERSION,
            ];

            $channel = "device.{$deviceid}.message";
            ChannelClient::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
            ChannelClient::publish($channel, [
                'data' => json_encode($payload)
            ]);

            SvDeviceRpa::where('device_code', $deviceid)->where('app_type', '<>', $appType)->update(['status' => 0, 'update_time' => time()]);
            SvDeviceRpa::where('device_code', $deviceid)->where('app_type', $appType)->update(['status' => 1, 'update_time' => time()]);
        } catch (\Throwable $e) {
            print_r($e->__toString());
        }
    }

    private static function _setPublishStatus($publish)
    {
        try {
            $detail = SvPublishSettingDetail::where('id', $publish['id'])->findOrEmpty();
            if (!$detail->isEmpty()) {
                $detail->save([
                    'status' => 3,
                    'update_time' => time(),
                    'exec_time' => time()
                ]);
            } else {
                $publish['message'] = '待发布数据丢失:';
            }
            $account = SvPublishSettingAccount::where('id', $publish['publish_account_id'])->findOrEmpty();
            if (!$account->isEmpty()) {
                $account->save([
                    'update_time' => time(),
                    'published_count' => Db::raw('published_count+1'),
                ]);
            } else {

                $account['message'] = '待发布账号数据丢失:';
            }
        } catch (\Exception $e) {
            print_r($e->__toString());
        }
    }
}
