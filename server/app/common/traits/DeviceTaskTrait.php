<?php

declare(strict_types=1);

namespace app\common\traits;

use app\common\enum\DeviceEnum;
use app\common\model\aiPersona\AiPersonaTrafficConfig;
use app\common\model\sv\SvAddWechatRecord;
use app\common\model\sv\SvCrawlingManualTask;
use app\common\model\sv\SvCrawlingManualTaskRecord;
use app\common\model\sv\SvCrawlingTask;
use app\common\model\sv\SvCrawlingTaskDeviceBind;
use app\common\model\sv\SvCrawlingRecord;
use app\common\model\sv\SvCrawlingWechatTask;
use app\common\model\sv\SvDevice;
use app\common\model\sv\SvDeviceActive;
use app\common\model\sv\SvDeviceActiveAccount;
use app\common\model\sv\SvAccount;
use app\common\model\sv\SvDeviceTakeOverTask;
use app\common\model\sv\SvDeviceTakeOverTaskAccount;
use app\common\model\sv\SvDeviceTask;
use app\common\model\sv\SvDySearchTask;
use app\common\model\sv\SvLeadScrapingSetting;
use app\common\model\sv\SvLeadScrapingSettingAccount;
use app\common\model\sv\SvPublishSetting;
use app\common\model\sv\SvPublishSettingAccount;
use app\common\model\sv\SvPublishSettingDetail;
use app\common\model\wechat\AiWechatCircleTask;
use app\common\model\wechat\AiWechatCircleTaskConfig;
use app\common\model\sv\SvDeviceCircleLikeReply;
use app\common\model\sv\SvDeviceCircleLikeReplyAccount;
use app\common\model\sv\SvWechatStrategy;
use app\common\model\wechat\AiWechat;
use app\common\model\wechat\AiWechatLog;
use app\common\service\aiPersona\InterceptKeywordService;
use app\common\service\FileService;
use app\api\logic\device\DyCommentLeadsLogic;
use app\common\service\display\DyCommentLeadsIntentionMapper;
use app\common\service\device\TaskAckStore;
use app\common\service\display\DySearchIntentionMapper;
use app\common\service\sv\DySearchAccountNormalizer;
use app\common\service\sv\DySearchWechatDispatchService;
use app\common\service\sv\DySearchWechatVerifyService;
use app\common\service\sv\ServiceContactFilter;
use app\common\service\sv\CircleInteractionActionService;
use Channel\Client as ChannelClient;
use think\cache\driver\Redis;
use think\console\Output;
use think\facade\Db;
use think\facade\Log;

trait DeviceTaskTrait
{
    use DySearchTaskTrait;

    private static  Redis|null $redisInstance = null;
    private static  $logtitle = '';
    private static  $redisSelect = 8;

    public static function sphCluesStartTask(SvDeviceTask $dtask, Output $output, callable $callback)
    {
        try {
            self::$logtitle = "视频号线索任务[{$dtask->device_code}]";
            $task = SvCrawlingTask::where('id', $dtask->sub_task_id)->findOrEmpty();
            if ($task->isEmpty()) {
                $output->writeln("获客任务不存在：\n" . Db::getLastSql());
                self::setLog("获客任务不存在：\n" . Db::getLastSql(), 'clues');
                throw new \Exception('获客任务不存在');
            }

            self::checkOnline($dtask->device_code, 'ws');

            $find = SvCrawlingTask::alias('ct')
                ->field('ct.*, b.device_code,b.keywords')
                ->join('sv_crawling_task_device_bind b', 'ct.id = b.task_id and b.exec_keyword = ""')
                ->where('ct.id', $task->id)
                ->where('b.device_code', $dtask->device_code)
                ->where('ct.status', 'in', [0, 1])
                ->fetchSql(false)
                ->findOrEmpty();
            if ($find->isEmpty()) {
                $output->writeln("暂时没有需要执行的设备：\n" . Db::getLastSql());
                self::setLog("暂时没有需要执行的设备：\n" . Db::getLastSql(), 'clues');
                throw new \Exception('暂时没有需要执行的设备');
            }

            $task = [
                'id' => $find['id'],
                'task_id' => $task->id,
                'platform' => DeviceEnum::getAccountTypeDesc((int)$find['type']),
                'device_code' => $find['device_code'],
                'keywords' => json_decode($find['keywords'], true),
                'exec_number' => 10000,
                'is_chat' => $find['chat_type'],
                'chat_number' => $find['chat_number'],
                'chat_interval_time' => $find['chat_interval_time'],
                'add_type' => $find['add_type'],
                'remarks' => json_decode($find['remarks'], true),
                'add_remark_enable' => $find['add_remark_enable'] ?? 0,
                'add_number' => $find['add_number'],
                'add_interval_time' => $find['add_interval_time'],
                'greeting_content' => $find['greeting_content'],
                //'greeting_content' => self::createGreetingContents($row, $row['user_id']),
                'status' => 0,
                'ocr_type' => $find['ocr_type'],
                'crawl_type' => $find['crawl_type'],
                'create_time' => $find['create_time'],
                'start_time' => $dtask->start_time,
                'end_time' => $dtask->end_time,
                'time_interval' => ceil(($dtask->end_time - $dtask->start_time) / 60),
            ];

            $data = array(
                'type' => 20,
                'appType' => DeviceEnum::ACCOUNT_TYPE_SPH,
                'content' => json_encode($task, JSON_UNESCAPED_UNICODE),
                'deviceId' => $find['device_code'],
                'appVersion' => \app\common\enum\DeviceEnum::APP_VERSION,
                'messageId' => 0,
            );
            self::setLog($data, 'clues');
            $output->writeln(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            $channel = "device.{$find['device_code']}.message";
            ChannelClient::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
            ChannelClient::publish($channel, [
                'data' => json_encode($data)
            ]);
            SvCrawlingTask::where('id', $dtask->sub_task_id)->update(['status' => 1, 'update_time' => time()]);
            self::setWsSelect();
            self::redis()->set("xhs:device:{$find['device_code']}:taskStatus", json_encode([
                'taskStatus' => 'standby',
                'taskType' => 'setSph',
                'msg' => '执行视频号',
                'duration' => 0,
                'time' => date('Y-m-d H:i:s', time()),
                'scene' => 'sph'
            ], JSON_UNESCAPED_UNICODE));

            if (is_callable($callback)) {
                return $callback([
                    'status' => 1,
                    'remark' => '任务执行中',
                ]);
            }
        } catch (\Throwable $th) {
            self::setLog($th->getTraceAsString(), 'clues');
            $output->writeln("任务执行失败：" . $th->getMessage());
            if (is_callable($callback)) {
                return $callback([
                    'status' => 3,
                    'remark' => '任务执行失败：' . self::getErrorMsg($th),
                ]);
            }
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }

    public static function sphCluesEndTask(SvDeviceTask $task, Output $output, callable $callback)
    {
        try {
            self::$logtitle = "视频号线索任务[{$task->device_code}]";

            self::checkOnline($task->device_code, 'ws');


            $data = array(
                'type' => 25,
                'appType' => DeviceEnum::ACCOUNT_TYPE_SPH,
                'content' => json_encode(array(
                    'task_id' => $task->sub_task_id,
                    'deviceId' => $task->device_code,
                    'msg' => '执行时间结束，任务结束'
                ), JSON_UNESCAPED_UNICODE),
                'deviceId' => $task->device_code,
                'appVersion' => \app\common\enum\DeviceEnum::APP_VERSION,
                'messageId' => 0,
            );
            $output->writeln(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            $channel = "device.{$task->device_code}.message";
            ChannelClient::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
            ChannelClient::publish($channel, [
                'data' => json_encode($data)
            ]);
            SvCrawlingTaskDeviceBind::where('task_id', $task->sub_task_id)->where('device_code', $task->device_code)->update(['status' => 3, 'update_time' => time()]);
            self::setLog($data, 'clues');
            self::setWsSelect();
            self::redis()->set("xhs:device:{$task->device_code}:taskStatus", json_encode([
                'taskStatus' => 'standby',
                'taskType' => 'setSph',
                'msg' => '执行视频号',
                'duration' => 0,
                'time' => date('Y-m-d H:i:s', time()),
                'scene' => 'sph'
            ], JSON_UNESCAPED_UNICODE));

            if (is_callable($callback)) {
                return $callback([
                    'status' => 2,
                    'remark' => '任务执行结束',
                ]);
            }
        } catch (\Throwable $th) {
            self::setLog($th->getTraceAsString(), 'clues');
            $output->writeln("任务执行失败：" . $th->getMessage());
            if (is_callable($callback)) {
                return $callback([
                    'status' => 3,
                    'remark' => '任务执行失败：' . self::getErrorMsg($th),
                ]);
            }
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }

    public static function sphPublishTask(SvDeviceTask $task, Output $output, callable $callback)
    {
        try {
            self::$logtitle = "视频号发布任务[{$task->device_code}]";
            self::checkOnline($task->device_code, 'ws');

            $publish = SvPublishSettingDetail::alias('ps')
                ->field('ps.*')
                ->join('sv_publish_setting_account pa', 'ps.publish_account_id = pa.id')
                ->where('pa.id', $task->sub_task_id)
                ->where('ps.device_code', $task->device_code)
                ->where('ps.status', 'in', [0, 5])
                ->where('ps.account_type', 1)
                ->where('ps.publish_time', '<=', date('Y-m-d H:i:s', time()))
                ->order('ps.publish_time asc')
                ->limit(1)
                ->findOrEmpty();
            if ($publish->isEmpty()) {
                return $callback([
                    'status' => -1,
                    'remark' => '暂时没有需要执行的发布任务',
                ]);
            }

            $material_url = explode(',', $publish['material_url']);
            if (count($material_url) > 12) {
                $material_url = array_slice($material_url, 0, 12);
            }

            $payload = array(
                'appType' => $task->account_type,
                'messageId' => 0,
                'type' => 5,
                'deviceId' => $task->device_code,
                'appVersion' => \app\common\enum\DeviceEnum::APP_VERSION,
                'content' => json_encode([
                    'publish_platform' => DeviceEnum::PUBLISH_PLATFORM_SPH,
                    'material_id' => $publish['id'],
                    'title' => $publish['material_title'],
                    'type' => $publish['material_type'] ?? 1,
                    'list' => $material_url,
                    'isLocation' => !empty($publish['poi']) ? 1 : 0,
                    'location' => $publish['poi'],
                    'isScheduledTime' => true,
                    'scheduledTime' => $publish['publish_time'],
                    'taskId' => $task->id,
                    'body' => $publish['material_subtitle'],
                    'tag' => $publish['material_tag'] ?? '',
                ], JSON_UNESCAPED_UNICODE)
            );


            self::setLog($payload, 'publish');
            $channel = "device.{$publish['device_code']}.message";
            ChannelClient::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
            ChannelClient::publish($channel, [
                'data' => json_encode($payload)
            ]);
            //self::setRpaPublishStatus($publish);


            if (is_callable($callback)) {
                return $callback([
                    'status' => 1,
                    'remark' => '任务执行中',
                    'publish_id' => $publish['id'],
                ]);
            }
        } catch (\Throwable $th) {
            self::setLog($th->getTraceAsString(), 'publish');
            $output->writeln("任务执行失败：" . $th->getMessage());
            if (is_callable($callback)) {
                return $callback([
                    'status' => 3,
                    'remark' => '任务执行失败：' . self::getErrorMsg($th),
                ]);
            }
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }

    public static function rpaPublishTask(SvDeviceTask $task, Output $output, callable $callback)
    {
        try {
            $accountTypeName = DeviceEnum::getAccountTypeDesc($task->account_type);
            self::$logtitle = "RPA [{$accountTypeName}]发布任务[{$task->device_code}]";

            self::checkOnline($task->device_code, 'ws');
            self::setWsSelect();
            $publish = SvPublishSettingDetail::alias('ps')
                ->field('ps.*')
                ->join('sv_publish_setting_account s', 's.id = ps.publish_account_id')
                ->where('s.id', $task->sub_task_id)
                ->where('ps.device_code', '=', $task->device_code)
                ->where('ps.account', $task->account)
                ->where('ps.status', 'in', [0, 5])
                //->where('s.status', 'in', [1, 2])
                ->where('s.account_type', $task->account_type)
                ->where('ps.data_type', 0)
                ->where('ps.publish_time', '<=', date('Y-m-d H:i:s', time()))
                ->where('ps.publish_time', 'between', [date('Y-m-d H:i:s', $task->start_time), date('Y-m-d H:i:s', $task->end_time)])
                ->order('ps.publish_time asc')
                ->limit(1)
                ->findOrEmpty();

            if ($publish->isEmpty()) {
                if (is_callable($callback)) {
                    return $callback([
                        'status' => -1,
                        'remark' => '暂时没有可发布的内容',
                    ]);
                }
            }

            $material_url = explode(',', $publish['material_url']);
            if (count($material_url) > 12) {
                $material_url = array_slice($material_url, 0, 12);
            }
            $payload = array(
                'appType' => $task->account_type,
                'messageId' => 0,
                'type' => 5,
                'deviceId' => $task->device_code,
                'appVersion' => \app\common\enum\DeviceEnum::APP_VERSION,
                'content' => json_encode([
                    'publish_platform' => $task->account_type,
                    'material_id' => $publish['id'],
                    'title' => $publish['material_title'],
                    'type' => $publish['material_type'] ?? 1,
                    'list' => $material_url,
                    'isLocation' => !empty($publish['poi']) ? 1 : 0,
                    'location' => $publish['poi'],
                    'isScheduledTime' => true,
                    'scheduledTime' => $publish['publish_time'],
                    'taskId' => $task->id,
                    'body' => $publish['material_subtitle'],
                    'tag' => $publish['material_tag'] ?? '',
                    'pic' => FileService::getFileUrl($publish->pic ?? ''),
                ] + ((int)$task->account_type === DeviceEnum::ACCOUNT_TYPE_SPH ? [] : [
                    'is_ai_label' => SvDevice::publishAiLabel((string)$task->device_code),
                ]), JSON_UNESCAPED_UNICODE)
            );
            self::setLog($payload, 'publish');
            $channel = "device.{$publish['device_code']}.message";
            ChannelClient::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
            ChannelClient::publish($channel, [
                'data' => json_encode($payload)
            ]);
            self::setRpaPublishStatus($publish);


            if (is_callable($callback)) {
                return $callback([
                    'status' => 1,
                    'remark' => '任务执行中',
                    'publish_id' => $publish['id'],
                ]);
            }
        } catch (\Throwable $th) {
            self::setLog($th->getTraceAsString(), 'publish');
            $output->writeln("任务执行失败：" . $th->getMessage());
            if (is_callable($callback)) {
                return $callback([
                    'status' => 3,
                    'remark' => '任务执行失败：' . self::getErrorMsg($th),
                ]);
            }
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }


    public static function wechatCirclePublishTask(SvDeviceTask $task, Output $output, callable $callback)
    {
        try {
            self::$logtitle = "微圈发布任务[{$task->device_code}]";

            self::checkOnline($task->device_code, 'ws');

            $publish = AiWechatCircleTask::where('id', $task->sub_data_id)->where('send_status', 0)->where('auto_type', $task->auto_type)->findOrEmpty();
            if ($publish->isEmpty()) {
                self::setLog("微圈发布任务不存在:\n" . Db::getLastSql(), 'publish');
                return $callback([
                    'status' => -1,
                    'remark' => '微圈发布任务不存在',
                ]);
            }

            $payload = array(
                'appType' => $task->account_type,
                'messageId' => 0,
                'type' => 5,
                'deviceId' => $task->device_code,
                'appVersion' => \app\common\enum\DeviceEnum::APP_VERSION,
                'content' => json_encode([
                    'publish_platform' => DeviceEnum::PUBLISH_PLATFORM_WX,
                    'material_id' => $publish['id'],
                    'title' => $publish['content'] ?? '',
                    'type' => $publish['attachment_type'] === 1 ? 2 : 1,
                    'list' => $publish['attachment_content'],
                    'isLocation' => !empty($publish['poi']) ? 1 : 0,
                    'location' => $publish['poi'] ?? '',
                    'isScheduledTime' => true,
                    'scheduledTime' => $publish['send_time'],
                    'taskId' => $task->id,
                    'body' => $publish['content'],
                    'tag' => $publish['tag'] ?? '',
                    'comment' => $publish['comment'] ?? '',
                    'is_ai_label' => SvDevice::publishAiLabel((string)$task->device_code),

                ], JSON_UNESCAPED_UNICODE)
            );
            self::setLog($payload, 'publish');
            $channel = "device.{$publish['device_code']}.message";
            ChannelClient::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
            ChannelClient::publish($channel, [
                'data' => json_encode($payload)
            ]);

            $publish->send_status = 1;
            $publish->update_time = time();
            $publish->save();


            AiWechatCircleTaskConfig::where('id', $publish['task_config_id'])->update([
                'status' => 2,
                'update_time' => time(),
            ]);
            if (is_callable($callback)) {
                return $callback([
                    'status' => 1,
                    'remark' => '任务执行中',
                ]);
            }
        } catch (\Throwable $th) {
            self::setLog($th->getTraceAsString(), 'publish');
            $output->writeln("任务执行失败：" . $th->getMessage());
            if (is_callable($callback)) {
                return $callback([
                    'status' => 3,
                    'remark' => '任务执行失败：' . self::getErrorMsg($th),
                ]);
            }
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }

    public static function wechatCirclePublishCompletedTask(SvDeviceTask $task, Output $output)
    {
        try {
            $publish = AiWechatCircleTaskConfig::where('id', $task->sub_task_id)->where('status', 2)->where('auto_type', $task->auto_type)->findOrEmpty();
            if ($publish->isEmpty()) {
                self::setLog("微圈发布任务不存在:\n" . Db::getLastSql(), 'publish');
            }
            $publish->status = 3;
            $publish->update_time = time();
            $publish->save();
        } catch (\Throwable $th) {
            //throw $th;
        }
    }


    public static function wechatCircleThumbCommentTask(SvDeviceTask $task, Output $output, callable $callback)
    {
        try {
            self::$logtitle = "微圈点赞评论任务[{$task->device_code}]";

            self::checkOnline($task->device_code, 'ws');

            $comment = SvDeviceCircleLikeReplyAccount::where('id', $task->sub_data_id)->where('status', 0)->where('auto_type', $task->auto_type)->findOrEmpty();
            if ($comment->isEmpty()) {
                self::setLog("微圈点赞评论任务不存在:\n" . Db::getLastSql(), 'thumb_comment');
                return $callback([
                    'status' => -1,
                    'remark' => '微圈点赞评论任务不存在',
                ]);
            }
            $option = SvDeviceCircleLikeReply::where('id', $comment['circle_like_reply_id'])->findOrEmpty();
            if ($option->isEmpty()) {
                self::setLog("微圈点赞评论选项不存在:\n" . Db::getLastSql(), 'thumb_comment');
                return $callback([
                    'status' => -1,
                    'remark' => '微圈点赞评论选项不存在',
                ]);
            }


            // action 口径：1仅点赞 2仅评论 3点赞+评论；优先 live 配置覆盖任务快照
            $deviceFlags = CircleInteractionActionService::resolveDeviceFlagsFromOption($option);
            if ($deviceFlags['hasLiked'] !== 1 && $deviceFlags['hasComment'] !== 1) {
                self::setLog('微圈点赞评论未开启任何动作，终止下发', 'thumb_comment');
                return $callback([
                    'status' => -1,
                    'remark' => '未开启点赞或评论',
                ]);
            }
            $payload = array(
                'appType' => $task->account_type,
                'messageId' => 0,
                'type' => DeviceEnum::WECHAT_CIRCLE_LIKE_COMMENT,
                'deviceId' => $task->device_code,
                'appVersion' => \app\common\enum\DeviceEnum::APP_VERSION,
                'content' => json_encode([
                    'taskId' => $comment->id,
                    "hasLiked" => $deviceFlags['hasLiked'], //点赞
                    "hasComment" => $deviceFlags['hasComment'], //评论
                    "planCoverage" => $option->range, //当天   1、3天内   2、7天内
                    "interactionConut" => $option->number,  //互动数量
                    "timeInterval" => $option->interval,  //互动间隔/分钟
                    "commentType" => $option->comment_type,  //AI识别并评论   1、不评论   2、固定评论
                    "commentContent" =>  $option->comment ?? '', //固定评论内容
                    'account' => $task->account,
                    'account_type' => $task->account_type,
                    'start_time' => $task->start_time,
                    'end_time' => $task->end_time,
                    'time_interval' => ($task->end_time - $task->start_time) / 60,

                ], JSON_UNESCAPED_UNICODE)
            );
            self::setLog($payload, 'thumb_comment');
            $channel = "device.{$comment['device_code']}.message";
            ChannelClient::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
            ChannelClient::publish($channel, [
                'data' => json_encode($payload)
            ]);

            $comment->status = 1;
            $comment->update_time = time();
            $comment->save();

            if (is_callable($callback)) {
                return $callback([
                    'status' => 1,
                    'remark' => '任务执行中',
                ]);
            }
        } catch (\Throwable $th) {
            self::setLog($th->getTraceAsString(), 'thumb_comment');
            $output->writeln("任务执行失败：" . $th->getMessage());
            if (is_callable($callback)) {
                return $callback([
                    'status' => 3,
                    'remark' => '任务执行失败：' . self::getErrorMsg($th),
                ]);
            }
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }

    public static function wechatCircleThumbCommentCompletedTask(SvDeviceTask $task, Output $output)
    {
        try {
            $comment = SvDeviceCircleLikeReplyAccount::where('id', $task->sub_data_id)->where('status', 1)->where('auto_type', $task->auto_type)->findOrEmpty();
            if ($comment->isEmpty()) {
                self::setLog("微圈点赞评论任务不存在:\n" . Db::getLastSql(), 'thumb_comment');
            }
            $comment->status = 2;
            $comment->update_time = time();
            $comment->save();
        } catch (\Throwable $th) {
            //throw $th;
        }
    }



    public static function wechatRPATask(SvDeviceTask $task, Output $output, callable $callback)
    {
        try {
            $strategy = SvWechatStrategy::where('id', $task->sub_task_id)->findOrEmpty();
            if ($strategy->isEmpty()) {
                throw new \Exception("微账号RPA策略不存在:\n" . Db::getLastSql());
            }

            $payload = array(
                'type' => DeviceEnum::getTakeOverType($task->account_type), // 接管任务启动
                'appType' => $task->account_type,
                'content' => json_encode(array(
                    'task_id' => $task->id,
                    'task_type' => 2,
                    'deviceId' => $task->device_code,
                    'account' => $task->account,
                    'account_type' => $task->account_type,
                    'start_time' => $task->start_time,
                    'end_time' => $task->end_time,
                    'time_interval' => ceil(($task->end_time - $task->start_time) / 60),
                    'is_manual_agree' => $strategy->is_manual_agree,
                    'greet_strategy' => $strategy->greet_strategy,
                    'greet_content' => $strategy->greet_content,

                    'is_auto_group' => $strategy->is_auto_group,
                    'sales_wechat' => $strategy->sales_wechat,
                    'group_name_template' => $strategy->group_name_template,
                    'is_greeting' => $strategy->is_greeting,
                    'greeting_text' => $strategy->greeting_text,
                    'is_share_chats' => $strategy->is_share_chats,

                    'msg' => '个微接管任务运行'
                ), JSON_UNESCAPED_UNICODE),
                'deviceId' => $task->device_code,
                'appVersion' => \app\common\enum\DeviceEnum::APP_VERSION,
                'messageId' => 0,
            );
            self::setLog($payload, 'take_over');

            self::setLog($payload, 'take_over');
            $channel = "device.{$task->device_code}.message";
            ChannelClient::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
            ChannelClient::publish($channel, [
                'data' => json_encode($payload)
            ]);
            $strategy->status = 1;
            $strategy->update_time = time();
            $strategy->save();

            if (is_callable($callback)) {
                return $callback([
                    'status' => 1,
                    'remark' => '任务执行中',
                ]);
            }
        } catch (\Throwable $th) {
            self::setLog($th->getTraceAsString(), 'wechat');
            $output->writeln("任务执行失败：" . $th->getMessage());
            if (is_callable($callback)) {
                return $callback([
                    'status' => 3,
                    'remark' => '任务执行失败：' . self::getErrorMsg($th),
                ]);
            }
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }



    public static function cluesAddWechatFriendTask(SvDeviceTask $dtask, Output $output, bool $isFirst, callable $callback)
    {
        try {
            self::$logtitle = "自动批量加好友任务[{$dtask->device_code}]";
            self::checkOnline($dtask->device_code, 'ws');

            $manualTask = SvCrawlingManualTask::where('id', $dtask->sub_task_id)->findOrEmpty();
            // AI销售加微由 crawlingSaleManualTaskCron 独占下发，与线索来源无关
            if (!$manualTask->isEmpty() && (int)($manualTask->add_friend_type ?? 0) === 2) {
                return $callback([
                    'status' => 1,
                    'remark' => '任务执行中',
                ]);
            }


            $records = SvCrawlingManualTaskRecord::alias('a')
                ->field('a.*')
                ->field('t.add_type, t.add_number, t.add_interval_time, t.add_friends_prompt, t.add_remark_enable, t.remarks, t.wechat_id, t.wechat_reg_type')
                ->join('sv_crawling_manual_task t', 'a.task_id = t.id')
                ->where('t.status', 'in', [0, 1])
                ->where('a.status', 4)
                ->where('t.id', $dtask->sub_task_id)
                ->order('a.id', 'desc')
                //->limit(20)
                ->select()
                ->toArray();

            //print_r(Db::getLastSql()); die;
            $sendWechatIds = [];
            $add_interval_time = 10;
            foreach ($records as $record) {
                if (count($sendWechatIds) >= 10) {
                    break;
                }
                $task = SvCrawlingManualTask::where('id', $record['task_id'])->findOrEmpty();
                if ($task->isEmpty()) {
                    self::setLog("线索任务不存在:\n" . Db::getLastSql(), 'add_wechat');
                    $output->writeln("线索任务不存在:\n" . Db::getLastSql());
                    continue;
                }
                if ($task->completed_add_count >= $task->exec_add_count) {
                    $task->status = 3;
                    $task->update_time = time();
                    $task->save();
                    continue;
                } else {
                    if (is_null($task->start_time)) {
                        $task->start_time = time();
                    }
                    $task->status = 1;
                    $task->update_time = time();
                    $task->save();
                }

                $add_interval_time = (int)$record['add_interval_time'] > 0 ? (int)$record['add_interval_time'] : $add_interval_time;

                $wxPattern = '/^[a-zA-Z][a-zA-Z0-9_-]{5,19}$/';
                if (preg_match($wxPattern, $record['clue_wechat'])) {
                    $response = \app\common\service\ToolsService::Sv()->queryResult([
                        "string" => $record['clue_wechat'],
                    ]);
                    if (isset($response['code']) && (int)$response['code'] === 10005) {
                        self::setLog($response, 'add_wechat');
                        continue;
                    }
                    if (isset($response['code']) && (int)$response['code'] === 10000) {
                        if (is_null($response['data'])) {
                            self::setLog($record['clue_wechat'] . '该账号还未开始验证', 'add_wechat');
                            self::setLog($response, 'add_wechat');
                            $response = \app\common\service\ToolsService::Sv()->validateStrings([
                                "strings" => [$record['clue_wechat']],
                            ]);
                            self::setLog($response, 'add_wechat');
                            continue;
                        }

                        if (isset($response['data']['status']) && (int)$response['data']['status'] === 0) {
                            self::setLog($record['clue_wechat'] . '该账号还未完成验证,稍后再试', 'add_wechat');
                            self::setLog($response, 'add_wechat');
                            $response = \app\common\service\ToolsService::Sv()->validateStrings([
                                "strings" => [$record['clue_wechat']],
                            ]);
                            self::setLog($response, 'add_wechat');
                            continue;
                        }

                        if (isset($response['data']['valid']) && (bool)$response['data']['valid'] === false) {
                            // valid=false 时优先使用中台返回的 error 作为校验结果说明，error 为空时保留原文案
                            $invalidResult = \app\common\service\sv\WechatExistVerifyService::invalidErrorText($response) ?: '该线索经过校验为无效线索';
                            self::setLog($record['clue_wechat'] . '该账号不是有效的微信号,忽略,校验结果说明:' . $invalidResult, 'add_wechat');
                            self::setLog($response, 'add_wechat');
                            SvCrawlingManualTaskRecord::where('id', $record['id'])->update([
                                'status' => 0,
                                'result' => $invalidResult,
                                'update_time' => time(),
                            ]);
                            continue;
                        }
                    }
                }

                $wechat = SvAccount::where('device_code', $dtask->device_code)->where('type', 1)->limit(1)->findOrEmpty();
                if ($wechat->isEmpty()) {
                    SvCrawlingManualTaskRecord::where('id', $record['id'])->update([
                        'status' => 0,
                        'result' => '设备' . $dtask->device_code . ' 没有获取微信信息',
                        'update_time' => time(),
                    ]);
                    throw new \Exception('设备' . $dtask->device_code . ' 没有绑定微信账号');
                }

                $addRemark = self::_createGreetingMessage($record);
                $request = self::_sendChannelAddWechatMessage([
                    'WechatId' => $wechat['account'],
                    'DeviceCode' => $wechat['device_code'],
                    'Phones' => $record['clue_wechat'],
                    'message' => $addRemark, //ai生成打招呼消息
                ], $wechat, $record);
                array_push($sendWechatIds, [
                    // 'wechatId' => $wechat['account'],
                    // 'deviceCode' => $wechat['device_code'],
                    'friendWechatId' => $record['clue_wechat'],
                    'message' => $addRemark, //ai生成打招呼消息
                    //'taskId' => $request['TaskId'],
                    'recordId' => $record['id'],
                    'isManual' => 1,
                ]);
            }
            if (empty($sendWechatIds)) {
                    $dtask->end_time = time() + 60;
                    $dtask->remark = '无加微账号可加,任务结束';
                    $dtask->save();
            }
            if (!empty($sendWechatIds)) {
                $data = array(
                    'type' => DeviceEnum::RPA_ADD_WECHAT, // 自动加微任务启动
                    'appType' => 0,
                    'content' => json_encode(array(
                        'task_id' => $dtask->id,
                        'deviceId' => $dtask->device_code,
                        'account' => $dtask->account,
                        'account_type' => $dtask->account_type,
                        'start_time' => $dtask->start_time,
                        'end_time' => $dtask->end_time,
                        'time_interval' => ceil(($dtask->end_time - $dtask->start_time) / 60),
                        'send_wechat_ids' => $sendWechatIds,
                        'add_interval_time' => $add_interval_time,
                        'msg' => '加微任务运行'
                    ), JSON_UNESCAPED_UNICODE),
                    'deviceId' => $dtask->device_code,
                    'appVersion' => \app\common\enum\DeviceEnum::APP_VERSION,
                    'messageId' => 0,
                );
                self::setLog($data, 'add_wechat');
                $output->writeln(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                $channel = "device.{$dtask->device_code}.message";
                ChannelClient::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
                ChannelClient::publish($channel, [
                    'data' => json_encode($data)
                ]);
            }

            if (is_callable($callback)) {
                return $callback([
                    'status' => 1,
                    'remark' => '任务执行中',
                ]);
            }
        } catch (\Throwable $th) {
            self::setLog($th->getTraceAsString(), 'add_wechat');
            $output->writeln("任务执行失败：" . $th->getMessage());
            if (is_callable($callback)) {
                return $callback([
                    'status' => 3,
                    'remark' => '任务执行失败：' . self::getErrorMsg($th),
                ]);
            }
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }

    public static function cluesWechatTask(SvDeviceTask $dtask, Output $output, bool $isFirst, callable $callback)
    {
        try {
            self::$logtitle = "自动加好友任务[{$dtask->device_code}]";
            self::checkOnline($dtask->device_code, 'ws');
            $row = SvCrawlingWechatTask::where('id', $dtask->sub_task_id)->findOrEmpty();
            if ($row->isEmpty()) {
                throw new \Exception("加微任务不存在:\n" . Db::getLastSql());
            }

            $records = SvAddWechatRecord::alias('r')
                ->field('r.*, t.add_number, t.add_interval_time, t.add_friends_prompt, t.add_remark_enable, t.remarks, t.wechat_id, t.wechat_reg_type')
                ->join('sv_crawling_task t', 'r.crawling_task_id = t.id and t.delete_time is null')
                ->where('t.add_type', 1)
                ->where('r.device_code', $dtask->device_code)
                ->where('r.crawling_task_id', 'in', $row->craw_task_ids)
                ->where('t.auto_type', 0)
                ->where('r.channel', 1)
                ->where('r.status', 'in', [3, 4, 5])
                ->where('t.wechat_id', 'not in', ['', null]) // 过滤掉wechat_id为空的记录
                //->where('t.status', 'in', [1, 2]) // 过滤掉已完成、已暂停、已删除的任务
                ->whereRaw('t.exec_add_count > t.completed_add_count') // 过滤掉已执行加微次数大于等于注册类型的记录
                ->order('r.id', 'desc')
                ->select()
                ->toArray();

            //print_r(Db::getLastSql());die;
            $sendWechatIds = [];
            $add_interval_time = 10;
            foreach ($records as $record) {
                if (count($sendWechatIds) >= 10) {
                    break;
                }
                $task = SvCrawlingTask::where('id', $record['crawling_task_id'])->findOrEmpty();
                if ($task->isEmpty()) {
                    self::setLog("线索任务不存在：" . Db::getLastSql(), 'add_wechat');
                    continue;
                }
                if ($task->completed_add_count >= $task->exec_add_count) {
                    SvAddWechatRecord::where('crawling_task_id', $record['crawling_task_id'])
                        ->where('status', 'in', [3, 4, 5])
                        ->update([
                            'status' => 0,
                            'result' => '已完成当前添加任务',
                            'update_time' => time(),
                        ]);
                    self::setLog('已完成当前添加任务', 'add_wechat');
                    continue;
                }

                $add_interval_time = (int)$record['add_interval_time'] > 0 ? (int)$record['add_interval_time'] : $add_interval_time;
                $wxPattern = '/^[a-zA-Z][a-zA-Z0-9_-]{5,19}$/';
                if (preg_match($wxPattern, $record['reg_wechat'])) {
                    $response = \app\common\service\ToolsService::Sv()->queryResult([
                        "string" => $record['reg_wechat'],
                    ]);
                    if (isset($response['code']) && (int)$response['code'] === 10005) {
                        continue;
                    }

                    if (isset($response['code']) && (int)$response['code'] === 10000) {
                        if (is_null($response['data'])) {
                            self::setLog($record['reg_wechat'] . '该账号还未开始验证', 'add_wechat');
                            self::setLog($response, 'add_wechat');
                            $response = \app\common\service\ToolsService::Sv()->validateStrings([
                                "strings" => [$record['reg_wechat']],
                            ]);
                            self::setLog($response, 'add_wechat');
                            continue;
                        }

                        if (isset($response['data']['status']) && (int)$response['data']['status'] === 0) {
                            self::setLog($record['reg_wechat'] . '该账号还未完成验证,稍后再试', 'add_wechat');
                            self::setLog($response, 'add_wechat');
                            $response = \app\common\service\ToolsService::Sv()->validateStrings([
                                "strings" => [$record['reg_wechat']],
                            ]);
                            self::setLog($response, 'add_wechat');
                            continue;
                        }

                        if (isset($response['data']['valid']) && (bool)$response['data']['valid'] === false) {
                            // valid=false 时优先使用中台返回的 error 作为校验结果说明，error 为空时保留原文案
                            $invalidResult = \app\common\service\sv\WechatExistVerifyService::invalidErrorText($response) ?: '该线索经过校验为无效线索';
                            self::setLog($record['reg_wechat'] . '该账号不是有效的微信号,忽略,校验结果说明:' . $invalidResult, 'add_wechat');
                            self::setLog($response, 'add_wechat');
                            SvAddWechatRecord::where('id', $record['id'])->update([
                                'status' => 0,
                                'result' => $invalidResult,
                                'update_time' => time(),
                            ]);
                            $find = SvCrawlingRecord::where('user_id', $record['user_id'])
                                ->where('task_id', $record['crawling_task_id'])
                                ->where('reg_content', 'like', "%{$record['reg_wechat']}%")
                                ->limit(1)->findOrEmpty();
                            if (!$find->isEmpty()) {
                                $find->status = 2; //无效
                                $find->update_time = time();
                                $find->save();
                            }
                            continue;
                        } else {
                            $find = SvCrawlingRecord::where('user_id', $record['user_id'])
                                ->where('task_id', $record['crawling_task_id'])
                                ->where('reg_content', 'like', "%{$record['reg_wechat']}%")
                                ->limit(1)->findOrEmpty();
                            if (!$find->isEmpty()) {
                                $wx = explode(',', $find->reg_content);
                                $find->status = count($wx) > 1 ? 3 : 1; //3既有无效又有有效 1有效
                                $find->update_time = time();
                                $find->save();
                            }
                        }
                    }
                }


                $wechat = SvAccount::where('device_code', $dtask->device_code)->where('type', 1)->limit(1)->findOrEmpty();
                if ($wechat->isEmpty()) {
                    SvAddWechatRecord::where('id', $record['id'])->update([
                        'status' => 0,
                        'result' => '设备' . $dtask->device_code . ' 没有获取微信信息',
                        'update_time' => time(),
                    ]);
                    throw new \Exception('设备' . $dtask->device_code . ' 没有绑定微信账号');
                }
                $addRemark = self::_createGreetingMessage($record);
                self::sendCluesWechatMessage([
                    'WechatId' => $wechat['account'],
                    'DeviceCode' => $wechat['device_code'],
                    'Phones' => $record['reg_wechat'],
                    'message' => $addRemark, //ai生成打招呼消息
                ], $wechat, $record);
                array_push($sendWechatIds, [
                    // 'wechatId' => $wechat['account'],
                    // 'deviceCode' => $wechat['device_code'],
                    'friendWechatId' => $record['reg_wechat'],
                    'message' => $addRemark, //ai生成打招呼消息
                    //'taskId' => $record['task_id'],
                    'recordId' => $record['id'],
                    'isManual' => 0
                ]);
            }

            if (empty($sendWechatIds)) {
                $dtask->end_time = time() + 60;
                $dtask->remark = '无加微账号可加,任务结束';
                $dtask->save();
            }

            if (!empty($sendWechatIds)) {
                $data = array(
                    'type' => DeviceEnum::RPA_ADD_WECHAT, // 自动加微任务启动
                    'appType' => 0,
                    'content' => json_encode(array(
                        'task_id' => $dtask->id,
                        'deviceId' => $dtask->device_code,
                        'account' => $dtask->account,
                        'account_type' => $dtask->account_type,
                        'start_time' => $dtask->start_time,
                        'end_time' => $dtask->end_time,
                        'time_interval' => ceil(($dtask->end_time - $dtask->start_time) / 60),
                        'send_wechat_ids' => $sendWechatIds,
                        'add_interval_time' => $add_interval_time,
                        'msg' => '加微任务运行'
                    ), JSON_UNESCAPED_UNICODE),
                    'deviceId' => $dtask->device_code,
                    'appVersion' => \app\common\enum\DeviceEnum::APP_VERSION,
                    'messageId' => 0,
                );
                self::setLog($data, 'add_wechat');
                $output->writeln(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                $channel = "device.{$dtask->device_code}.message";
                ChannelClient::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
                ChannelClient::publish($channel, [
                    'data' => json_encode($data)
                ]);
            }

            if (is_callable($callback)) {
                return $callback([
                    'status' => 1,
                    'remark' => '任务执行中',
                ]);
            }
        } catch (\Throwable $th) {
            self::setLog($th->getTraceAsString(), 'wechat');
            $output->writeln("任务执行失败：" . $th->getMessage());
            if (is_callable($callback)) {
                return $callback([
                    'status' => 3,
                    'remark' => '任务执行失败：' . self::getErrorMsg($th),
                ]);
            }
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }

    // 接管任务
    public static function rpaTakeoverTask(SvDeviceTask $dtask, Output $output, callable $callback)
    {
        try {
            self::$logtitle = "接管任务{$dtask->device_code}";

            self::checkOnline($dtask->device_code, 'ws');

            $account = SvDeviceTakeOverTaskAccount::where('id', $dtask->sub_task_id)->findOrEmpty();
            if ($account->isEmpty()) {
                $output->writeln(Db::getLastSql());
                self::setLog('接管账号任务不存在：' . Db::getLastSql(), 'take_over');
                throw new \Exception('接管账号任务不存在');
            }

            $setting = SvDeviceTakeOverTask::where('id', $account->take_over_id)->findOrEmpty();
            if ($setting->isEmpty()) {
                $output->writeln(Db::getLastSql());
                self::setLog('接管任务不存在：' . Db::getLastSql(), 'take_over');
                throw new \Exception('接管任务不存在');
            }

            \app\common\model\sv\SvSetting::where('user_id', $dtask->user_id)
                ->where('account', $dtask->account)
                ->update([
                    'open_ai' => 1,
                    'takeover_mode' => 1,
                    'robot_id' => (int)$setting->task_type === 1 ? $setting->comment_robot_id : $setting->message_robot_id,
                ]);

            $data = array(
                'type' => DeviceEnum::getTakeOverType($dtask->account_type), // 接管任务启动
                'appType' => $dtask->account_type,
                'content' => json_encode(array(
                    'task_id' => $dtask->id,
                    'task_type' => $setting->task_type,
                    'deviceId' => $dtask->device_code,
                    'account' => $dtask->account,
                    'account_type' => $dtask->account_type,
                    'start_time' => $dtask->start_time,
                    'end_time' => $dtask->end_time,
                    'time_interval' => ceil(($dtask->end_time - $dtask->start_time) / 60),
                    'comment_type' => $dtask->account_type === 1 ? 3 : $setting->comment_type,
                    'comment_speech' => $setting->comment_speech,
                    'msg' => (int)$setting->task_type === 1 ? '评论任务运行' : '接管任务运行'
                ), JSON_UNESCAPED_UNICODE),
                'deviceId' => $dtask->device_code,
                'appVersion' => \app\common\enum\DeviceEnum::APP_VERSION,
                'messageId' => 0,
            );
            self::setLog($data, 'take_over');
            $output->writeln(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            $channel = "device.{$dtask->device_code}.message";
            ChannelClient::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
            ChannelClient::publish($channel, [
                'data' => json_encode($data)
            ]);

            SvDeviceTakeOverTask::where('id', $account->take_over_id)->update([
                'status' => DeviceEnum::TASK_STATUS_RUNNING,
                'update_time' => time(),
            ]);

            $account->status = DeviceEnum::TASK_STATUS_RUNNING;
            $account->update_time = time();
            $account->save();



            if (is_callable($callback)) {
                return $callback([
                    'status' => 1,
                    'remark' => '任务执行中',
                ]);
            }
        } catch (\Throwable $th) {
            self::setLog($th->getTraceAsString(), 'take_over');
            $output->writeln("任务执行失败：" . $th->getMessage());
            if (is_callable($callback)) {
                return $callback([
                    'status' => 3,
                    'remark' => '任务执行失败：' . self::getErrorMsg($th),
                ]);
            }
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }

    // 接管任务完成
    public static function rpaTakeoverEndTask(SvDeviceTask $dtask, Output $output, callable $callback)
    {
        try {
            self::$logtitle = "接管任务结束{$dtask->device_code}";
            self::checkOnline($dtask->device_code, 'ws');

            $account = SvDeviceTakeOverTaskAccount::where('id', $dtask->sub_task_id)->findOrEmpty();
            if ($account->isEmpty()) {
                $output->writeln(Db::getLastSql());
                throw new \Exception('接管账号任务不存在');
            }


            $account->status = DeviceEnum::TASK_STATUS_FINISHED;
            $account->update_time = time();
            $account->save();

            if (is_callable($callback)) {
                return $callback([
                    'status' => 2,
                    'remark' => '接管任务执行结束',
                ]);
            }
        } catch (\Throwable $th) {
            self::setLog($th->getTraceAsString(), 'take_over');
            $output->writeln("任务执行失败：" . $th->getMessage());
            if (is_callable($callback)) {
                return $callback([
                    'status' => 3,
                    'remark' => '任务执行失败：' . self::getErrorMsg($th),
                ]);
            }
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }

    public static function rpaMaintainAccountTask(SvDeviceTask $dtask, Output $output, callable $callback)
    {
        try {
            self::$logtitle = "养号任务{$dtask->device_code}";
            self::checkOnline($dtask->device_code, 'ws');

            $account = SvDeviceActiveAccount::where('id', $dtask->sub_task_id)->findOrEmpty();
            if ($account->isEmpty()) {
                $output->writeln(Db::getLastSql());
                self::setLog('养号任务不存在：' . Db::getLastSql(), 'active');
                throw new \Exception('养号任务不存在');
            }

            $data = array(
                'type' => DeviceEnum::getMaintainAccountType($dtask->account_type), // 养号任务启动
                'appType' => $dtask->account_type,
                'content' => json_encode(array(
                    'task_id' => $dtask->sub_task_id,
                    'deviceId' => $dtask->device_code,
                    'account' => $dtask->account,
                    'account_type' => $dtask->account_type,
                    'start_time' => $dtask->start_time,
                    'end_time' => $dtask->end_time,
                    'time_interval' => ceil(($dtask->end_time - $dtask->start_time) / 60),
                    'msg' => '养号任务运行'
                ), JSON_UNESCAPED_UNICODE),
                'deviceId' => $dtask->device_code,
                'appVersion' => \app\common\enum\DeviceEnum::APP_VERSION,
                'messageId' => 0,
            );
            self::setLog($data, 'active');
            $output->writeln(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            $channel = "device.{$dtask->device_code}.message";
            ChannelClient::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
            ChannelClient::publish($channel, [
                'data' => json_encode($data)
            ]);

            SvDeviceActive::where('id', $account->active_id)->update([
                'status' => DeviceEnum::TASK_STATUS_RUNNING,
                'update_time' => time(),
            ]);

            $account->status = DeviceEnum::TASK_STATUS_RUNNING;
            $account->update_time = time();
            $account->save();



            if (is_callable($callback)) {
                return $callback([
                    'status' => 1,
                    'remark' => '任务执行中',
                ]);
            }
        } catch (\Throwable $th) {
            self::setLog($th->getTraceAsString(), 'active');
            $output->writeln("任务执行失败：" . $th->getMessage());
            if (is_callable($callback)) {
                return $callback([
                    'status' => 3,
                    'remark' => '任务执行失败：' . self::getErrorMsg($th),
                ]);
            }
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }

    // 养号任务完成
    public static function rpaMaintainAccountEndTask(SvDeviceTask $dtask, Output $output, callable $callback)
    {
        try {
            self::$logtitle = "养号任务结束{$dtask->device_code}";
            self::checkOnline($dtask->device_code, 'ws');

            $account = SvDeviceActiveAccount::where('id', $dtask->sub_task_id)->findOrEmpty();
            if ($account->isEmpty()) {
                $output->writeln(Db::getLastSql());
                throw new \Exception('养号任务不存在');
            }


            $account->status = DeviceEnum::TASK_STATUS_FINISHED;
            $account->update_time = time();
            $account->save();



            if (is_callable($callback)) {
                return $callback([
                    'status' => 2,
                    'remark' => '养号任务执行结束',
                ]);
            }
        } catch (\Throwable $th) {
            self::setLog($th->getTraceAsString(), 'active');
            $output->writeln("任务执行失败：" . $th->getMessage());
            if (is_callable($callback)) {
                return $callback([
                    'status' => 3,
                    'remark' => '任务执行失败：' . self::getErrorMsg($th),
                ]);
            }
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }


    // 评论区评论任务
    public static function touchCommentToCommentTask(SvDeviceTask $dtask, Output $output, callable $callback)
    {
        try {
            self::$logtitle = "评论区评论任务{$dtask->device_code}";
            self::checkOnline($dtask->device_code, 'ws');

            $account = SvLeadScrapingSettingAccount::where('id', $dtask->sub_task_id)->where('task_type', 1)->findOrEmpty();
            if ($account->isEmpty()) {
                $output->writeln(Db::getLastSql());
                self::setLog('评论区评论任务不存在：' . Db::getLastSql(), 'comment');
                throw new \Exception('评论区评论任务不存在');
            }

            $setting = SvLeadScrapingSetting::where('id', $account->scraping_id)->where('task_type', 1)->findOrEmpty();
            if ($setting->isEmpty()) {
                $output->writeln(Db::getLastSql());
                self::setLog('评论区评论任务设置不存在：' . Db::getLastSql(), 'comment');
                throw new \Exception('评论区评论任务设置不存在');
            }

            $data = array(
                'type' => DeviceEnum::TASK_COMMENT_TO_COMMENT, // 评论区评论任务启动
                'appType' => $dtask->account_type,
                'content' => json_encode(array(
                    'task_id' => $dtask->sub_task_id,
                    'auto_type' => $dtask->auto_type,
                    'deviceId' => $dtask->device_code,
                    'account' => $dtask->account,
                    'account_type' => $dtask->account_type,
                    'startTime' => $dtask->start_time,
                    'endTime' => $dtask->end_time,
                    'timeInterval' => ($dtask->end_time - $dtask->start_time) / 60,
                    'keyword' => self::getKeywords($setting->industry, $setting->city ?? ''),
                    'gender' => $setting->gender ?? '不限',
                    'hasLiked' => $setting->is_like,
                    'hasFollowed' => $setting->is_follow,
                    'commentContents' => !empty($setting->content) ? json_decode($setting->content, true) : [],
                    'filteredKeywords' => !empty($setting->filter) ? json_decode($setting->filter, true) : [], // ,
                    'commentCount' => (int)($setting->send_num ?? 0) <= 0 ? 30 : (int)$setting->send_num,
                    'dmCount' => (int)($setting->send_num ?? 0) <= 0 ? 30 : (int)$setting->send_num,
                    'noteViewCount' => \app\api\logic\device\DyCommentLeadsLogic::resolveAutoNoteViewCount(
                        (int)($setting->industry_num ?? 0),
                        (int)($setting->send_num ?? 0),
                        (int)($dtask->auto_type ?? 0)
                    ),
                    'industry_type' => $setting->industry_type ?? 0,
                    'city' => $setting->city ?? '',
                    'is_content_author' => $setting->is_content_author ?? 0,
                    'is_execed_clues' => $setting->is_execed_clues ?? 0,
                    'is_touch_like' => $setting->is_like ?? 0,
                    'is_touch_follow' => $setting->is_follow ?? 0,
                    'content_publish_day' => AiPersonaTrafficConfig::normalizeContentPublishDay($setting->content_publish_day ?? 0),
                    'comment_publish_day' => $setting->comment_publish_day ?? 0,
                    'ip_address' => $setting->ip_address ?? [],
                    'is_note_like' => $setting->is_like ?? 0,
                    'touchType' => (int)($setting->touch_type ?? 1),
                    'agentId' => (int)($setting->agent_id ?? 0),
                    'msg' => '评论区评论任务运行'
                ), JSON_UNESCAPED_UNICODE),
                'deviceId' => $dtask->device_code,
                'appVersion' => \app\common\enum\DeviceEnum::APP_VERSION,
                'messageId' => 0,
            );
            self::setLog($data, 'comment');
            $output->writeln(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            $channel = "device.{$dtask->device_code}.message";
            ChannelClient::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
            ChannelClient::publish($channel, [
                'data' => json_encode($data)
            ]);
            TaskAckStore::recordDispatch((string)$dtask->device_code, DeviceEnum::TASK_COMMENT_TO_COMMENT, (int)$dtask->sub_task_id);

            $account->status = DeviceEnum::TASK_STATUS_RUNNING;
            $account->update_time = time();
            $account->save();



            if (is_callable($callback)) {
                return $callback([
                    'status' => 1,
                    'remark' => '任务执行中',
                ]);
            }
        } catch (\Throwable $th) {
            self::setLog($th->getTraceAsString(), 'comment');
            $output->writeln("任务执行失败：" . $th->getMessage());
            if (is_callable($callback)) {
                return $callback([
                    'status' => 3,
                    'remark' => '任务执行失败：' . self::getErrorMsg($th),
                ]);
            }
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }




    // 评论区私信任务
    public static function touchCommentToMsgTask(SvDeviceTask $dtask, Output $output, callable $callback)
    {
        try {
            self::$logtitle = "评论区私信任务{$dtask->device_code}";
            self::checkOnline($dtask->device_code, 'ws');

            $account = SvLeadScrapingSettingAccount::where('id', $dtask->sub_task_id)->where('task_type', 2)->findOrEmpty();
            if ($account->isEmpty()) {
                $output->writeln(Db::getLastSql());
                self::setLog('评论区私信任务不存在：' . Db::getLastSql(), 'msg');
                throw new \Exception('评论区私信任务不存在');
            }

            $setting = SvLeadScrapingSetting::where('id', $account->scraping_id)->where('task_type', 2)->findOrEmpty();
            if ($setting->isEmpty()) {
                $output->writeln(Db::getLastSql());
                self::setLog('评论区私信任务设置不存在：' . Db::getLastSql(), 'msg');
                throw new \Exception('评论区私信任务设置不存在');
            }

            $data = array(
                'type' => DeviceEnum::TASK_COMMENT_TO_MSG, // 评论区私信任务启动
                'appType' => $dtask->account_type,
                'content' => json_encode(array(
                    'task_id' => $dtask->sub_task_id,
                    'auto_type' => $dtask->auto_type,
                    'deviceId' => $dtask->device_code,
                    'account' => $dtask->account,
                    'account_type' => $dtask->account_type,
                    'startTime' => $dtask->start_time,
                    'endTime' => $dtask->end_time,
                    'timeInterval' => ($dtask->end_time - $dtask->start_time) / 60,
                    'keyword' => self::getKeywords($setting->industry, $setting->city ?? ''),
                    'gender' => $setting->gender ?? '不限',
                    'commentContents' => !empty($setting->content) ? json_decode($setting->content, true) : [],
                    'filteredKeywords' => !empty($setting->filter) ? json_decode($setting->filter, true) : [], // ,
                    'commentCount' => (int)($setting->send_num ?? 0) <= 0 ? 30 : (int)$setting->send_num,
                    'dmCount' => (int)($setting->send_num ?? 0) <= 0 ? 30 : (int)$setting->send_num,
                    'noteViewCount' => \app\api\logic\device\DyCommentLeadsLogic::resolveAutoNoteViewCount(
                        (int)($setting->industry_num ?? 0),
                        (int)($setting->send_num ?? 0),
                        (int)($dtask->auto_type ?? 0)
                    ),
                    'industry_type' => $setting->industry_type ?? 0,
                    'city' => $setting->city ?? '',
                    'is_content_author' => $setting->is_content_author ?? 0,
                    'is_execed_clues' => $setting->is_execed_clues ?? 0,
                    'is_touch_like' => $setting->is_like ?? 0,
                    'is_touch_follow' => $setting->is_follow ?? 0,
                    'content_publish_day' => AiPersonaTrafficConfig::normalizeContentPublishDay($setting->content_publish_day ?? 0),
                    'comment_publish_day' => $setting->comment_publish_day ?? 0,
                    'ip_address' => $setting->ip_address ?? [],
                    'is_note_like' => $setting->is_like ?? 0,
                    'touchType' => (int)($setting->touch_type ?? 1),
                    'agentId' => (int)($setting->agent_id ?? 0),
                    'msg' => '评论区私信任务运行'
                ), JSON_UNESCAPED_UNICODE),
                'deviceId' => $dtask->device_code,
                'appVersion' => \app\common\enum\DeviceEnum::APP_VERSION,
                'messageId' => 0,
            );
            self::setLog($data, 'msg');
            $output->writeln(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            $channel = "device.{$dtask->device_code}.message";
            ChannelClient::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
            ChannelClient::publish($channel, [
                'data' => json_encode($data)
            ]);
            TaskAckStore::recordDispatch((string)$dtask->device_code, DeviceEnum::TASK_COMMENT_TO_MSG, (int)$dtask->sub_task_id);

            $account->status = DeviceEnum::TASK_STATUS_RUNNING;
            $account->update_time = time();
            $account->save();

            if (is_callable($callback)) {
                return $callback([
                    'status' => 1,
                    'remark' => '任务执行中',
                ]);
            }
        } catch (\Throwable $th) {
            self::setLog($th->getTraceAsString(), 'msg');
            $output->writeln("任务执行失败：" . $th->getMessage());
            if (is_callable($callback)) {
                return $callback([
                    'status' => 3,
                    'remark' => '任务执行失败：' . self::getErrorMsg($th),
                ]);
            }
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }


    // 留痕获客任务
    public static function touchCommentToMarkClueTask(SvDeviceTask $dtask, Output $output, callable $callback)
    {
        try {
            self::$logtitle = "留痕获客任务{$dtask->device_code}";
            self::checkOnline($dtask->device_code, 'ws');

            $account = SvLeadScrapingSettingAccount::where('id', $dtask->sub_task_id)->where('task_type', 3)->findOrEmpty();
            if ($account->isEmpty()) {
                $output->writeln(Db::getLastSql());
                self::setLog('留痕获客任务不存在：' . Db::getLastSql(), 'mark');
                throw new \Exception('留痕获客任务不存在');
            }

            $setting = SvLeadScrapingSetting::where('id', $account->scraping_id)->where('task_type', 3)->findOrEmpty();
            if ($setting->isEmpty()) {
                $output->writeln(Db::getLastSql());
                self::setLog('留痕获客任务设置不存在：' . Db::getLastSql(), 'mark');
                throw new \Exception('留痕获客任务设置不存在');
            }

            $data = array(
                'type' => DeviceEnum::TASK_COMMENT_TO_MARK_CLUE, // 留痕获客任务启动
                'appType' => $dtask->account_type,
                'content' => json_encode(array(
                    'task_id' => $dtask->sub_task_id,
                    'auto_type' => $dtask->auto_type,
                    'deviceId' => $dtask->device_code,
                    'account' => $dtask->account,
                    'account_type' => $dtask->account_type,
                    'startTime' => $dtask->start_time,
                    'endTime' => $dtask->end_time,
                    'timeInterval' => ($dtask->end_time - $dtask->start_time) / 60,
                    'keyword' => self::getKeywords($setting->industry, $setting->city ?? ''),
                    'hasLiked' => $setting->is_like,
                    'hasFollowed' => $setting->is_follow,
                    'commentContents' => !empty($setting->content) ? json_decode($setting->content, true) : [],
                    'filteredKeywords' => !empty($setting->filter) ? json_decode($setting->filter, true) : [],
                    'commentCount' => (int)($setting->send_num ?? 0) <= 0 ? 30 : (int)$setting->send_num,
                    'dmCount' => (int)($setting->send_num ?? 0) <= 0 ? 30 : (int)$setting->send_num,
                    'noteViewCount' => \app\api\logic\device\DyCommentLeadsLogic::resolveAutoNoteViewCount(
                        (int)($setting->industry_num ?? 0),
                        (int)($setting->send_num ?? 0),
                        (int)($dtask->auto_type ?? 0)
                    ),
                    'industry_type' => $setting->industry_type ?? 0,
                    'city' => $setting->city ?? '',
                    'is_content_author' => $setting->is_content_author ?? 0,
                    'is_execed_clues' => $setting->is_execed_clues ?? 0,
                    'content_publish_day' => AiPersonaTrafficConfig::normalizeContentPublishDay($setting->content_publish_day ?? 0),
                    'comment_publish_day' => (int)$setting->comment_publish_day ? (int)$setting->comment_publish_day : 360,
                    'ip_address' => $setting->ip_address ?? [],
                    'is_touch_like' => in_array(1, $setting->marker_method) ? 1 : 0,
                    'is_touch_follow' => in_array(2, $setting->marker_method) ? 1 : 0,
                    'is_note_like' => in_array(3, $setting->marker_method) ? 1 : 0, //点赞作品
                    'is_note_comment' => in_array(4, $setting->marker_method) ? 1 : 0, //评论作品
                    'is_note_collect' => in_array(5, $setting->marker_method) ? 1 : 0, //收藏作品
                    'msg' => '留痕获客任务运行'
                ), JSON_UNESCAPED_UNICODE),
                'deviceId' => $dtask->device_code,
                'appVersion' => \app\common\enum\DeviceEnum::APP_VERSION,
                'messageId' => 0,
            );
            self::setLog($data, 'mark');
            $output->writeln(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            $channel = "device.{$dtask->device_code}.message";
            ChannelClient::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
            ChannelClient::publish($channel, [
                'data' => json_encode($data)
            ]);
            TaskAckStore::recordDispatch((string)$dtask->device_code, DeviceEnum::TASK_COMMENT_TO_MARK_CLUE, (int)$dtask->sub_task_id);

            $account->status = DeviceEnum::TASK_STATUS_RUNNING;
            $account->update_time = time();
            $account->save();



            if (is_callable($callback)) {
                return $callback([
                    'status' => 1,
                    'remark' => '任务执行中',
                ]);
            }
        } catch (\Throwable $th) {
            self::setLog($th->getTraceAsString(), 'mark');
            $output->writeln("任务执行失败：" . $th->getMessage());
            if (is_callable($callback)) {
                return $callback([
                    'status' => 3,
                    'remark' => '任务执行失败：' . self::getErrorMsg($th),
                ]);
            }
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }

    public static function dyCommentLeadsTask(SvDeviceTask $dtask, Output $output, callable $callback)
    {
        try {
            self::$logtitle = "抖音评论区获客任务{$dtask->device_code}";
            self::checkOnline($dtask->device_code, 'ws');

            $account = SvLeadScrapingSettingAccount::where('id', $dtask->sub_task_id)
                ->where('task_type', DeviceEnum::AUTO_TASK_SCENE_DY_COMMENT_LEADS)
                ->findOrEmpty();
            if ($account->isEmpty()) {
                throw new \Exception('抖音评论区获客任务不存在');
            }
            $setting = SvLeadScrapingSetting::where('id', $account->scraping_id)
                ->where('task_type', DeviceEnum::AUTO_TASK_SCENE_DY_COMMENT_LEADS)
                ->findOrEmpty();
            if ($setting->isEmpty()) {
                throw new \Exception('抖音评论区获客任务配置不存在');
            }

            $scan = is_array($setting->ip_address) ? $setting->ip_address : [];
            $data = [
                'type' => DeviceEnum::TASK_DY_COMMENT_LEADS,
                'appType' => DeviceEnum::ACCOUNT_TYPE_DY,
                'content' => json_encode([
                    'task_id' => $dtask->sub_task_id,
                    'device_task_id' => $dtask->id,
                    'auto_type' => $dtask->auto_type,
                    'deviceId' => $dtask->device_code,
                    'account' => $dtask->account,
                    'account_type' => DeviceEnum::ACCOUNT_TYPE_DY,
                    'startTime' => $dtask->start_time,
                    'endTime' => $dtask->end_time,
                    'timeInterval' => ($dtask->end_time - $dtask->start_time) / 60,
                    'keyword' => InterceptKeywordService::normalizeKeywords($setting->industry ?? []),
                    'filteredKeywords' => InterceptKeywordService::normalizeKeywords($setting->filter ?? []),
                    'commentContents' => [],
                    'hasLiked' => 0,
                    'hasFollowed' => 0,
                    'is_touch_like' => 0,
                    'is_touch_follow' => 0,
                    'is_note_like' => 0,
                    'is_note_comment' => 0,
                    'is_note_collect' => 0,
                    'commentCount' => (int)($setting->send_num ?? 0) <= 0 ? 30 : (int)$setting->send_num,
                    'noteViewCount' => \app\api\logic\device\DyCommentLeadsLogic::resolveNoteViewCount(
                        (int)($setting->industry_num ?? 0),
                        (int)($setting->send_num ?? 0)
                    ),
                    'miss_action' => 'skip',
                    'contact_phone' => (int)($scan['contact_phone'] ?? 1),
                    'contact_wechat' => (int)($scan['contact_wechat'] ?? 1),
                    'scan_bio' => 1,
                    'scan_cover' => 1,
                    'scan_dyid' => 0,
                    'msg' => '抖音评论区获客任务运行',
                ], JSON_UNESCAPED_UNICODE),
                'deviceId' => $dtask->device_code,
                'appVersion' => DeviceEnum::APP_VERSION,
                'messageId' => 0,
            ];
            self::setLog($data, 'dy_comment_leads');
            $output->writeln(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            $channel = "device.{$dtask->device_code}.message";
            ChannelClient::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
            ChannelClient::publish($channel, [
                'data' => json_encode($data),
            ]);

            $account->status = DeviceEnum::TASK_STATUS_RUNNING;
            $account->update_time = time();
            $account->save();

            if (is_callable($callback)) {
                return $callback([
                    'status' => 1,
                    'remark' => '任务执行中',
                ]);
            }
        } catch (\Throwable $th) {
            self::setLog($th->getTraceAsString(), 'dy_comment_leads');
            $output->writeln('任务执行失败：' . $th->getMessage());
            if (is_callable($callback)) {
                return $callback([
                    'status' => 3,
                    'remark' => '任务执行失败：' . self::getErrorMsg($th),
                ]);
            }
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }

        public static function sphThumbTask(SvDeviceTask $dtask, Output $output, callable $callback)
    {
        try {
            self::$logtitle = "视频号点赞任务[{$dtask->device_code}]";
            self::checkOnline($dtask->device_code, 'ws');


            $find = \app\common\model\sv\SvDeviceTakeOverTaskAccount::field('*')
                ->where('id', $dtask->sub_task_id)
                ->where('device_code', '=', $dtask->device_code)
                ->where('account_type', $dtask->account_type)
                ->limit(1)
                ->findOrEmpty();
            if ($find->isEmpty()) {
                $output->writeln(Db::getLastSql());
                self::setLog('视频号点赞任务设置不存在：' . Db::getLastSql(), 'thumb_task_task');
                throw new \Exception('视频号点赞任务设置不存在');
            }


            $payload = array(
                'appType' => $dtask->account_type,
                'messageId' => 0,
                'type' => DeviceEnum::SPH_TAKE_THUMB,
                'deviceId' => $dtask->device_code,
                'appVersion' => \app\common\enum\DeviceEnum::APP_VERSION,
                'content' => json_encode([
                    'task_id' => $dtask->sub_task_id,
                    'auto_type' => 1,
                    'account' => $dtask->account,
                    'account_type' => $dtask->account_type,
                    'start_time' => $dtask->start_time,
                    'end_time' => $dtask->end_time,
                    'comment_type' => 3,
                    'msg' => '视频号点赞任务运行',
                ], JSON_UNESCAPED_UNICODE)
            );
            self::setLog($payload, 'thumb_task_task');
            $channel = "device.{$dtask->device_code}.message";
            ChannelClient::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
            ChannelClient::publish($channel, [
                'data' => json_encode($payload)
            ]);

            if (is_callable($callback)) {
                return $callback([
                    'status' => 1,
                    'remark' => '任务执行中',
                ]);
            }
        } catch (\Throwable $th) {
            self::setLog($th->getTraceAsString(), 'thumb_task_task');
            $output->writeln("任务执行失败：" . $th->getMessage());
            if (is_callable($callback)) {
                return $callback([
                    'status' => 3,
                    'remark' => '任务执行失败：' . self::getErrorMsg($th),
                ]);
            }
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }

    /**
     * 视频号点赞任务完成
     */
    public static function sphThumbCompletedTask(SvDeviceTask $task, Output $output) {}

    /**
     * 同城曝光任务
     */
    public static function sameCityExposureTask(SvDeviceTask $dtask, Output $output, callable $callback)
    {
        try {
            self::$logtitle = "同城曝光任务[{$dtask->device_code}]";

            self::checkOnline($dtask->device_code, 'ws');

            $find = \app\common\model\sv\SvCityExposureTask::alias('ps')
                ->field('ps.*')
                ->join('sv_city_exposure_task_account s', 's.city_exposure_id = ps.id')
                ->where('s.id', $dtask->sub_task_id)
                ->where('s.device_code', '=', $dtask->device_code)
                ->where('s.account_type', $dtask->account_type)
                ->limit(1)
                ->findOrEmpty();
            if ($find->isEmpty()) {
                $output->writeln(Db::getLastSql());
                self::setLog('同城曝光任务设置不存在：' . Db::getLastSql(), 'mark');
                throw new \Exception('同城曝光任务设置不存在');
            }

            $payload = array(
                'appType' => $dtask->account_type,
                'messageId' => 0,
                'type' => DeviceEnum::TASK_SAME_CITY_EXPOSURE,
                'deviceId' => $dtask->device_code,
                'appVersion' => \app\common\enum\DeviceEnum::APP_VERSION,
                'content' => json_encode([
                    'taskId' => $dtask->sub_task_id,
                    'auto_type' => 0,
                    'radius' => $find->radius,
                    'interval_time' => $find->interval_time,
                    'visit_num' => $find->visit_num,
                    'account_feature' => $find->account_feature,
                    'account' => $dtask->account,
                    'account_type' => $dtask->account_type,
                    'start_time' => $dtask->start_time,
                    'end_time' => $dtask->end_time,
                    'msg' => '同城曝光任务运行',
                ], JSON_UNESCAPED_UNICODE)
            );
            self::setLog($payload, 'same_city_exposure');
            $channel = "device.{$dtask->device_code}.message";
            ChannelClient::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
            ChannelClient::publish($channel, [
                'data' => json_encode($payload)
            ]);

            if (is_callable($callback)) {
                return $callback([
                    'status' => 1,
                    'remark' => '任务执行中',
                ]);
            }
        } catch (\Throwable $th) {
            self::setLog($th->getTraceAsString(), 'same_city_exposure');
            $output->writeln("任务执行失败：" . $th->getMessage());
            if (is_callable($callback)) {
                return $callback([
                    'status' => 3,
                    'remark' => '任务执行失败：' . self::getErrorMsg($th),
                ]);
            }
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }

    /**
     * 同城曝光任务完成
     */
    public static function sameCityExposureCompletedTask(SvDeviceTask $task, Output $output) {}

    /**
     * 同城截流任务
     */
    public static function sameCityCutoffTask(SvDeviceTask $dtask, Output $output, callable $callback)
    {
        try {
            self::$logtitle = "同城视频截流任务[{$dtask->device_code}]";

            self::checkOnline($dtask->device_code, 'ws');

            $find = \app\common\model\sv\SvCityTouchTask::alias('ps')
                ->field('ps.*')
                ->join('sv_city_touch_task_account s', 's.city_touch_id = ps.id')
                ->where('s.id', $dtask->sub_task_id)
                ->where('s.device_code', '=', $dtask->device_code)
                ->where('s.account_type', $dtask->account_type)
                ->limit(1)
                ->findOrEmpty();
            if ($find->isEmpty()) {
                $output->writeln(Db::getLastSql());
                self::setLog('同城视频截流任务设置不存在：' . Db::getLastSql(), 'mark');
                throw new \Exception('同城视频截流任务设置不存在');
            }

            $setting = \app\common\model\aiPersona\AiPersonaAgentConfig::where('persona_id', $find->persona_id)->findOrEmpty();
            if ($setting->isEmpty()) {
                $output->writeln(Db::getLastSql());
                self::setLog('同城视频截流任务话术设置不存在：' . Db::getLastSql(), 'mark');
                throw new \Exception('同城视频截流任务话术设置不存在');
            }
            $find->comment_speech = $setting->shutoff_comment_speech;
            $find->message_speech = $setting->shutoff_msg_speech;

            $payload = array(
                'appType' => $dtask->account_type,
                'messageId' => 0,
                'type' => DeviceEnum::TASK_SAME_CITY_CUTOFF,
                'deviceId' => $dtask->device_code,
                'appVersion' => \app\common\enum\DeviceEnum::APP_VERSION,
                'content' => json_encode([
                    'taskId' => $dtask->sub_task_id,
                    'task_type' => $find->task_type, //1 评论 2 私信
                    'auto_type' => 0,
                    'radius' => $find->radius,
                    'account_feature' => $find->account_feature,
                    'marker_method' => $find->marker_method,
                    'chat_type' => $find->chat_type,
                    'interval_time' => $find->interval_time,
                    'watch_time' => $find->watch_time,
                    'gender' => $find->gender,
                    'old' => $find->old,
                    'region' => $find->region,
                    'city' => $find->city,
                    'send_num' => $find->send_num,
                    'like_num' => $find->like_num,
                    'comment_num' => $find->comment_num,
                    'comment_fans_num' => $find->comment_fans_num,
                    'comment_follow_num' => $find->comment_follow_num,
                    'filter' => $find->filter,
                    'nickname_filter' => $find->nickname_filter,
                    'comment_speech' => $find->comment_speech,
                    'message_speech' => $find->message_speech,
                    'account' => $dtask->account,
                    'account_type' => $dtask->account_type,
                    'start_time' => $dtask->start_time,
                    'end_time' => $dtask->end_time,
                    'msg' => '同城视频截流任务运行',
                ], JSON_UNESCAPED_UNICODE)
            );
            self::setLog($payload, 'same_city_cutoff');
            $channel = "device.{$dtask->device_code}.message";
            ChannelClient::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
            ChannelClient::publish($channel, [
                'data' => json_encode($payload)
            ]);

            if (is_callable($callback)) {
                return $callback([
                    'status' => 1,
                    'remark' => '任务执行中',
                ]);
            }
        } catch (\Throwable $th) {
            self::setLog($th->getTraceAsString(), 'same_city_exposure');
            $output->writeln("任务执行失败：" . $th->getMessage());
            if (is_callable($callback)) {
                return $callback([
                    'status' => 3,
                    'remark' => '任务执行失败：' . self::getErrorMsg($th),
                ]);
            }
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }

    /**
     * 同城截流任务完成
     */
    public static function sameCityCutoffCompletedTask(SvDeviceTask $task, Output $output) {}

    /**
     * 团购任务
     */
    public static function groupBuyTask(SvDeviceTask $dtask, Output $output, callable $callback)
    {
        try {
            self::$logtitle = "团购任务[{$dtask->device_code}]";

            self::checkOnline($dtask->device_code, 'ws');

            $find = \app\common\model\sv\SvGroupBuyTask::alias('ps')
                ->field('ps.*')
                ->join('sv_group_buy_task_account s', 's.group_buy_id = ps.id')
                ->where('s.id', $dtask->sub_task_id)
                ->where('s.device_code', '=', $dtask->device_code)
                ->where('s.account_type', $dtask->account_type)
                ->limit(1)
                ->findOrEmpty();
            if ($find->isEmpty()) {
                $output->writeln(Db::getLastSql());
                self::setLog('团购任务设置不存在：' . Db::getLastSql(), 'group_buy_task');
                throw new \Exception('团购任务设置不存在');
            }


            $setting = \app\common\model\aiPersona\AiPersonaAgentConfig::where('persona_id', $find->persona_id)->findOrEmpty();
            if ($setting->isEmpty()) {
                $output->writeln(Db::getLastSql());
                self::setLog('团购任务话术设置不存在：' . Db::getLastSql(), 'group_buy_task');
                throw new \Exception('团购任务话术设置不存在');
            }
            $find->comment_speech = $setting->shutoff_comment_speech;
            $find->message_speech = $setting->shutoff_msg_speech;

            $payload = array(
                'appType' => $dtask->account_type,
                'messageId' => 0,
                'type' => DeviceEnum::TASK_GROUP_BUY,
                'deviceId' => $dtask->device_code,
                'appVersion' => \app\common\enum\DeviceEnum::APP_VERSION,
                'content' => json_encode([
                    'taskId' => $dtask->sub_task_id,
                    'task_type' => $find->task_type,
                    'auto_type' => 0,
                    'account_feature' => $find->account_feature,
                    'marker_method' => $find->marker_method,
                    'chat_type' => $find->chat_type,
                    //'like_type' => $find->like_type,
                    'group_type' => $find->group_type,
                    'group_buy_type' => $find->group_buy_type,
                    'send_num' => $find->send_num,
                    //'radius' => $find->radius,
                    'interval_time' => $find->interval_time,
                    'watch_time' => $find->watch_time,
                    //'content_publish_day' => $find->content_publish_day,
                    'comment_offset' => $find->comment_offset,
                    'gender' => $find->gender,
                    'old' => $find->old,
                    'region' => $find->region,
                    'city' => $find->city,
                    'comment_keyword' => $find->comment_keyword,
                    'filter' => $find->filter,
                    'nickname_filter' => $find->nickname_filter,
                    'comment_speech' => $find->comment_speech,
                    'message_speech' => $find->message_speech,
                    'account' => $dtask->account,
                    'account_type' => $dtask->account_type,
                    'start_time' => $dtask->start_time,
                    'end_time' => $dtask->end_time,
                    'msg' => '团购任务运行',
                ], JSON_UNESCAPED_UNICODE)
            );
            self::setLog($payload, 'group_buy_task');
            $channel = "device.{$dtask->device_code}.message";
            ChannelClient::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
            ChannelClient::publish($channel, [
                'data' => json_encode($payload)
            ]);

            if (is_callable($callback)) {
                return $callback([
                    'status' => 1,
                    'remark' => '任务执行中',
                ]);
            }
        } catch (\Throwable $th) {
            self::setLog($th->getTraceAsString(), 'group_buy_task');
            $output->writeln("任务执行失败：" . $th->getMessage());
            if (is_callable($callback)) {
                return $callback([
                    'status' => 3,
                    'remark' => '任务执行失败：' . self::getErrorMsg($th),
                ]);
            }
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }

    /**
     * 团购任务完成
     */
    public static function groupBuyCompletedTask(SvDeviceTask $task, Output $output) {}

    public static function getKeywords(string $keywords, string $city): array
    {
        $keywords = json_decode($keywords, true) ?? [];
        foreach ($keywords as $key => $item) {
            $keywords[$key] = "{$city}{$item}";
        }
        return $keywords;
    }

    private static function _sendChannelAddWechatMessage(array $payload, SvAccount $wechat, array $record)
    {
        $request = [
            'DeviceId' => $payload['DeviceCode'],
            'WeChatId' => $payload['WechatId'],
            'Phones' => [$payload['Phones']],
            'Message' => $payload['message'],
            'TaskId' => time() . (1000 + (int)$record['id']),
            'Remark' => $payload['Remark'] ?? '',
        ];
        try {
            //进程通信

            self::setLog($request, 'add_wechat');
            // $content = \app\common\workerman\wechat\handlers\client\AddFriendsTaskHandler::handle($request);
            // $message = new \Jubo\JuLiao\IM\Wx\Proto\TransportMessage();
            // $message->setMsgType($content['MsgType']);
            // $any = new \Google\Protobuf\Any();
            // $any->pack($content['Content']);
            // $message->setContent($any);
            // $pushMessage = $message->serializeToString();

            // $channel = "socket.{$payload['DeviceCode']}.message";
            // self::setLog('channel: ' . $channel, 'add_wechat');

            // \Channel\Client::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
            // \Channel\Client::publish($channel, [
            //     'data' => is_array($pushMessage) ? json_encode($pushMessage) : $pushMessage
            // ]);
            //$wechat->add_num += 1;
            // $wechat->is_cooling = 0;
            // $wechat->cooling_time = 0;
            // $wechat->update_time = time();
            // $wechat->save();

            AiWechatLog::create([
                'user_id' => $wechat->user_id,
                'wechat_id' => $wechat->account,
                'log_type' => 0,
                'friend_id' => $payload['Phones'],
                'create_time' => time()
            ]);
            SvCrawlingManualTaskRecord::where('id', $record['id'])->update([
                'wechat_no' => $wechat->account,
                'wechat_name' => $wechat->nickname,
                'wechat_avatar' => $wechat->avatar,
                'remark' => $request['Message'],
                'exec_task_id' => $request['TaskId'],
                'exec_time' => date('Y-m-d H:i:s', time()),
                'status' => 2,
                'result' => '执行中',
                'update_time' => time(),
            ]);

            $completed_add_count = SvCrawlingManualTask::where('id', $record['task_id'])->value('completed_add_count');
            SvCrawlingManualTask::where('id', $record['task_id'])->update([
                'completed_add_count' => $completed_add_count + 1,
                'status' => 1,
                'update_time' => time(),
            ]);
            return $request;
        } catch (\Throwable $e) {
            self::setLog('异常信息' . $e->getTraceAsString(), 'add_wechat');
            throw new \Exception($e->getMessage(), $e->getCode());
        }
        return $request;
    }

    private static function sendCluesWechatMessage(array $payload, SvAccount $wechat, array $record): void
    {
        try {
            //进程通信
            $message = [
                'DeviceId' => $payload['DeviceCode'],
                'WeChatId' => $payload['WechatId'],
                'Phones' => [$payload['Phones']],
                'Message' => $payload['message'],
                'TaskId' => $record['task_id'],
                'Remark' => $payload['Remark'] ?? '',
            ];
            self::setLog($message, 'add_wechat');
            // $content = \app\common\workerman\wechat\handlers\client\AddFriendsTaskHandler::handle($message);
            // $message = new \Jubo\JuLiao\IM\Wx\Proto\TransportMessage();
            // $message->setMsgType($content['MsgType']);
            // $any = new \Google\Protobuf\Any();
            // $any->pack($content['Content']);
            // $message->setContent($any);
            // $pushMessage = $message->serializeToString();

            // $channel = "socket.{$payload['DeviceCode']}.message";
            // self::setLog('channel: ' . $channel, 'add_wechat');

            // \Channel\Client::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
            // \Channel\Client::publish($channel, [
            //     'data' => is_array($pushMessage) ? json_encode($pushMessage) : $pushMessage
            // ]);
            //$wechat->add_num += 1;
            $wechat->is_cooling = 0;
            $wechat->cooling_time = 0;
            $wechat->update_time = time();
            $wechat->save();

            AiWechatLog::create([
                'user_id' => $wechat->user_id,
                'wechat_id' => $wechat->account,
                'log_type' => AiWechatLog::TYPE_ACCEPT_FRIEND,
                'friend_id' => $payload['Phones'],
                'create_time' => time()
            ]);
            SvAddWechatRecord::where('id', $record['id'])->update([
                'wechat_no' => $wechat->account,
                'wechat_name' => $wechat->nickname,
                'wechat_avatar' => $wechat->avatar,
                'remark' => $payload['message'] ?? '',
                'status' => 2,
                'result' => '执行中',
                'update_time' => time(),
            ]);

            $completed_add_count = SvCrawlingTask::where('id', $record['crawling_task_id'])->value('completed_add_count');
            SvCrawlingTask::where('id', $record['crawling_task_id'])->update([
                'completed_add_count' => $completed_add_count + 1,
                'update_time' => time(),
            ]);
            //return $message;
        } catch (\Throwable $e) {
            self::setLog('异常信息' . $e, 'add_wechat');
        }
        //return [];
    }

    private static function _createGreetingMessage(array $task)
    {
        if (isset($task['add_remark_enable']) && (int)$task['add_remark_enable'] === 1) {
            $remarks = json_decode($task['remarks'], true) ?? [];
            $remark = $remarks[array_rand($remarks)] ?? '您好！';
            return $remark;
        }
        return '';
    }


    /**
     * @param array|\ArrayAccess $publish
     */
    private static function setRpaPublishStatus(array|\ArrayAccess $publish): void
    {
        try {

            $detail = SvPublishSettingDetail::where('id', $publish['id'])->findOrEmpty();
            if (!$detail->isEmpty()) {
                $detail->save([
                    'status' => 3,
                    'update_time' => time(),
                    'exec_time' => time()
                ]);
                self::setLog('发布数据状态更新成功:' . $publish['id'], 'publish');
            } else {
                $publish['message'] = '待发布数据丢失:';
                $logPublish = is_object($publish) && method_exists($publish, 'toArray') ? $publish->toArray() : (array)$publish;
                self::setLog($logPublish, 'publish');
            }


            $account = SvPublishSettingAccount::where('id', $publish['publish_account_id'])->findOrEmpty();
            if (!$account->isEmpty()) {
                $account->save([
                    'status' => 1,
                    'update_time' => time(),
                    'published_count' => Db::raw('published_count+1'),
                ]);

                SvPublishSetting::where('id', $detail['publish_id'])->update([
                    'update_time' => time(),
                    'status' => 2,
                ]);
                self::setLog('发布账号数据更新成功:' . $publish['publish_account_id'], 'publish');
            } else {

                $account['message'] = '待发布账号数据丢失:';
                $logAccount = is_object($account) && method_exists($account, 'toArray') ? $account->toArray() : (array)$account;
                self::setLog($logAccount, 'publish');
            }
        } catch (\Exception $e) {
            self::setLog('_setPublishStatus' . $e, 'error');
            throw new \Exception($e->getMessage(), $e->getCode());
        }
    }

    public static function dySearchWechatTask(SvDeviceTask $dtask, Output $output, callable $callback)
    {
        try {
            self::$logtitle = "抖音获客加微任务[{$dtask->device_code}]";
            $task = SvDySearchTask::where('id', $dtask->sub_task_id)->findOrEmpty();
            if ($task->isEmpty()) {
                if (is_callable($callback)) {
                    return $callback([
                        'status' => 2,
                        'remark' => '获客任务不存在或已删除',
                    ]);
                }
                return;
            }
            $decision = DySearchWechatDispatchService::decide((int)$task->status, (int)$task->add_type);
            if ($decision['action'] !== DySearchWechatDispatchService::ACTION_RUN) {
                self::setLog(
                    $decision['remark'] . ' task_id=' . $task->id . ' device=' . $dtask->device_code,
                    'dy_search'
                );
                if (is_callable($callback)) {
                    return $callback([
                        'status' => $decision['status'],
                        'remark' => $decision['remark'],
                    ]);
                }
                return;
            }
            if ((int)$task->status === 3) {
                self::setLog('搜寻已完成，继续加微 task_id=' . $task->id . ' device=' . $dtask->device_code, 'dy_search');
            }

            DySearchWechatVerifyService::recycleStuckDispatch((int)$task->id);
            $used = (int)SvAddWechatRecord::where('dy_search_task_id', $task->id)
                ->where('channel', DySearchIntentionMapper::ADD_CHANNEL)
                ->where('device_code', $dtask->device_code)
                ->where('status', 'in', [1, 2])
                ->count();
            $quota = DySearchWechatDispatchService::dispatchQuota((int)$task->add_number, $used, 10);
            if ($quota < 1) {
                if (is_callable($callback)) {
                    return $callback([
                        'status' => 2,
                        'remark' => '已达加微次数上限',
                    ]);
                }
                return;
            }

            $records = self::loadDySearchAddWechatRecords($task, (string)$dtask->device_code);
            if (DySearchWechatDispatchService::shouldVerifyPending(
                $records === [],
                DySearchWechatVerifyService::hasPendingVerify((int)$task->id)
            )) {
                self::setLog('加微队列为空，先校验本任务未处理微信号 task_id=' . $task->id, 'dy_search');
                DySearchWechatVerifyService::verifyPendingForTask((int)$task->id, time() + 20);
                $records = self::loadDySearchAddWechatRecords($task, (string)$dtask->device_code);
            }

            if ($records === []) {
                if (is_callable($callback)) {
                    return $callback([
                        'status' => 1,
                        'remark' => '暂无待加微客资，等待获客入库',
                    ]);
                }
                return;
            }

            $wechat = self::resolveDySearchWechatAccount(
                (string)$dtask->device_code,
                (string)($task->wechat_id ?? ''),
                (int)$task->user_id
            );
            if ($wechat === null) {
                self::setLog(
                    '指定的加微微信不属于该设备，等待 task_id=' . $task->id
                    . ' device=' . $dtask->device_code
                    . ' wechat_id=' . (string)($task->wechat_id ?? ''),
                    'dy_search'
                );
                if (is_callable($callback)) {
                    return $callback([
                        'status' => 1,
                        'remark' => '指定的加微微信不属于该设备，等待',
                    ]);
                }
                return;
            }

            try {
                self::checkOnline($dtask->device_code, 'ws');
            } catch (\Throwable $e) {
                self::setLog('设备不在线，等待加微：' . $e->getMessage(), 'dy_search');
                if (is_callable($callback)) {
                    return $callback([
                        'status' => 1,
                        'remark' => '设备不在线，等待',
                    ]);
                }
                return;
            }

            $sendWechatIds = [];
            $addIntervalTime = (int)$task->add_interval_time > 0 ? (int)$task->add_interval_time : 10;
            $greeting = self::dySearchGreetingMessage($task);
            foreach ($records as $record) {
                if (count($sendWechatIds) >= $quota) {
                    break;
                }
                $recordId = (int)($record['id'] ?? 0);
                if ($recordId < 1) {
                    continue;
                }
                $regWechat = trim((string)($record['reg_wechat'] ?? ''));
                if ($regWechat !== '' && ServiceContactFilter::isServiceContact($regWechat)) {
                    SvAddWechatRecord::where('id', $recordId)
                        ->where('status', 'in', DySearchWechatVerifyService::DISPATCH_STATUSES)
                        ->update([
                            'status' => DySearchWechatVerifyService::ADD_STATUS_INVALID,
                            'result' => '官方服务号，派发前拦截',
                            'update_time' => time(),
                        ]);
                    self::setLog('抖音获客加微派发拦截官方服务号 record_id=' . $recordId . ' 联系方式=' . $regWechat, 'dy_search');
                    continue;
                }
                $claimed = SvAddWechatRecord::where('id', $recordId)
                    ->where('status', 'in', DySearchWechatVerifyService::DISPATCH_STATUSES)
                    ->update([
                        'wechat_no' => $wechat['account'] ?? '',
                        'wechat_name' => $wechat['nickname'] ?? '',
                        'wechat_avatar' => $wechat['avatar'] ?? '',
                        'remark' => $greeting,
                        'status' => 2,
                        'result' => '执行中',
                        'update_time' => time(),
                    ]);
                if ((int)$claimed < 1) {
                    continue;
                }
                $sendWechatIds[] = [
                    'friendWechatId' => $record['reg_wechat'],
                    'message' => $greeting,
                    'recordId' => $recordId,
                    'isManual' => 0,
                ];
                $addIntervalTime = (int)($record['add_interval_time'] ?? 0) > 0
                    ? (int)$record['add_interval_time']
                    : $addIntervalTime;
            }

            if ($sendWechatIds === []) {
                if (is_callable($callback)) {
                    return $callback([
                        'status' => 1,
                        'remark' => '暂无待加微客资，等待获客入库',
                    ]);
                }
                return;
            }

            $data = array(
                'type' => DeviceEnum::RPA_ADD_WECHAT,
                'appType' => 0,
                'content' => json_encode(array(
                    'task_id' => $dtask->id,
                    'deviceId' => $dtask->device_code,
                    'account' => $wechat['account'],
                    'account_type' => 1,
                    'start_time' => $dtask->start_time,
                    'end_time' => $dtask->end_time,
                    'time_interval' => ceil(($dtask->end_time - $dtask->start_time) / 60),
                    'send_wechat_ids' => $sendWechatIds,
                    'add_interval_time' => $addIntervalTime,
                    'msg' => '抖音获客加微任务运行'
                ), JSON_UNESCAPED_UNICODE),
                'deviceId' => $dtask->device_code,
                'appVersion' => \app\common\enum\DeviceEnum::APP_VERSION,
                'messageId' => 0,
            );
            self::setLog('抖音获客加微下发 task_id=' . $task->id . ' device=' . $dtask->device_code . ' 条数=' . count($sendWechatIds), 'dy_search');
            self::setLog($data, 'add_wechat');
            $output->writeln(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            $channel = "device.{$dtask->device_code}.message";
            ChannelClient::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
            ChannelClient::publish($channel, [
                'data' => json_encode($data)
            ]);

            foreach ($sendWechatIds as $item) {
                AiWechatLog::create([
                    'user_id' => $wechat->user_id,
                    'wechat_id' => $wechat->account,
                    'log_type' => AiWechatLog::TYPE_ACCEPT_FRIEND,
                    'friend_id' => $item['friendWechatId'],
                    'create_time' => time(),
                ]);
            }
            $wechat->is_cooling = 0;
            $wechat->cooling_time = 0;
            $wechat->update_time = time();
            $wechat->save();

            if (is_callable($callback)) {
                return $callback([
                    'status' => 1,
                    'remark' => '任务执行中',
                ]);
            }
        } catch (\Throwable $th) {
            self::setLog('抖音获客加微下发失败：' . $th->getMessage() . ' device=' . $dtask->device_code . ' sub_task_id=' . $dtask->sub_task_id, 'dy_search');
            $output->writeln('加微任务检查失败：' . $th->getMessage());
            if (is_callable($callback)) {
                return $callback([
                    'status' => 1,
                    'remark' => '加微下发失败，等待',
                ]);
            }
        }
    }

    public static function dyCommentLeadsWechatTask(SvDeviceTask $dtask, Output $output, callable $callback)
    {
        try {
            self::$logtitle = "抖音评论区获客加微任务[{$dtask->device_code}]";
            $setting = SvLeadScrapingSetting::where('id', $dtask->sub_task_id)
                ->where('task_type', DeviceEnum::AUTO_TASK_SCENE_DY_COMMENT_LEADS)
                ->findOrEmpty();
            if ($setting->isEmpty()) {
                if (is_callable($callback)) {
                    return $callback([
                        'status' => 2,
                        'remark' => '获客任务不存在或已删除',
                    ]);
                }
                return;
            }
            $addFriend = DyCommentLeadsLogic::addFriendConfig($setting);
            $decision = DySearchWechatDispatchService::decide(1, (int)$addFriend['add_type']);
            if ($decision['action'] !== DySearchWechatDispatchService::ACTION_RUN) {
                self::setLog(
                    $decision['remark'] . ' setting_id=' . $setting->id . ' device=' . $dtask->device_code,
                    'dy_comment_leads'
                );
                if (is_callable($callback)) {
                    return $callback([
                        'status' => $decision['status'],
                        'remark' => $decision['remark'],
                    ]);
                }
                return;
            }

            $used = (int)SvAddWechatRecord::where('dy_comment_leads_task_id', $setting->id)
                ->where('channel', DyCommentLeadsIntentionMapper::ADD_CHANNEL)
                ->where('device_code', $dtask->device_code)
                ->where('status', 'in', [1, 2])
                ->count();
            $quota = DySearchWechatDispatchService::dispatchQuota((int)$addFriend['add_number'], $used, 10);
            if ($quota < 1) {
                if (is_callable($callback)) {
                    return $callback([
                        'status' => 2,
                        'remark' => '已达加微次数上限',
                    ]);
                }
                return;
            }

            $records = self::loadDyCommentLeadsAddWechatRecords((int)$setting->id, (string)$dtask->device_code);
            if ($records === []) {
                if (is_callable($callback)) {
                    return $callback([
                        'status' => 1,
                        'remark' => '暂无待加微客资，等待获客入库',
                    ]);
                }
                return;
            }

            $wechat = self::resolveDySearchWechatAccount(
                (string)$dtask->device_code,
                (string)($addFriend['wechat_id'] ?? ''),
                (int)$setting->user_id
            );
            if ($wechat === null) {
                self::setLog(
                    '指定的加微微信不属于该设备，等待 setting_id=' . $setting->id
                    . ' device=' . $dtask->device_code
                    . ' wechat_id=' . (string)($addFriend['wechat_id'] ?? ''),
                    'dy_comment_leads'
                );
                if (is_callable($callback)) {
                    return $callback([
                        'status' => 1,
                        'remark' => '指定的加微微信不属于该设备，等待',
                    ]);
                }
                return;
            }

            try {
                self::checkOnline($dtask->device_code, 'ws');
            } catch (\Throwable $e) {
                self::setLog('设备不在线，等待加微：' . $e->getMessage(), 'dy_comment_leads');
                if (is_callable($callback)) {
                    return $callback([
                        'status' => 1,
                        'remark' => '设备不在线，等待',
                    ]);
                }
                return;
            }

            $sendWechatIds = [];
            $addIntervalTime = (int)$addFriend['add_interval_time'] > 0 ? (int)$addFriend['add_interval_time'] : 10;
            $greeting = self::dySearchGreetingMessage($addFriend);
            foreach ($records as $record) {
                if (count($sendWechatIds) >= $quota) {
                    break;
                }
                $recordId = (int)($record['id'] ?? 0);
                if ($recordId < 1) {
                    continue;
                }
                $regWechat = trim((string)($record['reg_wechat'] ?? ''));
                if ($regWechat !== '' && ServiceContactFilter::isServiceContact($regWechat)) {
                    SvAddWechatRecord::where('id', $recordId)
                        ->where('status', 'in', DySearchWechatVerifyService::DISPATCH_STATUSES)
                        ->update([
                            'status' => DySearchWechatVerifyService::ADD_STATUS_INVALID,
                            'result' => '官方服务号，派发前拦截',
                            'update_time' => time(),
                        ]);
                    continue;
                }
                $claimed = SvAddWechatRecord::where('id', $recordId)
                    ->where('status', 'in', DySearchWechatVerifyService::DISPATCH_STATUSES)
                    ->update([
                        'wechat_no' => $wechat['account'] ?? '',
                        'wechat_name' => $wechat['nickname'] ?? '',
                        'wechat_avatar' => $wechat['avatar'] ?? '',
                        'remark' => $greeting,
                        'status' => 2,
                        'result' => '执行中',
                        'update_time' => time(),
                    ]);
                if ((int)$claimed < 1) {
                    continue;
                }
                $sendWechatIds[] = [
                    'friendWechatId' => $record['reg_wechat'],
                    'message' => $greeting,
                    'recordId' => $recordId,
                    'isManual' => 0,
                ];
            }

            if ($sendWechatIds === []) {
                if (is_callable($callback)) {
                    return $callback([
                        'status' => 1,
                        'remark' => '暂无待加微客资，等待获客入库',
                    ]);
                }
                return;
            }

            $data = array(
                'type' => DeviceEnum::RPA_ADD_WECHAT,
                'appType' => 0,
                'content' => json_encode(array(
                    'task_id' => $dtask->id,
                    'deviceId' => $dtask->device_code,
                    'account' => $wechat['account'],
                    'account_type' => 1,
                    'start_time' => $dtask->start_time,
                    'end_time' => $dtask->end_time,
                    'time_interval' => ceil(($dtask->end_time - $dtask->start_time) / 60),
                    'send_wechat_ids' => $sendWechatIds,
                    'add_interval_time' => $addIntervalTime,
                    'msg' => '抖音评论区获客加微任务运行'
                ), JSON_UNESCAPED_UNICODE),
                'deviceId' => $dtask->device_code,
                'appVersion' => \app\common\enum\DeviceEnum::APP_VERSION,
                'messageId' => 0,
            );
            self::setLog('抖音评论区获客加微下发 setting_id=' . $setting->id . ' device=' . $dtask->device_code . ' 条数=' . count($sendWechatIds), 'dy_comment_leads');
            self::setLog($data, 'add_wechat');
            $output->writeln(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            $channel = "device.{$dtask->device_code}.message";
            ChannelClient::connect('127.0.0.1', env('WORKERMAN.CHANNEL_PROT', 2206));
            ChannelClient::publish($channel, [
                'data' => json_encode($data)
            ]);

            foreach ($sendWechatIds as $item) {
                AiWechatLog::create([
                    'user_id' => $wechat->user_id,
                    'wechat_id' => $wechat->account,
                    'log_type' => AiWechatLog::TYPE_ACCEPT_FRIEND,
                    'friend_id' => $item['friendWechatId'],
                    'create_time' => time(),
                ]);
            }
            $wechat->is_cooling = 0;
            $wechat->cooling_time = 0;
            $wechat->update_time = time();
            $wechat->save();

            if (is_callable($callback)) {
                return $callback([
                    'status' => 1,
                    'remark' => '任务执行中',
                ]);
            }
        } catch (\Throwable $th) {
            self::setLog('抖音评论区获客加微下发失败：' . $th->getMessage() . ' device=' . $dtask->device_code . ' sub_task_id=' . $dtask->sub_task_id, 'dy_comment_leads');
            $output->writeln('加微任务检查失败：' . $th->getMessage());
            if (is_callable($callback)) {
                return $callback([
                    'status' => 1,
                    'remark' => '加微下发失败，等待',
                ]);
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function loadDyCommentLeadsAddWechatRecords(int $settingId, string $deviceCode): array
    {
        return SvAddWechatRecord::where('dy_comment_leads_task_id', $settingId)
            ->where('channel', DyCommentLeadsIntentionMapper::ADD_CHANNEL)
            ->where('device_code', $deviceCode)
            ->where('status', 'in', DySearchWechatVerifyService::DISPATCH_STATUSES)
            ->order('id', 'desc')
            ->limit(50)
            ->select()
            ->toArray();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function loadDySearchAddWechatRecords(SvDySearchTask $task, string $deviceCode): array
    {
        return SvAddWechatRecord::alias('r')
            ->field('r.*, t.add_number, t.add_interval_time, t.add_remark_enable, t.remarks, t.wechat_id')
            ->join('sv_dy_search_task t', 'r.dy_search_task_id = t.id and t.delete_time is null')
            ->where('r.dy_search_task_id', $task->id)
            ->where('r.channel', DySearchIntentionMapper::ADD_CHANNEL)
            ->where('r.device_code', $deviceCode)
            ->where('r.status', 'in', DySearchWechatVerifyService::DISPATCH_STATUSES)
            ->order('r.id', 'desc')
            ->limit(50)
            ->select()
            ->toArray();
    }

    /**
     * 按任务指定的 wechat_id 在该设备上取微信，不回落到第一条。
     */
    private static function resolveDySearchWechatAccount(string $deviceCode, string $wechatId, int $userId): ?SvAccount
    {
        $tokens = DySearchAccountNormalizer::splitWechatIds($wechatId);
        if ($tokens === [] || $deviceCode === '') {
            return null;
        }

        $query = SvAccount::where('device_code', $deviceCode)->where('type', 1);
        if ($userId > 0) {
            $query->where('user_id', $userId);
        }
        $found = $query->where('account', 'in', $tokens)->findOrEmpty();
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

        $query = SvAccount::where('device_code', $deviceCode)->where('type', 1);
        if ($userId > 0) {
            $query->where('user_id', $userId);
        }
        $found = $query->where('id', 'in', $ids)->findOrEmpty();
        return $found->isEmpty() ? null : $found;
    }

    /**
     * @param array|\ArrayAccess $task
     */
    private static function dySearchGreetingMessage($task): string
    {
        if ((int)($task['add_remark_enable'] ?? 0) !== 1) {
            return '';
        }
        $remarks = $task['remarks'] ?? [];
        if (is_string($remarks)) {
            $decoded = json_decode($remarks, true);
            $remarks = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($remarks) || $remarks === []) {
            return '';
        }
        $remarks = array_values(array_filter(array_map('trim', $remarks), function ($item) {
            return $item !== '';
        }));
        if ($remarks === []) {
            return '';
        }
        return (string)$remarks[array_rand($remarks)];
    }

    private static function checkOnline(string $deviceCode, string $type = 'wx')
    {
        try {
            if ($type == 'wx') {
                self::setWxSelect();

                $isOnline = self::redis()->get("device:{$deviceCode}:status");
                if (empty($isOnline) || $isOnline !== 'online') {
                    throw new \Exception("设备:{$deviceCode} 不在线");
                }
            } else {
                self::setWsSelect();
                $isOnline = self::redis()->get("xhs:device:{$deviceCode}:status");
                if (empty($isOnline) || $isOnline !== 'online') {
                    throw new \Exception("设备:{$deviceCode} 不在线");
                }
            }
        } catch (\Throwable $th) {
            //throw $th;
            throw new \Exception($th->getMessage(), $th->getCode());
        }
    }


    private static function redis(): Redis
    {
        self::$redisInstance = new Redis([
            'host'        => env('redis.HOST', '127.0.0.1'),
            'port'        => env('redis.PORT', 6379),
            'password'    => env('redis.PASSWORD', '123456'),
            'select'      => self::$redisSelect,
            //'select'      => env('redis.WS_SELECT', 8),
            'timeout'     => 0,
            'persistent'  => true,
        ]);
        return self::$redisInstance;
    }

    private static function setWxSelect()
    {
        self::$redisSelect = env('redis.WX_SELECT', 9);
    }

    private static function setWsSelect()
    {
        self::$redisSelect = env('redis.WS_SELECT', 8);
    }


    private static function setLog(array|string $content, string $level = 'info'): void
    {
        if (is_array($content)) {
            $content = (string)json_encode($content, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        }
        Log::channel('device')->{$level}(self::$logtitle . "\n" . $content);
    }

    private static function getErrorMsg(\Throwable $e): string
    {
        $error = $e->getMessage();
        if (strpos($error, 'scocket') !== false) {
            $error = 'socket服务器连接失败';
        }
        return $error;
    }
}
