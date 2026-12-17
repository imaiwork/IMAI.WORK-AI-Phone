<?php

namespace app\common\workerman\rpa\handlers\xhs;

use app\common\enum\user\AccountLogEnum;
use app\common\model\chat\ModelsSetting;
use app\common\model\ChatPrompt;
use app\common\model\kb\KbRobot;
use app\common\model\sv\SvAccount;
use app\common\model\sv\SvAccountContact;
use app\common\model\sv\SvAccountKeyword;
use app\common\model\sv\SvAccountLog;
use app\common\model\sv\SvAddWechatRecord;
use app\common\model\sv\SvDevice;
use app\common\model\sv\SvPrivateMessage;
use app\common\model\sv\SvReplyStrategy;
use app\common\model\sv\SvRobotKeyword;
use app\common\model\sv\SvWechatStrategy;
use app\common\model\wechat\AiWechatLog;
use app\common\service\aiPersona\AiPersonaOptionService;
use app\common\service\sv\ServiceContactFilter;
use app\common\service\sv\GroupTriggerKeywordMatcher;
use app\common\service\sv\SvSphClueDedupService;
use app\common\service\sv\WechatContactExtractor;
use app\common\service\sv\XhsPrivateMessageAiChatService;
use app\common\service\sv\XhsPrivateMessageInboundFilter;
use app\common\service\sv\XhsPrivateMessageReplyAllocator;
use app\common\service\sv\XhsPrivateMessageWriteGuard;
use app\common\workerman\rpa\BaseMessageHandler;
use app\common\workerman\rpa\WorkerEnum;
use think\facade\Db;
use Workerman\Connection\TcpConnection;
use Workerman\Timer;

class MessageHandler extends BaseMessageHandler
{
    protected string $account;
    protected string $accountType;
    protected string $friendId;
    protected string $friendName;
    protected string $deviceCode;
    protected array $request;
    protected string $taskId;
    protected string $appType;
    protected int $intervalSeconds = 10;
    protected array $replyMessage = [];
    protected bool $multipleType = false;
    protected int $messageTaskId = 0;
    protected int $messageTaskType = 2;
    private const CONTEXT_TTL = 1296000;
    // 每帧尾部只带最近几条来消息，原样带全量会额外增加 300+ 字节
    private const REPLY_LAST_MESSAGE_LIMIT = 3;
    // 生成期间心跳定时器被阻塞，设备重连后才能投递：等上线的最长时间与轮询间隔
    private const REPLY_DEVICE_WAIT_TIMEOUT = 30;
    private const REPLY_DEVICE_WAIT_INTERVAL = 1;

    public function handle(TcpConnection $connection, string $uid, array $payload): void
    {
        $this->setLog('新消息：' . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), 'msg');
        $content = !is_array($payload['content']) ? json_decode($payload['content'], true) : $payload['content'];
        try {
            $this->msgType = WorkerEnum::DESC[$payload['type']] ?? $payload['type'];
            $this->uid = $uid;
            $this->payload = $payload;
            $this->appType = $payload['appType'] ?? 3;
            $this->messageTaskType = $content['taskType'] ?? 2;
            $this->messageTaskId = $content['taskId'] ?? 0;

            $worker = $this->service->getWorker();
            $device_uid = $worker->devices[$this->payload['deviceId']] ?? '';
            if ($device_uid == '') {
                $this->payload['reply'] = "设备{$this->payload['deviceId']}不在线,无法获取账号信息";
                $this->payload['code'] = WorkerEnum::DEVICE_NOT_ONLINE;
                $this->sendError($connection,  $this->payload);
                return;
            }

            $this->connection = $worker->uidConnections[$device_uid] ?? null;
            if ($this->connection === null) {
                $this->payload['reply'] = '设备未连接';
                $this->sendResponse($this->uid, $this->payload, $this->payload['reply']);
                return;
            }

            if ($this->msgType == WorkerEnum::RPA_NEW_PRIVATE_MESSAGE) {
                $this->connection->replyMessage = [];
                $this->connection->multipleType = false;
                $this->connection->isSendReply = true;

                $this->_updatePrivateMessage($content);
            } else if ($this->msgType == WorkerEnum::WEB_SEND_PRIVATE_MESSAGE) {
                $this->_sendMessageToDevice($content);
            }
        } catch (\Exception $e) {
            $this->setLog('异常信息' . $e, 'msg');

            $this->payload['reply'] = "异常信息:" . $e->getMessage();
            $this->payload['code'] =  WorkerEnum::MSG_ERROR_CODE;
            $this->payload['type'] = 'error';

            if ($this->connection) {
                $this->sendError($this->connection,  $this->payload);
            }

            $this->sendErrorResponse($content, $this->payload['reply']);
        } finally {
            unset($content);
        }
    }

    private function _sendMessageToDevice(array $content)
    {
        try {
            $device = $this->payload['deviceId'];
            $worker = $this->service->getWorker();
            if (!isset($worker->devices[$device])) {
                $this->payload['reply'] = "设备{$device}不在线,消息发送失败";
                $this->payload['code'] = WorkerEnum::DEVICE_NOT_ONLINE;
                $this->sendError($this->connection, $this->payload);
                $this->setLog($this->payload, 'msg');
            } else {
                $account = SvAccount::alias('a')
                    ->where('a.device_code', $device)
                    ->join('sv_setting s', 's.account = a.account and s.user_id = a.user_id')
                    ->limit(1)->find();
                if (!empty($account)) {
                    $friend = $this->getFriendInfo($account, $content);
                    $result = SvPrivateMessage::create([
                        'device_code' => $device,
                        'account' => $account['account'],
                        'type' => $this->appType,
                        'friend_id' => $friend['friend_id'],
                        'replay_type' => $content['type'] ?? '',
                        'author_name' => $content['targetRecipient'] ?? '',
                        'message_content' => $content['content'] ?? '',
                        'message_timer' => $content['replyTime'] ?? '',
                        'message_task_type' => $this->messageTaskType,  // 新增
                        'customer_type' => 0,                           // 新增
                        'new_message_count' => 1,
                        'create_time' => time(),
                        'is_reply' => 1
                    ]);

                    $uid = $worker->devices[$device];
                    if ($uid == '') {
                        $this->payload['reply'] = "设备{$device}不在线,无法获取账号信息";
                        $this->payload['code'] = WorkerEnum::DEVICE_NOT_ONLINE;
                        $this->sendError($this->connection,  $this->payload);
                        return;
                    }

                    if (!$this->checkDeviceStatus($device)) {
                        $this->payload['reply'] = "设备正在回复消息中, 请稍后再试";
                        $this->payload['code'] = WorkerEnum::DEVICE_RUNNING_REPLY_MSG;
                        $this->sendError($this->connection,  $this->payload);
                        return;
                    }
                    $message = array(
                        'messageId' => $uid,
                        'deviceId' => $device,
                        'type' => WorkerEnum::TO_RPA_SEND_MESSAGE,
                        'appVersion' => WorkerEnum::APP_VERSION,
                        'appType' => 3,
                        'code' => WorkerEnum::SUCCESS_CODE,
                        'reply' => [
                            'type' => $content['type'] ?? 1,
                            'content' => $content['content'] ?? '',
                            'link' =>  $content['link'] ?? '',
                            'targetRecipient' => $content['targetRecipient'] ?? '',
                            'lastMessageContent' => $content['lastMessageContent'] ?? ''
                        ]
                    );

                    $this->sendResponse($uid, $message, $message['reply']);
                    $this->setLog($message, 'msg');
                } else {
                    $sql = SvAccount::alias('a')->where('a.device_code', $device)->join('sv_setting s', 's.account = a.account and s.user_id = a.user_id')->fetchSql(true)->limit(1)->find();
                    $this->setLog($sql, 'msg');
                    $this->setLog('请先对账号做基础设置:' . $device, 'msg');
                    $this->payload['reply'] = "请先对账号做基础设置";
                    $this->payload['code'] = WorkerEnum::MSG_DEVICE_ACCOUNT_SETTING;
                    $this->sendError($this->connection, $this->payload);
                    $this->sendErrorResponse($content, $this->payload['reply']);
                }
            }
        } catch (\Exception $e) {
            $this->setLog('_sendMessageToDevice' . $e, 'error');
        }
    }

    private function _updatePrivateMessage(array $content)
    {
        $this->setLog('收到的私信消息:' . $this->payload['deviceId'], 'msg');
        $this->setLog($content, 'msg');
        try {
            $platformType = $this->PlatformTypeEn[$this->appType ?? 3] ?? 'xhs';
            $accountNo = $this->service->getRedis()->get("xhs:{$this->payload['deviceId']}:{$platformType}:accountNo");
            if (empty($accountNo)) {
                $this->setLog('设备未更新账号信息,请先更新账号信息', 'msg');
                $accountNo = '';
            }
            $where = [];
            $where[] = ['a.device_code', '=', $this->payload['deviceId']];
            if ($accountNo != '') {
                //$where[] = ['a.account', '=', $accountNo];
            }
            $this->setLog('accountNo:' . $accountNo, 'msg');
            $account = SvAccount::alias('a')
                ->field('*')
                ->where($where)
                ->where('a.type', $this->appType)
                ->join('sv_setting s', 's.account = a.account and s.user_id = a.user_id')
                ->order('a.update_time desc')
                ->limit(1)->find();

            if (empty($account)) {
                $sql = SvAccount::alias('a')
                    ->where($where)
                    ->where('a.type', $this->appType)
                    ->join('sv_setting s', 's.account = a.account and s.user_id = a.user_id')
                    ->fetchSql(true)->limit(1)->find();
                $this->setLog($sql, 'msg');
                $this->setLog('账号信息不存在:' . $this->payload['deviceId'], 'msg');

                $this->payload['reply'] = "请先对账号做基础设置";
                $this->payload['code'] = WorkerEnum::MSG_DEVICE_ACCOUNT_SETTING;
                $this->sendError($this->connection, $this->payload);

                $this->sendErrorResponse($content, $this->payload['reply']);
                return;
            }

            $account->dm_type = 1;
            $account->dm_speech = [];
            $account->comment_type = 1;
            $account->comment_robot_id = 0;
            $account->comment_speech = [];

            if ($this->messageTaskId > 0) {
                $device = SvDevice::where('device_code', $this->payload['deviceId'])->findOrEmpty();
                if (!$device->isEmpty()) {
                    $this->setLog($this->messageTaskType === 1 ? '评论任务' : '私信任务', 'msg');
                    if ($device->auto_type == 1) {

                        $setting = \app\common\model\sv\SvDeviceTakeOverTask::where('id', '=', function ($query) use ($device) {
                            $query->name('sv_device_take_over_task_account')->where('id', '=', function ($query) {
                                $query->name('sv_device_task')->where('id', $this->messageTaskId)->field('sub_task_id');
                            })->where('auto_type', $device->auto_type)->where('account_type', $this->payload['appType'])->field('take_over_id');
                        })->findOrEmpty();
                        if ($setting->isEmpty()) {
                            $this->setLog('24h接管任务不存在:' . $this->messageTaskId, 'msg');
                            $this->payload['reply'] = "24h接管任务不存在:" . $this->messageTaskId;
                            $this->sendError($this->connection, $this->payload);
                            $this->sendErrorResponse($content, $this->payload['reply']);
                            return;
                        }
                        $taskLabel = ((int)$this->messageTaskType === 1) ? '评论任务' : '私信任务';
                        $this->setLog($taskLabel . json_encode($setting->toArray(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), 'msg');
                        $account->robot_id = ((int)$this->messageTaskType === 1) ? $setting->comment_robot_id : $setting->message_robot_id;
                        $account->dm_type = $setting->message_type;
                        $account->dm_speech = $setting->message_speech;
                        $account->comment_type = $setting->comment_type;
                        $account->comment_robot_id = $setting->comment_robot_id;
                        $account->comment_speech = $setting->comment_speech;
                    } else {
                        if ($this->payload['appType'] !== 1) {
                            $setting = \app\common\model\sv\SvDeviceTakeOverTask::where('id', '=', function ($query) use ($device) {
                                $query->name('sv_device_take_over_task_account')->where('id', '=', function ($query) use ($device) {
                                    $query->name('sv_device_task')->where('id', $this->messageTaskId)->field('sub_task_id');
                                })->where('auto_type', $device->auto_type)->where('account_type', $this->payload['appType'])->field('take_over_id');
                            })->findOrEmpty();
                            if ($setting->isEmpty()) {
                                $taskLabel = ((int)$this->messageTaskType === 1) ? '评论任务' : '私信任务';
                                $this->setLog($taskLabel . '不存在', 'msg');
                                $this->setLog(Db::getLastSql(), 'msg');
                                $this->payload['reply'] = $taskLabel . '不存在:' . $this->messageTaskId;
                                $this->sendError($this->connection, $this->payload);
                                $this->sendErrorResponse($content, $this->payload['reply']);
                                return;
                            }
                            $taskLabel = ((int)$this->messageTaskType === 1) ? '评论任务' : '私信任务';
                            $this->setLog($taskLabel . json_encode($setting->toArray(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), 'msg');
                            $account->robot_id = ((int)$this->messageTaskType === 1) ? $setting->comment_robot_id : $setting->message_robot_id;
                            $account->dm_type = $setting->message_type;
                            $account->dm_speech = $setting->message_speech;
                            $account->comment_type = $setting->comment_type;
                            $account->comment_robot_id = $setting->comment_robot_id;
                            $account->comment_speech = $setting->comment_speech;
                        }
                    }
                }
            }



            //接收到的消息
            $content['type'] = WorkerEnum::WEB_RECEIVE_PRIVATE_MESSAGE_TEXT;
            $this->sendToWeb($account, $content);
            $this->setLog('Account:' . json_encode($account, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'msg');
            //1 查询私信用户信息是否存在,不存在则创建,并讲私信消息记录
            $friend = $this->getFriendInfo($account, $content);
            if (!$friend) {
                $this->setLog('好友信息获取失败', 'error');
                $this->payload['reply'] = '好友信息获取失败';
                $this->sendError($this->connection, $this->payload);
                return;
            }
            $newMsgIds = $this->addMessage($account, $friend, $content);
            if ($this->allMessagesAlreadyHandled($newMsgIds)) {
                $this->setLog('重复消息已处理过，跳过本次回复:' . json_encode(array_values($newMsgIds)), 'msg');
                return;
            }

            // 文字里的手机号/微信号进采集加微；长链接不当微信号，走 AI
            $autoStrategy = $this->autoAddWechatOperation($account, $newMsgIds ?? [], $content);
            $autoMatchedIds = $autoStrategy['matched_ids'] ?? [];
            $autoAfterReply = (string)($autoStrategy['after_reply'] ?? '');
            $autoDeferred = [];
            if (!empty($autoMatchedIds)) {
                $this->setLog('加微后回复:' . $this->payload['deviceId'], 'msg');
                $after_reply = $autoAfterReply !== '' ? $autoAfterReply : '好的.老板稍等,马上加您';
                $isCommentTask = ((int)$this->messageTaskType === 1);
                $currentReplyMode = $isCommentTask ? (int)$account->comment_type : (int)$account->dm_type;
                // 一次下发只保留一帧，部分命中时把固定话术并入本次 AI 回复
                if (count($autoMatchedIds) < count(array_unique($newMsgIds ?? []))
                    && $currentReplyMode === 1
                    && (int)$this->appType === 1) {
                    $autoDeferred = array_fill_keys($autoMatchedIds, $after_reply);
                } else {
                    $this->payload['reply'] = array(
                        'type' => 1,
                        'content' => [$after_reply],
                        'link' => '',
                        'targetRecipient' => $content['replyName'] ?? '',
                        'lastMessageContent' => $content['replyContent'] ?? ''
                    );
                    $this->payload['type'] = 6;
                    $this->sendResponse($this->uid, $this->payload, $this->payload['reply']);
                    $this->updatePrivateMessageStatus($account, $friend, $after_reply, $newMsgIds ?? []);
                    return;
                }
            }


            //判断当前设备是否设置人设，以及私信次数，
            $sendCountCheck = $this->checkSendCount($this->payload['deviceId'], $friend);
            if ($sendCountCheck !== true) {
                $this->setLog('私信次数校验未通过:' . $sendCountCheck, 'msg');
                $this->payload['type'] = WorkerEnum::DEFAULT_TEXT;
                $this->payload['reply'] = $sendCountCheck;
                $this->payload['code'] = WorkerEnum::NOT_SUPPORT;
                $this->sendError($this->connection, $this->payload);
                $this->sendErrorResponse($content, $this->payload['reply']);
                $this->updatePrivateMessageStatus($account, $friend, $this->payload['reply'], $newMsgIds ?? []);
                return;
            }

            // 按当前 taskType 隔离回复模式：1=评论用 comment_type，否则私信用 dm_type
            // 回复方式：1=AI，2=固定话术，3=仅点赞
            $isComment = ((int)$this->messageTaskType === 1);
            $replyMode = $isComment ? (int)$account->comment_type : (int)$account->dm_type;
            $this->setLog(($isComment ? '评论' : '私信') . '回复模式:' . $replyMode, 'msg');

            if ($replyMode === 3) {
                $this->setLog('仅点赞模式,不发送文本回复:' . $this->payload['deviceId'], 'msg');
                $this->payload['type'] = WorkerEnum::DEFAULT_TEXT;
                $this->payload['reply'] = '仅点赞,不发送文本回复';
                $this->payload['code'] = WorkerEnum::NOT_SUPPORT;
                $this->sendError($this->connection, $this->payload);
                $this->updatePrivateMessageStatus($account, $friend, $this->payload['reply'], $newMsgIds ?? []);
                return;
            }

            if ($replyMode === 2) {
                $speechData = [
                    'uid' => $this->uid,
                    'user' => $account,
                    'user_id' => $account['user_id'],
                    'payload' => $this->payload,
                    'content' => $content,
                    'account' => $account['account'],
                    'account_type' => $account['type'],
                    'friend_id' => $friend['friend_id'],
                    'friend_name' => $friend['nickname'],
                    'friend_remark' => $friend['remark'] ?? '',
                    'device_code' => $this->payload['deviceId'],
                    'message' => array_values(array_filter($content['replyContent'])),
                    'message_id' => $this->payload['messageId'],
                    'message_type' => $content['message_type'] ?? 1,
                    'model' => 'deepseek',
                    'newMsgIds' => $newMsgIds,
                    'replyStrategy' => [
                        'paragraph_enable' => 0
                    ],
                ];
                $this->sendSpeech($speechData);
            } else {
                //2 检查账号是否开启了ai,未开启则将消息推送到客户端
                if ($account->takeover_mode == 1) {
                    //3 开启了ai回复
                    if ((int)$account->open_ai !== 1) {
                        $this->setLog('请先开启ai回复:' . $this->payload['deviceId'], 'msg');
                        $this->payload['reply'] = "请先开启ai回复";
                        $this->payload['code'] = WorkerEnum::MSG_ACCOUNT_NOT_OPENAI;
                        $this->sendError($this->connection, $this->payload);;

                        $this->sendErrorResponse($content, $this->payload['reply']);
                        $this->updatePrivateMessageStatus($account, $friend, $this->payload['reply'], $newMsgIds ?? []);
                        return;
                    }

                    //4 查询配置的机器人,不存在则提示
                    $robot = KbRobot::where('id', $account['robot_id'])->findOrEmpty();
                    if ($robot->isEmpty()) {
                        $this->setLog('机器人不存在:' . $this->payload['deviceId'], 'msg');
                        $this->payload['reply'] = "机器人不存在";
                        $this->payload['code'] = WorkerEnum::MSG_ACCOUNT_NOT_ROBOT;
                        $this->sendError($this->connection, $this->payload);;

                        $this->sendErrorResponse($content, $this->payload['reply']);
                        $this->updatePrivateMessageStatus($account, $friend, $this->payload['reply'], $newMsgIds ?? []);
                        return;
                    }

                    //查询原来的模型名
                    $robot->model = \app\common\model\chat\ModelsCost::where('id', $robot->model_sub_id)->limit(1)->value('alias');
                    try {
                        \app\common\service\chat\ChatModelsService::assertChatModelUsable(
                            (int)$robot->model_id,
                            (int)$robot->model_sub_id,
                            (int)($account->user_id ?? 0) ?: null
                        );
                    } catch (\Throwable $e) {
                        $this->setLog('对话模型不可用: ' . $e->getMessage(), 'msg');
                        $this->payload['reply'] = $e->getMessage();
                        $this->payload['code'] = WorkerEnum::MSG_ACCOUNT_NOT_ROBOT;
                        $this->sendError($this->connection, $this->payload);
                        $this->sendErrorResponse($content, $this->payload['reply']);
                        $this->updatePrivateMessageStatus($account, $friend, $this->payload['reply'], $newMsgIds ?? []);
                        return;
                    }

                    $this->setLog('机器人:', 'msg');
                    $this->setLog($robot, 'msg');
                    //5 获取ai回复策略数据,未配置策略则提示
                    if ($this->appType == 1) {
                        $reply = SvWechatStrategy::where('user_id', $account->user_id)->where('device_code', $this->payload['deviceId'])->where('account_type', $this->appType)->findOrEmpty();
                        $reply->image_enable = $reply->image_reply_type == 3 ? 0 : 1;
                        $reply->voice_enable = $reply->voice_reply_type == 1 ? 0 : 1;
                    } else {
                        $reply = SvReplyStrategy::where('user_id', $robot->user_id)->where('robot_id', $robot->id)->findOrEmpty();
                    }

                    if ($reply->isEmpty()) {
                        $this->setLog('请先设置回复的配置:' . $this->payload['deviceId'], 'msg');
                        $this->setLog($account, 'msg');

                        $this->payload['reply'] = "请先设置回复的配置";
                        $this->payload['code'] = WorkerEnum::MSG_ACCOUNT_NOT_REPLY_STRATEGY;
                        $this->sendError($this->connection, $this->payload);;

                        $this->sendErrorResponse($content, $this->payload['reply']);
                        $this->updatePrivateMessageStatus($account, $friend, '', $newMsgIds ?? []);
                        return;
                    }
                    $this->setLog('回复策略:', 'msg');
                    $this->setLog($reply, 'msg');

                    if (!empty($autoDeferred) && (int)$reply->multiple_type !== 0) {
                        $this->setLog('非逐条模式,固定话术整批回复', 'msg');
                        $after_reply = $autoAfterReply !== '' ? $autoAfterReply : '好的.老板稍等,马上加您';
                        $this->payload['reply'] = array(
                            'type' => 1,
                            'content' => [$after_reply],
                            'link' => '',
                            'targetRecipient' => $content['replyName'] ?? '',
                            'lastMessageContent' => $content['replyContent'] ?? ''
                        );
                        $this->payload['type'] = 6;
                        $this->sendResponse($this->uid, $this->payload, $this->payload['reply']);
                        $this->updatePrivateMessageStatus($account, $friend, $after_reply, $newMsgIds ?? []);
                        return;
                    }

                    // 组装请求参数
                    $request = [
                        'uid' => $this->uid,
                        'user' => $account,
                        'user_id' => $account['user_id'],
                        'payload' => $this->payload,
                        'content' => $content,
                        'account' => $account['account'],
                        'account_type' => $account['type'],
                        'friend_id' => $friend['friend_id'],
                        'friend_name' => $friend['nickname'],
                        'friend_remark' => $friend['remark'] ?? '',
                        'device_code' => $this->payload['deviceId'],
                        'message' => array_values(array_filter($content['replyContent'])),
                        'message_id' => $this->payload['messageId'],
                        'message_type' => $content['message_type'] ?? 1,
                        'model' => $robot->model ?? 'deepseek',
                        'robot' => $robot->toArray(),
                        'newMsgIds' => $newMsgIds,
                        'autoReplyMap' => $autoDeferred,
                        'replyStrategy' => $reply->toArray(),
                    ];
                    $keys = $this->checkCradKeyword($account, $request);
                    $request['message'] = empty($keys) ? $content['replyContent'] : $keys;

                    //ai接管时间回复策略
                    if ($reply->working_enable == 1 && !empty($reply->working_time)) {
                        $reply->working_time = json_decode($reply->working_time, true);
                        $workingTime         = $reply->working_time ? $reply->working_time[date('N')] : [];
                        $nonWorkingReply     = $reply->non_working_reply ?? '你好，我现在休息中，请在工作时间再找我哦~';
                        if (!empty($workingTime)) {
                            $work = false;
                            foreach ($workingTime as $value) {
                                $time = explode('-', $value);
                                if (time() > strtotime(date('Y-m-d ' . $time[0] . ':00')) && time() < strtotime(date('Y-m-d ' . $time[1] . ':00'))) {
                                    $work = true;
                                }
                            }
                            if (!$work) {
                                $this->setLog('AI非工作时间' . $this->payload['deviceId'], 'msg');
                                $nonWorkingKey = 'non-working-xhs:' . $this->payload['deviceId'] . 'friend:' . $friend['friend_id'];
                                $nonWorkingReplyStatus =   $this->service->getRedis()->get($nonWorkingKey);
                                if ($nonWorkingReplyStatus) {
                                    $this->setLog('1小时内非工作时间消息不回复:' . $this->payload['deviceId'], 'msg');
                                    $this->payload['type'] = WorkerEnum::DEFAULT_TEXT;
                                    $this->payload['reply'] = "1小时内非工作时间消息不回复";
                                    $this->payload['code'] = WorkerEnum::NOT_SUPPORT;
                                    $this->sendError($this->connection, $this->payload);
                                    $this->updatePrivateMessageStatus($account, $friend, '', $newMsgIds ?? []);
                                    return;
                                }
                                //$this->service->getRedis()->set($nonWorkingKey, 1, 'EX', 3600);
                                $this->service->getRedis()->set($nonWorkingKey, 1, 3600);
                                $request['message']      = $nonWorkingReply;
                                $request['message_list'] = [$nonWorkingReply];
                                $this->send($request);
                                $this->updatePrivateMessageStatus($account, $friend, $nonWorkingReply, $newMsgIds ?? []);
                                return;
                            }
                        }
                    }

                    //开启图片回复策略
                    if ($reply->image_enable == 1 && $request['message_type'] == 2) {
                        if (isset($reply->image_reply_type) && in_array($reply->image_reply_type, [1, 2])) {
                            if ((int)$reply->image_reply_type === 2) {
                                $this->setLog('图片AI识别回复' . $this->payload['deviceId'], 'msg');
                                $request['message']  = '图片AI识别回复';
                                $request['message_list'] = [
                                    '图片AI识别回复'
                                ];
                                $request['message_type'] = 1;
                                $this->send($request);
                                $this->updatePrivateMessageStatus($account, $friend, '图片AI识别回复', $newMsgIds ?? []);
                                return;
                            } elseif ((int)$reply->image_reply_type === 1) {
                                $this->setLog('图片回复' . $this->payload['deviceId'], 'msg');
                                $request['message']  = $reply->image_reply;
                                $request['message_list'] = [$reply->image_reply];
                                $request['message_type'] = 1;
                                $this->send($request);
                                $this->updatePrivateMessageStatus($account, $friend, $reply->image_reply, $newMsgIds ?? []);
                                return;
                            }
                        } else {
                            $this->setLog('图片回复' . $this->payload['deviceId'], 'msg');
                            $request['message']  = $reply->image_reply;
                            $request['message_list'] = [$reply->image_reply];
                            $request['message_type'] = 1;
                            $this->send($request);
                            $this->updatePrivateMessageStatus($account, $friend, $reply->image_reply, $newMsgIds ?? []);
                            return;
                        }
                    }

                    //开启语音回复策略
                    if ($reply->voice_enable == 1 && $request['message_type'] == 4) {
                        if (isset($reply->voice_reply_type) && in_array($reply->voice_reply_type, [2, 3])) {
                            if ((int)$reply->voice_reply_type === 2) {
                                $this->setLog('语音AI识别回复' . $this->payload['deviceId'], 'msg');
                                $request['message']  = '语音AI识别回复';
                                $request['message_list'] = [
                                    '语音AI识别回复'
                                ];
                                $request['message_type'] = 1;
                                $this->send($request);
                                $this->updatePrivateMessageStatus($account, $friend, '语音AI识别回复', $newMsgIds ?? []);
                                return;
                            } else {
                                $this->setLog('语音回复' . $this->payload['deviceId'], 'msg');
                                $request['message']  = $reply->voice_reply;
                                $request['message_list'] = [$reply->voice_reply];
                                $request['message_type'] = 3;
                                $this->send($request);
                                $this->updatePrivateMessageStatus($account, $friend, $reply->voice_reply, $newMsgIds ?? []);
                                return;
                            }
                        } else {
                            $this->setLog('语音回复' . $this->payload['deviceId'], 'msg');
                            $request['message']  = $reply->voice_reply;
                            $request['message_list'] = [$reply->voice_reply];
                            $request['message_type'] = 3;
                            $this->send($request);
                            $this->updatePrivateMessageStatus($account, $friend, $reply->voice_reply, $newMsgIds ?? []);
                            return;
                        }
                    }

                    //兜底回复
                    if (isset($reply['bottom_enable'])) {
                        if ((int)$reply->bottom_enable === 1 && empty($request['message'])) {
                            $this->setLog('兜底回复' . $this->payload['deviceId'], 'msg');
                            $request['message']  = $reply->bottom_reply;
                            $request['message_list'] = [$reply->bottom_reply];
                            $this->send($request);
                            $this->updatePrivateMessageStatus($account, $friend, $reply->bottom_reply, $newMsgIds ?? []);
                            return;
                        }
                    }

                    //new step 1. 正则匹配无需回复的关键词
                    if ($reply->stop_enable == 1) {
                        $stop = $this->regularMatchStopAI($reply, $request);
                        if ($stop) {
                            $this->setLog('本条消息不回复:' . $this->payload['deviceId'], 'msg');
                            $this->payload['type'] = WorkerEnum::DEFAULT_TEXT;
                            $this->payload['reply'] = "本条消息不回复";
                            $this->payload['code'] = WorkerEnum::NOT_SUPPORT;
                            $this->sendError($this->connection, $this->payload);
                            $this->updatePrivateMessageStatus($account, $friend, '', $newMsgIds ?? []);
                            return;
                        }
                    }

                    //step 1. 正则匹配停止AI回复 //TODO 后续可能会加此逻辑，先保留
                    //                if ($stop) {
                    //                    SvSetting::where('account', $account['account'])->where('user_id', $account['user_id'])->update(['takeover_mode' => 0]);
                    //                    $this->setLog('已停止ai回复:' . $this->payload['deviceId'], 'msg');
                    //                    $this->payload['type'] = WorkerEnum::WEB_STOP_AI_TEXT;
                    //                    $this->payload['reply'] = "已停止ai回复";
                    //                    $this->payload['code'] = WorkerEnum::MSG_ACCOUNT_NOT_ROBOT;
                    //                    $this->sendError($this->connection, $this->payload);;
                    //
                    //                    $this->sendErrorResponse($content, $this->payload['reply']);
                    //                    $this->updatePrivateMessageStatus($account, $friend);
                    //                    return;
                    //                }

                    SvPrivateMessage::where('user_id', '=', $request['user_id'])
                        ->where('account', $request['account'])
                        ->where('type', $this->appType)
                        ->where('friend_id', $request['friend_id'])
                        ->where('is_reply', 0)
                        ->where('create_time', '<', (time() - 600))->update([
                            'is_reply' => 1,
                            'update_time' => time()
                        ]);
                    if ($reply->multiple_type == 0) { //逐条回复
                        $this->connection->multipleType = true;
                        $messages = SvPrivateMessage::where('user_id', $request['user_id'])
                            ->where('account', $request['account'])
                            ->where('type', $this->appType)
                            ->where('friend_id', $request['friend_id'])
                            ->where('id', 'in', $newMsgIds)
                            ->where('is_reply', 0)
                            ->where('create_time', 'between', [time() - 600, time()])
                            ->order('create_time asc')
                            ->select()
                            ->toArray();

                        if (empty($messages)) {
                            $this->setLog('逐条回复跳过：本批无待回复消息', 'msg');
                            $this->connection->multipleType = false;
                        } else {
                        $replyPairs = [];
                        $attemptedType1 = false;
                        foreach ($messages as $message) {
                            $this->keepDeviceHeartbeat();
                            $messageId = (int)$message['id'];
                            if (isset($request['autoReplyMap'][$messageId])) {
                                $autoReply = (string)$request['autoReplyMap'][$messageId];
                                array_push($this->connection->replyMessage, $autoReply);
                                $replyPairs[$messageId] = $autoReply;
                                $this->updatePrivateMessageStatus($account, $friend, $autoReply, [$messageId]);
                                continue;
                            }
                            $request['message'] = $message['message_content'];
                            list($request['message'], $messageType) = $this->parseContent($request['message']);
                            $skipReason = XhsPrivateMessageInboundFilter::skipReason((string)$request['message'], (int)$messageType);
                            if ($skipReason !== null) {
                                $this->skipInboundPrivateMessage($account, $friend, $message, $skipReason);
                                continue;
                            }
                            if ($reply->image_enable == 1 && $messageType === 2) {
                                $this->setLog('图片回复' . $this->payload['deviceId'], 'msg');
                                $imageReply = '';
                                if (isset($reply->image_reply_type) && in_array($reply->image_reply_type, [1, 2])) {
                                    if ((int)$reply->image_reply_type === 2) {
                                        $imageReply = '图片AI识别回复';
                                    } elseif ((int)$reply->image_reply_type === 1) {
                                        $imageReply = $reply->image_reply;
                                    }
                                } else {
                                    $imageReply = $reply->image_reply;
                                }

                                if (!empty($imageReply)) {
                                    if ($this->connection->multipleType) {
                                        array_push($this->connection->replyMessage,  $imageReply);
                                    }
                                    $replyPairs[(int)$message['id']] = $imageReply;
                                    $this->updatePrivateMessageStatus($account, $friend, $imageReply, [(int)$message['id']]);
                                }
                                continue;
                            }

                            if ($reply->voice_enable == 1 && $messageType === 4) {
                                $this->setLog('语音回复' . $this->payload['deviceId'], 'msg');
                                $voiceReply = '';
                                if (isset($reply->voice_reply_type) && in_array($reply->voice_reply_type, [2, 3])) {
                                    if ((int)$reply->voice_reply_type === 2) {
                                        $voiceReply = '语音AI识别回复';
                                    } elseif ((int)$reply->voice_reply_type === 3) {
                                        $voiceReply = $reply->voice_reply;
                                    }
                                } else {
                                    $voiceReply = $reply->voice_reply;
                                }
                                $this->setLog('语音回复内容:' . $voiceReply, 'msg');
                                if (!empty($voiceReply)) {
                                    if ($this->connection->multipleType) {
                                        array_push($this->connection->replyMessage,  $voiceReply);
                                    }
                                    $replyPairs[(int)$message['id']] = $voiceReply;
                                    $this->updatePrivateMessageStatus($account, $friend, $voiceReply, [(int)$message['id']]);
                                }
                                continue;
                            }

                            if (!XhsPrivateMessageInboundFilter::isType1Text((string)$request['message'], (int)$messageType)) {
                                $this->skipInboundPrivateMessage($account, $friend, $message, '非 type 1 文本');
                                continue;
                            }

                            $attemptedType1 = true;
                            $beforeReplyCount = count($this->connection->replyMessage);
                            $matchAccount = $this->regularAccountKeyword($account, $request);
                            if ($matchAccount) {
                                $this->setLog('固定话术匹配:' . $this->payload['deviceId'], 'msg');
                                $afterReplyCount = count($this->connection->replyMessage);
                                if ($afterReplyCount > $beforeReplyCount) {
                                    $replyPairs[(int)$message['id']] = (string)$this->connection->replyMessage[$afterReplyCount - 1];
                                }
                                $this->updatePrivateMessageStatus($account, $friend, '', [(int)$message['id']]);
                                continue;
                            }

                            $beforeReplyCount = count($this->connection->replyMessage);
                            $match = $this->regularMatchKeyword($robot, $request);
                            if ($match) {
                                $this->setLog('正则匹配关键词:' . $this->payload['deviceId'], 'msg');
                                $afterReplyCount = count($this->connection->replyMessage);
                                if ($afterReplyCount > $beforeReplyCount) {
                                    $replyPairs[(int)$message['id']] = (string)$this->connection->replyMessage[$afterReplyCount - 1];
                                }
                                $this->updatePrivateMessageStatus($account, $friend, '', [(int)$message['id']]);
                                continue;
                            }

                            $message_logs = array(
                                'role' => 'user',
                                'content' => $request['message']
                            );
                            $beforeReplyCount = count($this->connection->replyMessage);
                            $this->parseAiPrompt($robot, $request, [$message_logs]);
                            $afterReplyCount = count($this->connection->replyMessage);
                            if ($afterReplyCount > $beforeReplyCount) {
                                $replyPairs[(int)$message['id']] = (string)$this->connection->replyMessage[$afterReplyCount - 1];
                            }

                            $this->setLog('已回复消息更改状态:', 'msg');
                            SvPrivateMessage::where('id', '=', $message['id'])->update([
                                'is_reply' => 1,
                                'update_time' => time()
                            ]);
                        }
                        $this->setLog('回复消息数组', 'msg');
                        $this->connection->replyMessage = XhsPrivateMessageInboundFilter::dedupeConsecutive(
                            array_values(array_filter($this->connection->replyMessage))
                        );
                        $this->setLog($this->connection->replyMessage, 'msg');
                        if (empty($this->connection->replyMessage) && $attemptedType1) {
                            $this->connection->replyMessage = array(
                                '未找到相关回复,请详细说明您的问题,我们会尽快为您解答'
                            );
                        }
                        if (!empty($this->connection->replyMessage)) {
                            $this->setLog('发送消息:', 'msg');
                            // 逐条回复下一条来消息只回一条，不能再按换行把单条回复拆成多条
                            $replyStrategy = $request['replyStrategy'] ?? [];
                            $replyStrategy['paragraph_enable'] = 0;
                            // 发送消息
                            $sendData = array(
                                'device_code' => $this->payload['deviceId'],
                                'account' => $request['account'],
                                'content' => $request['content'],
                                'user' => $request['user'],
                                'message_list' => $this->connection->replyMessage,
                                'message_type' => 1,
                                'friend_id' => $request['friend_id'],
                                'payload' => $request['payload'],
                                'newMsgIds' => $request['newMsgIds'] ?? $newMsgIds,
                                'reply_pairs' => $replyPairs,
                                'replyStrategy' => $replyStrategy,
                            );
                            $this->send($sendData);
                        }
                        }
                    } else {
                        $this->connection->multipleType = false;
                        $this->setLog('监听消息2分钟:', 'msg');
                        if (!empty($this->connection->timerId)) {
                            $this->setLog('合并 最后一条监听:', 'msg');
                            Timer::del($this->connection->timerId);
                        }
                        //开启定时.
                        $this->connection->timerId = Timer::add($this->intervalSeconds, function () use ($robot, $account, $request, $reply, $friend) {
                            $this->setLog('2分钟未收到消息,开始推送:', 'msg');
                            $this->setLog('超过2分钟的消息标识改为1', 'msg');

                            $messages = SvPrivateMessage::where('user_id', $request['user_id'])
                                ->where('account', $request['account'])
                                ->where('type', $this->appType)
                                ->where('friend_id', $request['friend_id'])
                                ->where('is_reply', 0)
                                ->limit("{$reply->number_chat_rounds}")
                                ->order('create_time asc')
                                ->select()
                                ->toArray();
                            $request['newMsgIds'] = array_column($messages, 'id');
                            $this->setLog('未回复的消息:', 'msg');
                            $this->setLog($messages, 'msg');
                            $this->setLog('回复策略:' . $reply->multiple_type, 'msg');
                            if (empty($messages)) {
                                $this->setLog('删除定时器:', 'msg');
                                Timer::del($this->connection->timerId);
                                return;
                            }

                            if ($reply->multiple_type == 1) { //合并回复
                                $message_logs = array();
                                foreach ($messages as $message) {
                                    list($message['message_content'], $messageType) = $this->parseContent($message['message_content']);
                                    if (XhsPrivateMessageInboundFilter::isType1Text((string)$message['message_content'], (int)$messageType)) {
                                        array_push($message_logs, array(
                                            'role' => 'user',
                                            'content' => $message['message_content']
                                        ));
                                    }
                                }

                                if (empty($message_logs)) {
                                    $this->setLog('合并回复跳过：本批无 type 1 文本', 'msg');
                                } else {
                                    $this->parseAiPrompt($robot, $request, $message_logs);
                                }
                            } else if ($reply->multiple_type == 2) { //仅回复最后一条
                                $lastEligible = $this->lastEligibleInboundMessage($messages, $reply);
                                if ($lastEligible === null) {
                                    $this->setLog('仅回复最后一条跳过：本批无 type 1 文本', 'msg');
                                    SvPrivateMessage::where('id', 'in', array_column($messages, 'id'))->update([
                                        'is_reply' => 1,
                                        'update_time' => time()
                                    ]);
                                    $this->setLog('删除定时器:', 'msg');
                                    Timer::del($this->connection->timerId);
                                    return;
                                }
                                $request['message'] = $lastEligible['text'];
                                $messageType = $lastEligible['type'];
                                if ($reply->image_enable == 1 && $messageType === 2) {
                                    $imageReply = '';
                                    if (isset($reply->image_reply_type) && in_array($reply->image_reply_type, [1, 2])) {
                                        if ((int)$reply->image_reply_type === 2) {
                                            $imageReply = '图片AI识别回复';
                                        } elseif ((int)$reply->image_reply_type === 1) {
                                            $imageReply = $reply->image_reply;
                                        }
                                    } else {
                                        $imageReply = $reply->image_reply;
                                    }
                                    if (!empty($imageReply)) {
                                        $this->setLog('图片回复' . $this->payload['deviceId'], 'msg');
                                        $request['message']  = $imageReply;
                                        $request['message_list'] = [$imageReply];
                                        $request['message_type'] = 1;
                                        $this->send($request);
                                        $this->updatePrivateMessageStatus($account, $friend, $imageReply, $request['newMsgIds'] ?? []);
                                    }
                                    return;
                                }

                                if ($reply->voice_enable == 1 && $messageType === 4) {
                                    $voiceReply = '';
                                    if (isset($reply->voice_reply_type) && in_array($reply->voice_reply_type, [2, 3])) {
                                        if ((int)$reply->voice_reply_type === 2) {
                                            $voiceReply = '语音AI识别回复';
                                        } elseif ((int)$reply->voice_reply_type === 3) {
                                            $voiceReply = $reply->voice_reply;
                                        }
                                    } else {
                                        $voiceReply = $reply->voice_reply;
                                    }
                                    if (!empty($voiceReply)) {
                                        $this->setLog('语音回复' . $this->payload['deviceId'], 'msg');
                                        $request['message']  = $voiceReply;
                                        $request['message_list'] = [$voiceReply];
                                        $request['message_type'] = 1;
                                        $this->send($request);
                                        $this->updatePrivateMessageStatus($account, $friend, $voiceReply, $request['newMsgIds'] ?? []);
                                    }
                                    return;
                                }

                                if (!XhsPrivateMessageInboundFilter::isType1Text((string)$request['message'], (int)$messageType)) {
                                    $this->setLog('仅回复最后一条跳过：非 type 1 文本', 'msg');
                                    SvPrivateMessage::where('id', 'in', array_column($messages, 'id'))->update([
                                        'is_reply' => 1,
                                        'update_time' => time()
                                    ]);
                                    $this->setLog('删除定时器:', 'msg');
                                    Timer::del($this->connection->timerId);
                                    return;
                                }

                                $matchAccount = $this->regularAccountKeyword($account, $request);
                                if ($matchAccount) {
                                    $this->setLog('固定话术匹配:' . $this->payload['deviceId'], 'msg');
                                    $this->updatePrivateMessageStatus($account, $friend, '', $request['newMsgIds'] ?? []);
                                    return;
                                }

                                $match = $this->regularMatchKeyword($robot, $request);
                                if ($match) {
                                    $this->setLog('正则匹配关键词:' . $this->payload['deviceId'], 'msg');
                                    $this->updatePrivateMessageStatus($account, $friend, '', $request['newMsgIds'] ?? []);
                                    return;
                                } else {
                                    $message_logs = array(
                                        'role' => 'user',
                                        'content' => $request['message']
                                    );

                                    $this->parseAiPrompt($robot, $request, [$message_logs]);
                                }
                            }

                            $this->setLog('已回复消息更改状态:', 'msg');
                            SvPrivateMessage::where('id', 'in', array_column($messages, 'id'))->update([
                                'is_reply' => 1,
                                'update_time' => time()
                            ]);

                            $this->setLog('删除定时器:', 'msg');
                            Timer::del($this->connection->timerId);
                        });
                    }
                } else { //未接管,将消息直接推送到客户端
                    $content['type'] = WorkerEnum::WEB_RECEIVE_PRIVATE_MESSAGE_TEXT;
                    $this->sendToWeb($account, $content);
                    $this->setLog('未接管,直接推送', 'msg');

                    $this->sendErrorResponse($content, 'AI未接管,直接推送');
                    $this->updatePrivateMessageStatus($account, $friend, 'AI未接管,直接推送', $newMsgIds ?? []);
                }
            }
        } catch (\Exception $e) {
            $this->setLog('_updatePrivateMessage回复私信异常' . $e, 'msg');
            $this->payload['reply'] = "回复私信异常:" . $e->getMessage();
            $this->payload['code'] =  WorkerEnum::MSG_ERROR_CODE;
            $this->sendError($this->connection,  $this->payload);
            $this->sendErrorResponse($content, $this->payload['reply']);
        }
    }

    /**
     * 校验 24h 设备人设与当日回复次数
     * @return true|string 通过返回 true，失败返回原因文案
     */
    private function checkSendCount(string $deviceCode, SvAccountContact $friend)
    {
        try {
            $device = SvDevice::where('device_code', $deviceCode)->where('auto_type', 1)->findOrEmpty();
            if ($device->isEmpty()) {
                $this->setLog("设备{$deviceCode}未开启24h，不做校验", 'msg');
                return true;
            }
            if ((int)$device->persona_id === 0) {
                $msg = "设备{$deviceCode}未设置人设";
                $this->setLog($msg, 'msg');
                return $msg;
            }

            $persona = \app\common\model\aiPersona\AiPersona::where('id', $device->persona_id)->findOrEmpty();
            if ($persona->isEmpty()) {
                $msg = "人设{$device->persona_id}不存在,请先设置人设";
                $this->setLog($msg . '：' . Db::getLastSql(), 'msg');
                return $msg;
            }

            $config = \app\common\model\aiPersona\AiPersonaTrafficConfig::where('persona_id', $device->persona_id)->findOrEmpty();
            if ($config->isEmpty()) {
                $msg = "人设{$device->persona_id}未设置获客截流配置,请先设置获客截流配置";
                $this->setLog($msg . '：' . Db::getLastSql(), 'msg');
                return $msg;
            }

            if ((int)$config->reply_number === 0) {
                $this->setLog("人设{$device->persona_id}最大发送次数不限制", 'msg');
                return true;
            }

            $msgCount = SvPrivateMessage::where('device_code', $deviceCode)
                ->where('type', $this->appType)
                ->where('is_reply', 1)
                ->where('author_name', $friend->nickname)
                ->where('friend_id', $friend->friend_id)
                ->where('reply_time', 'between', [date('Y-m-d 00:00:00', time()), date('Y-m-d 23:59:59', time())])
                ->count();
            if ($msgCount >= (int)$config->reply_number) {
                $msg = "设备{$deviceCode}-人设{$device->persona_id}已发送{$msgCount}条消息,超过最大发送次数{$config->reply_number}";
                $this->setLog($msg, 'msg');
                return $msg;
            }
            return true;
        } catch (\Throwable $th) {
            $msg = "设备{$deviceCode}私信次数校验异常:" . $th->getMessage();
            $this->setLog($msg . ' ' . $th->__toString(), 'msg');
            return $msg;
        }
    }

    private function autoAddWechatOperation(SvAccount $account, array $msgIds, array $content = []): array
    {
        $result = ['after_reply' => '', 'matched_ids' => []];
        try {
            $this->setLog('----------autoAddWechatOperation-----------', 'msg');
            $accountWechat = SvAccount::where('device_code', $account['device_code'])->where('type', 1)->where('user_id', $account['user_id'])->order('id', 'desc')->limit(1)->findOrEmpty();
            if ($accountWechat->isEmpty()) {
                $this->setLog('账号未绑定微信,仍采集号码,稍后需绑微信才能自动加好友:' . Db::getLastSql(), 'msg');
            }

            $strategy = [
                'user_id' => $account['user_id'],
                'account_type' => $account['type'],
                'wechat_enable' => 1,
                'wechat_reg_type' => 0,
                'wechat_id' => $accountWechat->isEmpty() ? '' : (string)$accountWechat->account,
                'remark' => '您好',
                'after_reply' => '好的.老板稍等,马上加您'
            ];
            $this->setLog($strategy, 'msg');

            $messages = $this->resolveAddWechatMessages($account, $msgIds, $content);
            if ($messages === []) {
                return $result;
            }

            $blacklist = array();
            $matchedIds = [];
            foreach ($messages as $message) {
                list($messageContent, $messageType) = $this->parseContent((string)($message['message_content'] ?? ''));
                if ($messageType === 2) {
                    continue;
                }
                $messageContent = str_replace(["加vx", "加VX", "加v", "加V", "加wx", "加WX", "+wx", "+WX", "+vx", "+VX", "+v", "+V"], '', $messageContent);

                $hasValidContact = false;
                foreach ($this->extractAddWechatContacts($messageContent, (int)$strategy['wechat_reg_type']) as $userWechatNo) {
                    if ($userWechatNo === '' || in_array(strtolower($userWechatNo), $blacklist)) {
                        $this->setLog('忽略字符串', 'msg');
                        continue;
                    }

                    if (ServiceContactFilter::isServiceContact($userWechatNo)) {
                        $this->setLog($userWechatNo . ' 属官方服务号已忽略', 'msg');
                        continue;
                    }

                    $hasValidContact = true;
                    $userId = (int)$account['user_id'];
                    $addLockValue = SvSphClueDedupService::claimAddWechatContact($userId, $userWechatNo);
                    if ($addLockValue === null) {
                        $this->setLog($userWechatNo . '该账号已有加微记录,仍按加微命中回复', 'msg');
                        continue;
                    }

                    try {
                        $record = [
                            'user_id' => $userId,
                            'device_code' => $account['device_code'],
                            'channel' => (int)$account['type'] === 1 ? 2 : $account['type'],
                            'account' => $account['account'],
                            'account_type' => $account['type'],
                            'user_account' => (string)($content['replyName'] ?? ''),
                            'original_message' => $messageContent,
                            'reg_wechat' => $userWechatNo,
                            'wechat_no' => $strategy['wechat_id'],
                            'wechat_name' => $accountWechat->isEmpty() ? '' : (string)$accountWechat->nickname,
                            'action' => 1,
                            'status' => 4,
                            'result' => '待执行添加好友',
                            'exec_type' => 1,
                            'task_id' => time() . rand(100, 9999),
                            'create_time' => time(),
                        ];
                        $this->setLog($record, 'msg');
                        SvAddWechatRecord::create($record);
                        if ($strategy['wechat_id'] !== '') {
                            AiWechatLog::create([
                                'user_id' => $userId,
                                'wechat_id' => $strategy['wechat_id'],
                                'friend_id' => $userWechatNo,
                                'log_type' => AiWechatLog::TYPE_ACCEPT_FRIEND,
                                'create_time' => time(),
                            ]);
                        }
                    } finally {
                        SvSphClueDedupService::releaseAddWechatContact($userId, $userWechatNo, $addLockValue);
                    }
                }

                if ($hasValidContact) {
                    $matchedIds[(int)($message['id'] ?? 0)] = true;
                }
            }

            if (!empty($matchedIds)) {
                $result['after_reply'] = (string)$strategy['after_reply'];
                $result['matched_ids'] = array_values(array_filter(array_keys($matchedIds), static function ($id) {
                    return (int)$id > 0;
                }));
                if ($result['matched_ids'] === [] && $msgIds !== []) {
                    $result['matched_ids'] = array_values(array_unique(array_filter(array_map('intval', $msgIds))));
                }
            }
            return $result;
        } catch (\Throwable $e) {
            $this->setLog('异常信息' . $e, 'msg');
            $this->payload['reply'] = "异常信息:" . $e->getMessage();
            $this->payload['code'] =  WorkerEnum::MSG_ERROR_CODE;
            $this->payload['type'] = 'error';
            $this->sendError($this->connection,  $this->payload);
            $this->sendErrorResponse($content, $this->payload['reply']);
        }

        return $result;
    }

    /**
     * 优先用设备上报原文抽号；库记录仅作 id 对齐。长链接在提取器里剔除。
     * @param array<int, mixed> $msgIds
     * @param array<string, mixed> $content
     * @return list<array{id:int,message_content:string}>
     */
    private function resolveAddWechatMessages(SvAccount $account, array $msgIds, array $content): array
    {
        $msgIds = array_values(array_unique(array_filter(array_map('intval', $msgIds))));
        $dbByContent = [];
        if ($msgIds !== []) {
            $rows = SvPrivateMessage::where('user_id', $account['user_id'])
                ->where('account', $account['account'])
                ->where('type', $account['type'])
                ->where('id', 'in', $msgIds)
                ->order('id asc')
                ->select()
                ->toArray();
            foreach ($rows as $row) {
                $key = trim((string)($row['message_content'] ?? ''));
                if ($key === '') {
                    continue;
                }
                $dbByContent[$key][] = (int)($row['id'] ?? 0);
            }
        }

        $payloadItems = [];
        $replyContent = $content['replyContent'] ?? [];
        if (!is_array($replyContent)) {
            $replyContent = explode("\n", (string)$replyContent);
        }
        foreach (array_values($replyContent) as $raw) {
            $raw = trim((string)$raw);
            if ($raw === '') {
                continue;
            }
            $id = 0;
            if (!empty($dbByContent[$raw])) {
                $id = (int)array_shift($dbByContent[$raw]);
            }
            $payloadItems[] = [
                'id' => $id,
                'message_content' => $raw,
            ];
        }
        if ($payloadItems !== []) {
            return $payloadItems;
        }

        $items = [];
        foreach ($dbByContent as $messageContent => $ids) {
            foreach ($ids as $id) {
                $items[] = [
                    'id' => (int)$id,
                    'message_content' => (string)$messageContent,
                ];
            }
        }
        return $items;
    }

    private function extractAddWechatContacts(string $content, int $regType): array
    {
        return WechatContactExtractor::contacts($content, $regType);
    }

    /**
     * 更新私信回复状态（必须带本批消息 id，禁止无 id 回退好友全量）
     * @param array|\think\Model $account 账号信息(SvAccount模型)
     * @param array|\think\Model $friend 好友信息(SvAccountContact模型)
     * @param string $message_content 回复内容
     * @param array $msgIds 本批消息 id
     * @return void
     */
    private function updatePrivateMessageStatus($account, $friend, string $message_content = '', array $msgIds = [])
    {
        try {
            $ids = XhsPrivateMessageReplyAllocator::normalizeMsgIds($msgIds);
            if (!XhsPrivateMessageReplyAllocator::shouldUpdateStatusIds($ids)) {
                $this->setLog('更新私信状态跳过：消息id为空', 'msg');
                return;
            }
            SvPrivateMessage::where('user_id', $account['user_id'])
                ->where('account', $account['account'])
                ->where('type', $account['type'])
                ->where('friend_id', $friend['friend_id'])
                ->where('id', 'in', $ids)
                ->where('is_reply', 0)
                ->update([
                    'is_reply' => 1,
                    'update_time' => time(),
                    'reply_content' => $message_content,
                    'reply_time' => date('Y-m-d H:i:s', time()),
                ]);
        } catch (\Exception $e) {
            $this->setLog('updatePrivateMessageStatus' . $e, 'error');
        }
    }

    /**
     * 同一批入站消息是否都已处理过（已标记回复或已有回复内容）。
     * 设备会把同一条评论重复上报，messageId 变化时只能靠内容去重命中，命中后不再重复生成回复。
     */
    private function allMessagesAlreadyHandled(array $msgIds): bool
    {
        $ids = XhsPrivateMessageReplyAllocator::normalizeMsgIds($msgIds);
        if (empty($ids)) {
            return false;
        }
        $total = SvPrivateMessage::where('id', 'in', $ids)
            ->where('type', $this->appType)
            ->count();
        if ($total <= 0) {
            return false;
        }
        $handled = SvPrivateMessage::where('id', 'in', $ids)
            ->where('type', $this->appType)
            ->where(function ($query) {
                $query->where('is_reply', 1)->whereOr('reply_content', '<>', '');
            })
            ->count();
        return (int)$handled === (int)$total;
    }

    /**
     * 模型有时会把「不予回应/合规风险/防违规指南」之类的内部判定当正文输出，
     * 这类内容不能直接发到评论区/私信，命中即拦截。
     */
    private function isMetaReplyContent($content): bool
    {
        $contents = is_array($content) ? $content : [$content];
        $keywords = ['不予回应', '合规风险', '防违规指南', '仅输出正文'];
        foreach ($contents as $item) {
            if (!is_string($item) && !is_numeric($item)) {
                continue;
            }
            $text = (string)$item;
            foreach ($keywords as $keyword) {
                if (mb_stripos($text, $keyword) !== false) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * 添加私信消息
     * @param array|\think\Model $account 账号信息(SvAccount模型)
     * @param array|\think\Model $friend 好友信息(SvAccountContact模型)
     * @param array $content 消息内容
     * @return array
     */
    private function addMessage($account, $friend, array $content)
    {
        $ids = [];
        try {
            $content['replyTime'] = isset($content['replyTime']) ? ($content['replyTime'] == '刚刚' ? date('Y-m-d H:i:s', time()) : $content['replyTime']) : date('Y-m-d H:i:s', time());
            $clientMsgId = XhsPrivateMessageWriteGuard::composeClientMsgId(
                $this->payload['messageId'] ?? '',
                $content['replyContent'] ?? ''
            );
            $deviceCode = (string)($this->payload['deviceId'] ?? '');
            $accountName = (string)($account['account'] ?? '');
            $friendId = (string)($friend['friend_id'] ?? '');
            $type = (int)($account['type'] ?? $this->appType);

            if ($clientMsgId !== '') {
                $existIds = XhsPrivateMessageWriteGuard::findInboundIdsByClientMsgId(
                    $deviceCode,
                    $accountName,
                    $friendId,
                    $type,
                    $clientMsgId
                );
                if (!empty($existIds)) {
                    return $existIds;
                }
            }

            if (is_array($content['replyContent'])) {
                $content['replyContent'] = array_filter($content['replyContent']);
                //若存在AI机器人id，查询回复策略
                if (!empty($account['robot_id'])) {
                    $robot = KbRobot::where('id', $account['robot_id'])->findOrEmpty();
                    $reply = !$robot->isEmpty() ? SvReplyStrategy::where('user_id', $robot->user_id)->where('robot_id', $robot->id)->findOrEmpty() : [];
                }
                foreach ($content['replyContent'] as $_message) {
                    //若存在无需回复策略，过滤数据
                    if (!empty($reply) && $reply->stop_enable == 1) {
                        $data['message'] = [$_message];
                        $stop = $this->regularMatchStopAI($reply, $data);
                        if ($stop) {
                            continue;
                        }
                    }
                    // 设备 messageId 是自增序号，重发时会变，不能只靠它去重；内容+时间必须兜底
                    $existIds = XhsPrivateMessageWriteGuard::findInboundIdsByContentTimer(
                        $deviceCode,
                        $accountName,
                        $friendId,
                        $type,
                        (string)($_message ?? ''),
                        (string)($content['replyTime'] ?? '')
                    );
                    if (!empty($existIds)) {
                        foreach ($existIds as $existId) {
                            array_push($ids, $existId);
                        }
                        continue;
                    }
                    $row = [
                        'user_id' => $account['user_id'],
                        'device_code' => $this->payload['deviceId'],
                        'account' => $account['account'],
                        'type' => $account['type'],
                        'friend_id' => $friend['friend_id'],
                        'replay_type' => $content['replyObject'] ?? '',
                        'author_name' => $content['replyName'] ?? '',
                        'message_task_type' => $this->messageTaskType,
                        'customer_type' => 0,
                        'message_content' => $_message ?? '',
                        'message_timer' => $content['replyTime'] ?? '',
                        'new_message_count' => 1,
                        'create_time' => time()
                    ];
                    if ($clientMsgId !== '') {
                        $mergedExtra = XhsPrivateMessageWriteGuard::mergeClientMsgId([], $clientMsgId);
                        $row['extra'] = is_array($mergedExtra)
                            ? json_encode($mergedExtra, JSON_UNESCAPED_UNICODE)
                            : $mergedExtra;
                    }
                    $result = SvPrivateMessage::create($row);
                    array_push($ids, $result->id);
                }
            } else {
                // 设备 messageId 是自增序号，重发时会变，不能只靠它去重；内容+时间必须兜底
                $existIds = XhsPrivateMessageWriteGuard::findInboundIdsByContentTimer(
                    $deviceCode,
                    $accountName,
                    $friendId,
                    $type,
                    (string)($content['replyContent'] ?? ''),
                    (string)($content['replyTime'] ?? '')
                );
                if (!empty($existIds)) {
                    return $existIds;
                }
                $row = [
                    'user_id' => $account['user_id'],
                    'device_code' => $this->payload['deviceId'],
                    'account' => $account['account'],
                    'type' => $account['type'],
                    'friend_id' => $friend['friend_id'],
                    'replay_type' => $content['replyObject'] ?? '',
                    'author_name' => $content['replyName'] ?? '',
                    'message_task_type' => $this->messageTaskType,
                    'customer_type' => 0,
                    'message_content' => $content['replyContent'] ?? '',
                    'message_timer' => $content['replyTime'] ?? '',
                    'new_message_count' => 1,
                    'create_time' => time()
                ];
                if ($clientMsgId !== '') {
                    $mergedExtra = XhsPrivateMessageWriteGuard::mergeClientMsgId([], $clientMsgId);
                    $row['extra'] = is_array($mergedExtra)
                        ? json_encode($mergedExtra, JSON_UNESCAPED_UNICODE)
                        : $mergedExtra;
                }
                $result = SvPrivateMessage::create($row);
                array_push($ids, $result->id);
            }
            return $ids;
        } catch (\Exception $e) {
            $this->setLog('addMessage' . $e, 'error');
        }
        return $ids;
    }

    /**
     * 获取好友信息
     * @param array|\think\Model $account 账号信息(SvAccount模型)
     * @param array $content 内容信息
     * @return \think\Model|null
     */
    private function getFriendInfo($account, array $content)
    {
        try {
            $nickname = $content['targetRecipient'] ?? $content['replyName'];
            $friendId = (isset($content['friendId']) && $content['friendId'] != '') ? $content['friendId'] : md5($account['user_id'] . $account['account'] . $account['device_code'] . $nickname);
            $friend = SvAccountContact::where('account', $account['account'])->where('account_type', $account['type'])->where('friend_id', $friendId)->limit(1)->find();
            if (empty($friend)) {
                $friend = SvAccountContact::create([
                    'account' => $account['account'],
                    'account_type' => $account['type'],
                    'friend_id' => $friendId,
                    'friend_no' => $friendId,
                    'nickname' => $nickname,
                    'source' => $this->accountSource[$this->appType] ?? 60,
                    'create_time' => time(),
                    'open_ai' => 1,
                    'takeover_mode' => 1
                ]);
                return $friend;
            }

            $this->setLog('好友信息:', 'msg');
            $this->setLog($friend, 'msg');
            return $friend;
        } catch (\Exception $e) {
            $this->setLog('getFriendInfo' . $e, 'error');
            return null;
        }
    }

    /**
     * @desc 解析AI提示词
     * @param KbRobot $robot 机器人对象
     * @param array $request 请求参数
     * @param array $logs 日志记录
     * @return void
     */
    protected  function parseAiPrompt(KbRobot $robot, array $request, array $logs): void
    {
        try {
            $this->setLog('AI回复逻辑:' . $request['device_code'], 'msg');
            $appType = $request['payload']['appType'] ?? 3;
            //获取提示词
            $keyword = ChatPrompt::where('prompt_name', '小红书')->value('prompt_text') ?? '';

            if (!$keyword) {
                $this->setLog('提示词不存在:' . $request['device_code'], 'msg');
                $this->payload['reply'] = "提示词不存在";
                $this->payload['code'] = WorkerEnum::MSG_CHAT_PROMPT_NOT_FOUND;
                $this->sendError($this->connection, $this->payload);
                $this->sendErrorResponse($request['content'], $this->payload['reply']);
                return;
            }
            $this->setLog('提示词:', 'msg');
            $this->setLog($keyword, 'msg');

            $task_id = generate_unique_task_id();

            $knowledge = [];
            if ($robot->kb_type == 1) { //rag
                // 检查是否挂载知识库
                $bind = \app\common\model\knowledge\KnowledgeBind::where('data_id', $robot->id)->where('user_id', $request['user_id'])->where('type', 1)->limit(1)->find();
                if (!empty($bind)) {
                    $knowledge = \app\common\model\knowledge\Knowledge::where('id', $bind['kid'])->limit(1)->find();
                    if (empty($knowledge)) {
                        $this->setLog('机器人挂载的知识库不存在:' . $request['device_code'], 'msg');
                        $this->payload['reply'] = "机器人挂载的知识库不存在";
                        $this->payload['code'] = WorkerEnum::MSG_ROBOT_NOT_FOUND_KNOWLEDGE;
                        $this->sendError($this->connection, $this->payload);;
                        $this->sendErrorResponse($request['content'], $this->payload['reply']);
                        return;
                    }
                    $knowledge['task_id'] = $task_id;
                }
            }

            if ($robot->kb_type == 2) { //向量
                // 检查是否挂载知识库
                $bind = \app\common\model\knowledge\KnowledgeBind::where('data_id', $robot->id)->where('user_id', $request['user_id'])->where('type', 1)->limit(1)->find();
                if (!empty($bind)) {
                    $knowledge = \app\common\model\kb\KbKnow::where('id', $bind['kid'])->limit(1)->find();
                    if (empty($knowledge)) {
                        $this->setLog('机器人挂载的知识库不存在:' . $request['device_code'], 'msg');
                        $this->payload['reply'] = "机器人挂载的知识库不存在";
                        $this->payload['code'] = WorkerEnum::MSG_ROBOT_NOT_FOUND_KNOWLEDGE;
                        $this->sendError($this->connection, $this->payload);;
                        $this->sendErrorResponse($request['content'], $this->payload['reply']);
                        return;
                    }
                    $knowledge['task_id'] = $task_id;
                }
            }

            $keyword = str_replace(
                ['角色设定', '用户发送的内容', '相关知识库检索结果'],
                [$robot->roles_prompt, (is_array($request['message']) ? implode("\n", $request['message']) : $request['message']), empty($knowledge) ? '' : '相关知识库检索结果'],
                $keyword
            );

            $contextNum = $this->normalizeContextNum($robot->context_num ?? 0);
            $historyLogs = $this->getContextMessages(
                $request['device_code'],
                $request['account'],
                $request['friend_id'],
                $contextNum
            );
            $currentContextMessage = implode("\n", array_values(array_filter(
                array_column($logs, 'content'),
                static fn($content) => is_string($content) && trim($content) !== ''
            )));

            $modelSetting = ModelsSetting::where('model_id', $robot->model_id)->where('model_sub_id', $robot->model_sub_id)->findOrEmpty();
            if ($modelSetting->isEmpty()) {
                $modelSetting = [
                    'temperature' => 0.5, //温度
                    'top_p' => 0.85, //多样性范围
                    'presence_penalty' =>  0.2, //避免重复力度
                    'frequency_penalty' => 0.3, //避免重复用词力度
                    'max_tokens' => 4096, //token上限
                ];
            } else {
                $modelSetting = $modelSetting->toArray();
            }
            $this->setLog('模型相关参数:', 'msg');
            $this->setLog($modelSetting, 'msg');

            $request = [
                'user_id' => $request['user_id'],
                'user' => $request['user'],
                'task_id' => $task_id,
                'account' => $request['account'],
                'payload' => $request['payload'],
                'content' => $request['content'],
                'account_type' => $request['account_type'],
                'friend_id' => $request['friend_id'],
                'friend_remark' => $request['friend_remark'],
                'friend_name' => $request['friend_name'],
                'device_code' => $request['device_code'],
                'message' => $request['message'],
                'message_id' => $request['message_id'],
                'chat_type' => AccountLogEnum::TOKENS_DEC_AI_WECHAT,
                'now'       => time(),
                'messages' => $this->buildRequestMessages($keyword, $historyLogs, $logs),
                'current_context_message' => $currentContextMessage,
                'knowledge' => $knowledge,
                'model' => $request['model'],

                'temperature' => $modelSetting['temperature'] ?? 0.5,
                'top_p' => $modelSetting['top_p'] ?? 0.85,
                'presence_penalty' => $modelSetting['presence_penalty'] ?? 0.2, //避免重复力度
                'frequency_penalty' => $modelSetting['frequency_penalty'] ?? 0.3, //避免重复用词力度
                'max_tokens' => $modelSetting['max_tokens'] ?? 4096, //token上限
                'context_num' => $contextNum, //智能体上下文数
                'newMsgIds' => $request['newMsgIds'],
                'replyStrategy' => $request['replyStrategy'],
            ];

            // 任务数据
            $data = [
                'account' => $request['account'],
                'friend_id' => $request['friend_id'],
                'friend_name' => $request['friend_name'],
                'device_code' => $request['device_code'],
                'task_id' => $request['task_id'],
                'user_id' => $request['user_id'],
                'request' => $request,
                'robot' => $robot->toArray(),
                'replyStrategy' => $request['replyStrategy'],
            ];

            $this->setLog('组合任务数据:', 'msg');
            $this->setLog($data, 'msg');
            // 推送到队列
            $this->beforeSend($data);
        } catch (\Exception $e) {
            $this->setLog('解析AI提示词异常:' . $e, 'msg');
            $this->payload['reply'] = "AI 回复异常:" . $e->getMessage();
            $this->payload['code'] = WorkerEnum::MSG_ERROR_CODE;
            $this->sendError($this->connection, $this->payload);
            $this->sendErrorResponse($request['content'], $this->payload['reply']);
            return;
        }
    }

    private function buildContextKey(string $deviceCode, string $account, string $friendId): string
    {
        return "xhs:context:{$deviceCode}:{$account}:{$friendId}";
    }

    private function buildContextTaskKey(string $contextKey, string $taskId): string
    {
        return "{$contextKey}:task:{$taskId}";
    }

    /**
     * 规范化上下文数量
     * @param mixed $contextNum 上下文数量
     * @return int
     */
    private function normalizeContextNum($contextNum): int
    {
        return max((int)$contextNum, 0);
    }

    /**
     * 判断AI回复是否成功
     * @param mixed $reply AI回复内容
     * @return bool
     */
    private function isSuccessfulAiReply($reply): bool
    {
        return is_string($reply) && trim($reply) !== '';
    }

    private function buildRequestMessages(string $systemPrompt, array $historyLogs, array $currentLogs): array
    {
        return array_merge(
            [['role' => 'system', 'content' => $systemPrompt]],
            $historyLogs,
            $currentLogs
        );
    }

    private function trimContextMessages(array $messages, int $contextNum): array
    {
        if ($contextNum <= 0) {
            return [];
        }

        $rounds = [];
        $pendingUser = null;
        foreach ($messages as $message) {
            if (
                !is_array($message)
                || !isset($message['role'], $message['content'])
                || !is_string($message['content'])
                || trim($message['content']) === ''
            ) {
                continue;
            }

            if ($message['role'] === 'user') {
                $pendingUser = ['role' => 'user', 'content' => $message['content']];
                continue;
            }

            if ($message['role'] === 'assistant' && $pendingUser !== null) {
                $rounds[] = [
                    $pendingUser,
                    ['role' => 'assistant', 'content' => $message['content']],
                ];
                $pendingUser = null;
            }
        }

        $rounds = array_slice($rounds, -$contextNum);
        return $rounds ? array_merge(...$rounds) : [];
    }

    private function getContextMessages(
        string $deviceCode,
        string $account,
        string $friendId,
        int $contextNum
    ): array {
        $key = $this->buildContextKey($deviceCode, $account, $friendId);
        try {
            if ($contextNum <= 0) {
                $this->service->getRedis()->handler()->del($key);
                return [];
            }

            $json = $this->service->getRedis()->handler()->get($key);
            if (!$json) {
                return [];
            }

            $messages = json_decode($json, true);
            if (!is_array($messages)) {
                $this->setLog("小红书上下文数据损坏:{$key}", 'msg');
                return [];
            }

            return $this->trimContextMessages($messages, $contextNum);
        } catch (\Throwable $e) {
            $this->setLog('读取小红书上下文失败:' . $e->getMessage(), 'error');
            return [];
        }
    }

    private function appendContextMessages(string $userMessage, string $assistantMessage): void
    {
        $contextNum = $this->normalizeContextNum($this->request['context_num'] ?? 0);
        if ($contextNum <= 0 || trim($userMessage) === '' || trim($assistantMessage) === '') {
            return;
        }

        $key = $this->buildContextKey($this->deviceCode, $this->account, $this->friendId);
        $taskKey = $this->buildContextTaskKey($key, $this->taskId);
        try {
            $script = <<<'LUA'
if redis.call('EXISTS', KEYS[2]) == 1 then
    return 0
end

local history = {}
local raw = redis.call('GET', KEYS[1])
if raw then
    local ok, decoded = pcall(cjson.decode, raw)
    if ok and type(decoded) == 'table' then
        history = decoded
    end
end

table.insert(history, {role = 'user', content = ARGV[1]})
table.insert(history, {role = 'assistant', content = ARGV[2]})

local maxMessages = tonumber(ARGV[3]) * 2
while #history > maxMessages do
    table.remove(history, 1)
end

redis.call('SETEX', KEYS[1], ARGV[4], cjson.encode(history))
redis.call('SETEX', KEYS[2], ARGV[4], '1')
return 1
LUA;
            $arguments = [
                $key,
                $taskKey,
                $userMessage,
                $assistantMessage,
                (string)$contextNum,
                (string)self::CONTEXT_TTL,
            ];
            $redisHandler = $this->service->getRedis()->handler();
            // 使用字符串类名判断，避免 IDE 在未加载 phpredis stub 时报 Undefined type 'Redis'
            if (is_object($redisHandler) && is_a($redisHandler, 'Redis')) {
                $redisHandler->eval($script, $arguments, 2);
            } else {
                $redisHandler->eval($script, 2, ...$arguments);
            }
        } catch (\Throwable $e) {
            $this->setLog('写入小红书上下文失败:' . $e->getMessage(), 'error');
        }
    }

    /**
     * 发送前处理
     * @param array $data 发送数据
     * @return void
     */
    private  function beforeSend(array $data)
    {
        // 计费规则(2026-08-04 产品确认):按用户「当前所在空间」实时结算,切到哪扣哪;
        // 不再按任务创建时的团队(sv_device_task.team_id 仅作归属记录,不参与计费)
        try {
            $this->account = $data['account'];
            $this->friendId = $data['friend_id'];
            $this->friendName = $data['friend_name'];
            $this->deviceCode = $data['device_code'];
            $this->userId = $data['user_id'];
            $this->request = $data['request'];
            $this->taskId = $data['task_id'];

            $result = XhsPrivateMessageAiChatService::complete($data);
            if (!$result['ok'] && (int)$result['error_code'] === 4059) {
                $this->payload['reply'] = "消息发送异常:" . $result['error'];
                $this->payload['code'] = WorkerEnum::MSG_SEND_MESSAGE_ERROR;
                $this->sendError($this->connection, $this->payload);
                $this->sendErrorResponse($this->request, $this->payload['reply']);
                return;
            }

            $reply = $result['reply'];
            $isAiReply = !empty($result['is_ai_reply']);

            if ($isAiReply) {
                $this->appendContextMessages(
                    $this->request['current_context_message'] ?? '',
                    $reply
                );
            }

            // 发送消息
            $data = array(
                'device_code' => $this->deviceCode,
                'account' => $this->account,
                'content' => $this->request['content'],
                'user' => $this->request['user'],
                'message_list' => formatMarkdown($reply),
                'message_type' => 1,
                'friend_id' => $this->friendId,
                'payload' => $this->request['payload'],
                'newMsgIds' => $this->request['newMsgIds'],
                'replyStrategy' => $this->request['replyStrategy'],
            );
            if ($this->connection->multipleType) {
                array_push($this->connection->replyMessage, $reply);
            } else {
                $this->send($data);
            }
        } catch (\Throwable $e) {
            $this->setLog($e, 'msg');

            $this->payload['reply'] = "消息发送异常:" . $e->getMessage();
            $this->payload['code'] = WorkerEnum::MSG_SEND_MESSAGE_ERROR;
            $this->sendError($this->connection, $this->payload);;

            $this->sendErrorResponse($this->request, $this->payload['reply']);
        }
    }

    /**
     * 发送语音
     * @param array $data 语音数据
     * @return void
     */
    private  function sendSpeech(array $data)
    {
        try {
            $this->account = $data['account'];
            $this->friendId = $data['friend_id'];
            $this->friendName = $data['friend_name'];
            $this->deviceCode = $data['device_code'];
            $this->userId = $data['user_id'];
            $autoType = SvDevice::where('device_code', $data['device_code'])->value('auto_type') ?? 0;

            $reply = '请稍等，该问题我不太清楚，为您转接给对应的部门同事';
            $user = $data['user'];
            if ((int)$this->messageTaskType === 1) {
                $reply = empty($user['comment_speech']) ? $reply : $user['comment_speech'][array_rand($user['comment_speech'])];
            } else {
                $reply = empty($user['dm_speech']) ? $reply : $user['dm_speech'][array_rand($user['dm_speech'])];
            }



            // 发送消息
            $data = array(
                'device_code' => $this->deviceCode,
                'account' => $this->account,
                'content' => $data['content'],
                'user' => $data['user'],
                'message_list' => formatMarkdown($reply),
                'message_type' => 1,
                'friend_id' => $this->friendId,
                'payload' => $data['payload'],
                'newMsgIds' => $data['newMsgIds'],
                'replyStrategy' => $data['replyStrategy'],
            );
            if ($this->connection->multipleType) {
                array_push($this->connection->replyMessage, $reply);
            } else {
                $this->send($data);
            }
        } catch (\Throwable $e) {
            $this->setLog($e, 'msg');

            $this->payload['reply'] = "消息发送异常:" . $e->getMessage();
            $this->payload['code'] = WorkerEnum::MSG_SEND_MESSAGE_ERROR;
            $this->sendError($this->connection, $this->payload);;

            $this->sendErrorResponse($this->request, $this->payload['reply']);
        }
    }

    private function checkCradKeyword(SvAccount $account, array $request)
    {
        try {
            $keywords = array();
            // 获取账号配置的固定话术的正关键词
            SvAccountKeyword::where('account', $account->account)->select()->each(function ($item) use ($request, &$keywords) {
                $types = array_column($item->reply, 'type');
                foreach ($request['message'] as $_message) {
                    list($_message, $messageType) = $this->parseContent($_message);
                    if ($messageType === 2) {
                        continue;
                    }

                    // 模糊匹配
                    if ($item->match_type == 0) {
                        if (strpos($item->keyword, $_message) !== false || strpos($_message, $item->keyword) !== false) {
                            if (in_array(5, $types)) {
                                array_push($keywords, $_message);
                            }
                        }
                    } else {
                        if ((string)$item->keyword === $_message) {
                            if (in_array(5, $types)) {
                                array_push($keywords, $_message);
                            }
                        }
                    }
                }
            });
            if (!empty($keywords)) {
                SvPrivateMessage::where('user_id', '=', $request['user_id'])
                    ->where('account', $request['account'])
                    ->where('type', $this->appType)
                    ->where('friend_id', $request['friend_id'])
                    ->where('is_reply', 0)
                    ->where('message_content', 'not in', $keywords)->update([
                        'is_reply' => 1,
                        'update_time' => time()
                    ]);
            }
            return $keywords;
        } catch (\Exception $e) {
            $this->setLog($e, 'msg');
            $this->payload['reply'] = "消息发送异常:" . $e->getMessage();
            $this->payload['code'] = WorkerEnum::MSG_SEND_MESSAGE_ERROR;
            $this->sendError($this->connection, $this->payload);;
            $this->sendErrorResponse($request['content'], $this->payload['reply']);
            return [];
        }
    }

    private function regularAccountKeyword(SvAccount $account, array $request)
    {
        $this->setLog('正则匹配固定话术:' . $account->account, 'msg');
        $match = false;
        try {
            //优先匹配名片
            $keywords = array();
            \app\common\model\sv\SvAccountKeyword::where('account', $account->account)->select()->each(function ($item) use (&$keywords) {
                $keywords[$item['keyword']]['match_type'] = $item['match_type'];
                $keywords[$item['keyword']]['keyword'] = $item['keyword'];
                $keywords[$item['keyword']]['weight'] = 0;
                if (!isset($keywords[$item['keyword']]['reply'])) {
                    $keywords[$item['keyword']]['reply'] = array();
                }
                foreach ($item['reply'] as $key => $value) {
                    if ($value['type'] == 5) {
                        $keywords[$item['keyword']]['reply'] = [$value];
                        $keywords[$item['keyword']]['weight'] = 99;
                    } else {
                        array_push($keywords[$item['keyword']]['reply'], $value);
                    }
                }
                return $item;
            })->toArray();
            $keywords = array_values($keywords);
            $_weight = array_column($keywords, 'weight');
            array_multisort($_weight, SORT_DESC, $keywords);
            foreach ($keywords as $item) {
                // 模糊匹配
                if ($item['match_type'] == 0) {
                    $threshold = $request['robot']['threshold'] ?? 0.7;
                    $matcher = new \app\common\service\FuzzyMatcherService();
                    $matcher->setThreshold($threshold);
                    $matcher->setKeywords([$item['keyword']]);
                    $resultMatch = $matcher->isMatch($request['message']);
                    if ($resultMatch['matched']) {
                        $this->parseMessage($request, $item['reply']);
                        $match = true;
                    }
                    $this->setLog($resultMatch, 'msg');
                    $matcher->destroy();


                    // if (strpos($item['keyword'], $request['message']) !== false || strpos($request['message'], $item['keyword']) !== false) {
                    //     $this->parseMessage($request, $item['reply']);
                    //     $match = true;
                    // }

                } else {
                    $keywords = explode(';', $item['keyword']);
                    if (in_array($request['message'], $keywords)) {
                        $this->parseMessage($request, $item['reply']);
                        $match = true;
                    }
                }
            }
            return $match;
        } catch (\Exception $e) {
            $this->setLog($e, 'msg');
            $this->payload['reply'] = "消息发送异常:" . $e->getMessage();
            $this->payload['code'] = WorkerEnum::MSG_SEND_MESSAGE_ERROR;
            $this->sendError($this->connection, $this->payload);;
            $this->sendErrorResponse($request['content'], $this->payload['reply']);
            return $match;
        }
    }


    private function regularMatchKeyword(KbRobot $robot, array $request)
    {
        $this->setLog('正则匹配机器人关键词:' . $robot->id, 'msg');
        $match = false;
        try {
            // 获取微信机器人设置的正关键词
            SvRobotKeyword::where('robot_id', $robot->id)->select()->each(function ($item) use ($request, &$match) {
                //$this->setLog('匹配类型:' . $item->match_type . " msg: {$request['message']},   key: {$item->keyword}   reg: " . str_contains($request['message'], $item->keyword), 'msg');
                $item->keyword = str_replace('；', ';', $item->keyword);
                $keywords = explode(';', $item->keyword);
                foreach ($keywords as $keyword) {
                    // 模糊匹配
                    if ((int)$item->match_type === 0) {
                        $matcher = new \app\common\service\FuzzyMatcherService();
                        $matcher->setThreshold(0.7);
                        $matcher->setKeywords([$keyword]);
                        $resultMatch = $matcher->isMatch($request['message']);
                        if ($resultMatch['matched']) {
                            $match = $this->parseMessage($request, $item->reply);
                        }
                        $matcher->destroy();
                        $this->setLog($resultMatch, 'msg');

                        // if (strpos($item->keyword, $request['message']) !== false || strpos($request['message'], $item->keyword) !== false) {
                        //     $match = $this->parseMessage($request, $item->reply);
                        //     //$match = true;
                        // }
                    } else {

                        if ($request['message'] == $keyword) {
                            $match = $this->parseMessage($request, $item->reply);
                            //$match = true;
                        }
                    }
                }
            });

            return $match;
        } catch (\Exception $e) {
            $this->setLog($e, 'msg');
            $this->payload['reply'] = "消息发送异常:" . $e->getMessage();
            $this->payload['code'] = WorkerEnum::MSG_SEND_MESSAGE_ERROR;
            $this->sendError($this->connection, $this->payload);;
            $this->sendErrorResponse($request['content'], $this->payload['reply']);
        }
    }


    private function regularMatchStopAI(SvReplyStrategy|SvWechatStrategy $reply, array $request)
    {
        $stop = false;

        $keywords = !is_array($reply->stop_keywords) ? explode(';', $reply->stop_keywords) : $reply->stop_keywords;
        $messages = $request['message'];
        // 获取微信机器人设置的正关键词
        foreach ($keywords as $keyword) {
            foreach ($messages as $message) {
                list($message, $messageType) = $this->parseContent($message);
                if ((string)$keyword === $message && $messageType === 1) {
                    $stop = true;
                    break;
                }
            }
        }
        return $stop;
    }


    /**
     * @desc 解析消息
     * @param array $request
     * @param array $content
     */
    protected function parseMessage(array $request, array $content)
    {
        try {
            $msg = array();
            $send = true;
            foreach ($content as $item) {
                $request['message'] = '';
                switch ((int)$item['type']) {
                    case 0: //文本
                        // 推送消息
                        $request['message_type'] = 1;
                        $request['message'] = str_replace('${remark}', $request['friend_remark'], $item['content']);
                        break;
                    case 1: //图片
                        // 推送消息
                        $request['message'] = '图片地址';
                        $request['message_type'] = 2;
                        break;
                    // case 5: //小红书名片
                    //     if(isset($item['name'])){
                    //         $request['message_type'] = 5;
                    //         $request['message_list'] = $item['name'];
                    //         $this->send($request);
                    //         $request['message'] = '';
                    //         $this->connection->isSendReply = false;
                    //         $send = false;
                    //     }else{
                    //         $send = false;
                    //         $request['message'] = '';
                    //     }
                    //     break;
                    default:
                        $send = false;
                        $request['message'] = '';
                }

                if (!empty($request['message'])) {
                    array_push($msg, $request['message']);
                    if ($this->connection->multipleType) {
                        array_push($this->connection->replyMessage, $request['message']);
                    }
                }
            }

            if ($send) {
                $request['message_list'] = $msg;
                if ($this->connection->multipleType === false) {
                    $this->send($request);
                }
            }
            return $send;
        } catch (\Exception $e) {
            $this->setLog($e, 'msg');
            $this->payload['reply'] = "AI 回复异常:" . $e->getMessage();
            $this->payload['code'] = WorkerEnum::MSG_ERROR_CODE;
            return false;
        }
    }


    private function parseContent(string $content): array
    {
        return XhsPrivateMessageInboundFilter::parse($content);
    }

    /**
     * 从后往前找可回复入站：开了策略的图片/语音，否则 type 1 文本。
     *
     * @param list<array<string, mixed>> $messages
     * @return array{text: string, type: int}|null
     */
    private function lastEligibleInboundMessage(array $messages, SvReplyStrategy|SvWechatStrategy $reply): ?array
    {
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            [$text, $type] = $this->parseContent((string)($messages[$i]['message_content'] ?? ''));
            if ((int)$reply->image_enable === 1 && $type === XhsPrivateMessageInboundFilter::TYPE_IMAGE) {
                return ['text' => $text, 'type' => $type];
            }
            if ((int)$reply->voice_enable === 1 && $type === XhsPrivateMessageInboundFilter::TYPE_VOICE) {
                return ['text' => $text, 'type' => $type];
            }
            if (XhsPrivateMessageInboundFilter::isType1Text($text, $type)) {
                return ['text' => $text, 'type' => $type];
            }
        }
        return null;
    }

    private function skipInboundPrivateMessage($account, $friend, array $message, string $reason): void
    {
        $id = (int)($message['id'] ?? 0);
        $this->setLog('逐条回复跳过：' . $reason . ' id=' . $id, 'msg');
        if ($id > 0) {
            $this->updatePrivateMessageStatus($account, $friend, '', [$id]);
        }
    }

    private function normalizeReplyContents(mixed $messageList): array
    {
        $contents = is_array($messageList) ? $messageList : [$messageList];
        $replyContents = [];

        foreach ($contents as $content) {
            $content = $this->normalizeReplyContent($content);
            if ($content !== '') {
                $replyContents[] = $content;
            }
        }

        return $replyContents;
    }

    private function normalizeReplyContent(mixed $content): string
    {
        if (is_array($content) || is_object($content)) {
            $encoded = json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $content = $encoded === false ? '' : $encoded;
        } else {
            $content = (string)$content;
        }

        if ($content === '' || mb_check_encoding($content, 'UTF-8')) {
            return $content;
        }

        if (isset($this->service)) {
            $this->setLog('reply_content contains invalid UTF-8 bytes: ' . bin2hex($content), 'msg');
        }

        $cleanContent = @iconv('UTF-8', 'UTF-8//IGNORE', $content);
        if ($cleanContent === false) {
            $cleanContent = preg_replace('/[^\x00-\x7F]/', '', $content);
        }

        return is_string($cleanContent) ? $cleanContent : '';
    }

    private function addReplyMessage(array $request)
    {
        try {
            Db::startTrans();

            //$content = json_encode($request['message_list'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $replyContents = $this->normalizeReplyContents($request['message_list'] ?? '');
            $explicitPairs = XhsPrivateMessageReplyAllocator::normalizeExplicitPairs(
                isset($request['reply_pairs']) && is_array($request['reply_pairs'])
                    ? $request['reply_pairs']
                    : null
            );
            $pairs = XhsPrivateMessageReplyAllocator::pairReplyContents(
                $request['newMsgIds'] ?? [],
                $replyContents,
                $explicitPairs
            );

            $messages = SvPrivateMessage::where('id', 'in', $request['newMsgIds'])
                ->where('type', $this->appType)
                ->order('id', 'asc')
                ->select();

            foreach ($messages as $message) {
                if (!XhsPrivateMessageWriteGuard::shouldWriteReplyContent((string)$message->reply_content)) {
                    continue;
                }
                $messageId = (int)$message->id;
                if ($explicitPairs !== null && !array_key_exists($messageId, $pairs)) {
                    continue;
                }
                $contentToWrite = $pairs[$messageId] ?? '';
                $message->is_reply = 1;
                $message->reply_content = $contentToWrite;
                $message->reply_time = date('Y-m-d H:i:s', time());
                $message->save();

                // 记录日志
                SvAccountLog::create([
                    'user_id' => $message->user_id,
                    'account' => $message->account,
                    'account_type' => $message->type,
                    'friend_id' => $message->author_name,
                    'log_type' => SvAccountLog::TYPE_MESSAGE_REPLY,
                    'create_time' => time(),
                ]);

                // 微信回复同时写入 AiWechatLog 表
                if ((int)$this->appType === 1) {
                    AiWechatLog::create([
                        'user_id' => $message->user_id,
                        'wechat_id' => $message->account,
                        'friend_id' => $message->author_name,
                        'log_type' => AiWechatLog::TYPE_MESSAGE_REPLY,
                        'create_time' => time(),
                    ]);
                }
            }

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            $this->setLog('addReplyMessage 事务回滚:' . $e->getMessage(), 'error');
        }
    }

    protected function send(array $request)
    {
        try {
            $replyContent = $request['message_list'] ?? ($request['message'] ?? '');
            if ($this->isMetaReplyContent($replyContent)) {
                $this->setLog('AI回复命中内部拒答标记，已拦截不发送', 'msg');
                $this->setLog($replyContent, 'msg');
                $ids = XhsPrivateMessageReplyAllocator::normalizeMsgIds($request['newMsgIds'] ?? []);
                if (!empty($ids)) {
                    SvPrivateMessage::where('id', 'in', $ids)->where('is_reply', 0)->update([
                        'is_reply' => 1,
                        'update_time' => time(),
                    ]);
                }
                $this->payload['type'] = WorkerEnum::DEFAULT_TEXT;
                $this->payload['reply'] = '本条消息不回复';
                $this->payload['code'] = WorkerEnum::NOT_SUPPORT;
                $this->sendError($this->connection, $this->payload);
                return;
            }
            $this->addReplyMessage($request);
            $payload = $request['payload'];
            $this->setLog($request, 'msg');
            if (isset($request['message_type']) && $request['message_type'] == 5) { //小红书名片 需要特殊处理
                $payload['reply'] = array(
                    'type' => 4,
                    'content' => [$request['message_list']],
                    'link' => '',
                    'targetRecipient' => $request['content']['replyName'] ?? '',
                    'lastMessageContent' => $request['content']['replyContent'] ?? ''
                );
                $payload['type'] = 7; //回复小红书名片
                $this->setLog('小红书名片回复', 'msg');
            } else {
                $payload['reply'] = array(
                    'type' => $request['message_type'],
                    'content' => isset($request['message_list']) ? (is_array($request['message_list']) ? $request['message_list'] : [$request['message_list']]) : [$request['message']],
                    'link' => '',
                    'targetRecipient' => $request['content']['replyName'] ?? '',
                    'lastMessageContent' => $request['content']['replyContent'] ?? '',
                    'reply_files' => $request['reply_files'] ?? [],
                );
                $payload['reply']['reply_files'] = $this->getReplyFiles($payload['reply']['content']);

                if (isset($request['replyStrategy']['paragraph_enable']) && (int)$request['replyStrategy']['paragraph_enable'] === 1) {
                    $tmpReply = [];
                    foreach ($payload['reply']['content'] as $row) {
                        $replies = explode("\n", $row);
                        foreach ($replies as $reply) {
                            array_push($tmpReply, $reply);
                        }
                    }
                    $payload['reply']['content'] = $tmpReply;
                }
                $payload['type'] = 6;
            }


            if ((int)$payload['appType'] === 1) {
                $this->intentRecognition($payload);
            }

            $this->sendReplyFrames($payload);

            $payload['reply']['type'] = $request['message_type'] == 5 ? WorkerEnum::WEB_SEND_CARD_TEXT : WorkerEnum::WEB_SEND_PRIVATE_MESSAGE_TEXT;
            $this->sendToWeb($request['user'], $payload['reply']);
            $this->setLog('回复消息', 'msg');
            $this->setLog($payload, 'msg');
        } catch (\Exception $e) {
            $this->setLog('send' . $e, 'error');
        }
    }

    /**
     * 回复整帧下发。App 端收到 type=6 时只做
     * StepManager.getSocketMessage().clear() + add()，一次等待只取队列第 0 条，
     * 拆成多帧会互相覆盖，最终只执行其中一帧（2026-11-24 971 实测：5 帧只落了 2 条）。
     * 因此必须按 imai 原生语义，一帧带完整 message_list。
     */
    private function sendReplyFrames(array $payload): void
    {
        $reply = $payload['reply'];
        if (!is_array($reply) || (int)($payload['type'] ?? 0) !== 6 || !is_array($reply['content'] ?? null)) {
            $this->sendResponse($this->replyTargetUid(), $payload, $reply);
            return;
        }

        if (is_array($reply['lastMessageContent'] ?? null)) {
            $reply['lastMessageContent'] = array_slice($reply['lastMessageContent'], -self::REPLY_LAST_MESSAGE_LIMIT);
        }

        $reply['reply_files'] = $this->getReplyFiles($reply['content']);
        $this->sendReplyFrame($payload, $reply, time() + self::REPLY_DEVICE_WAIT_TIMEOUT);
    }

    private function sendReplyFrame(array $payload, array $reply, int $deadline): void
    {
        $uid = $this->replyTargetUid();
        if ($uid === '') {
            if (time() >= $deadline) {
                $this->setLog('回复下发失败：设备未重新上线，回复未发送', 'error');
                return;
            }
            Timer::add(self::REPLY_DEVICE_WAIT_INTERVAL, function () use ($payload, $reply, $deadline): void {
                $this->sendReplyFrame($payload, $reply, $deadline);
            }, [], false);
            return;
        }

        $wire = json_encode($reply, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->setLog('回复目标连接:' . $uid . '，' . count($reply['content']) . ' 条，整帧约 ' . ($wire === false ? 0 : strlen($wire)) . ' 字节', 'msg');
        if ($this->sendResponse($uid, $payload, $reply) === false) {
            $this->setLog('回复下发失败：连接不可写，uid:' . $uid, 'error');
        }
    }

    /**
     * 逐条 AI 生成会长时间占用事件循环，10s 心跳定时器无法触发；
     * App 约 50s 收不到心跳就会重连，重连后原连接上的待回复任务作废。
     * 每次调模型前手动补发一次心跳，保证生成期间连接不断。
     */
    private function keepDeviceHeartbeat(): void
    {
        try {
            $worker = $this->service->getWorker();
            $sent = 0;
            foreach ($worker->uidConnections as $uid => $conn) {
                if (!isset($conn->clientType) || $conn->clientType !== 'device') {
                    continue;
                }
                $conn->send(json_encode([
                    'appType' => 0,
                    'appVersion' => $conn->appversion ?? '',
                    'content' => json_encode([
                        'uid' => $uid,
                        'workerId' => $worker->id,
                    ], JSON_UNESCAPED_UNICODE),
                    'deviceId' => $conn->deviceid ?? '',
                    'messageId' => 0,
                    'type' => 0,
                ], JSON_UNESCAPED_UNICODE));
                $sent++;
            }
            $this->setLog('补发心跳:' . $sent . ' 个设备连接', 'msg');
        } catch (\Throwable $e) {
            $this->setLog('补发心跳失败:' . $e->getMessage(), 'error');
        }
    }

    /**
     * 回复优先跟随设备当前绑定。长调模期间 App 会另开新连接并顶掉旧连接，
     * 服务端以最新连接为准并迁移设备消息监听；上传连接此刻即使仍是
     * ESTABLISHED，也已不是 App 在用的那条，按它投递回复会丢失。
     * 只有绑定仍是上传连接时才按上传连接投递。
     */
    private function replyTargetUid(): string
    {
        $uploadUid = isset($this->connection) ? (string)$this->connection->uid : '';
        $liveUid = $this->liveDeviceUid();

        if ($liveUid !== '' && $liveUid !== $uploadUid) {
            $this->setLog('设备连接已更换，改投当前连接:' . $liveUid . '（原:' . $uploadUid . '）', 'msg');
            return $liveUid;
        }

        if ($uploadUid !== '' && $this->isConnectionAlive($this->connection)) {
            return $uploadUid;
        }

        if ($liveUid !== '') {
            $this->setLog('上传连接已断开，改投设备当前连接:' . $liveUid, 'msg');
        }
        return $liveUid;
    }

    private function isConnectionOpen($connection): bool
    {
        try {
            $established = defined(TcpConnection::class . '::STATUS_ESTABLISHED')
                ? TcpConnection::STATUS_ESTABLISHED
                : 2;
            return (int)$connection->getStatus() === (int)$established;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 事件循环被 curl 阻塞时 onClose 不会及时派发，status 仍是 ESTABLISHED。
     * 用 MSG_PEEK 探测对端是否已发 FIN：空读且 feof 为真即僵尸连接；
     * MSG_PEEK 不消费数据，不影响正常帧解析。
     */
    private function isConnectionAlive($connection): bool
    {
        if (!$this->isConnectionOpen($connection)) {
            return false;
        }

        try {
            $socket = $connection->getSocket();
            if (!is_resource($socket)) {
                return false;
            }

            $peek = @stream_socket_recvfrom($socket, 1, STREAM_PEEK);
            if ($peek === '' && @feof($socket)) {
                return false;
            }
            return true;
        } catch (\Throwable $e) {
            return $this->isConnectionOpen($connection);
        }
    }

    private function liveDeviceUid(): string
    {
        $deviceId = (string)($this->payload['deviceId'] ?? '');
        if ($deviceId === '') {
            return '';
        }

        try {
            // 设备可能重连到别的 worker，本地 devices 缓存会留着旧 uid，
            // 以 Redis 绑定为准，取不到再退回本地
            $uid = (string)($this->service->getRepository()->getDeviceUid($deviceId) ?? '');
            if ($uid !== '') {
                return $uid;
            }

            $worker = $this->service->getWorker();
            return (string)($worker->devices[$deviceId] ?? '');
        } catch (\Throwable $e) {
            $this->setLog('解析设备连接失败:' . $e->getMessage(), 'error');
        }

        return '';
    }

    private function intentRecognition(array &$payload)
    {
        try {
            $this->setLog('意图识别', 'msg');
            $device = SvDevice::field('user_id,device_code,auto_type,persona_id')->where('device_code', $this->payload['deviceId'])->findOrEmpty();
            if ($device->isEmpty()) {
                throw new \Exception('设备不存在');
            }
            $groupStrategy = null;
            if ((int)$device->auto_type === 1) {
                $groupStrategy = \app\common\model\aiPersona\AiPersonaWechatInteractionConfig::where('persona_id', '=', function ($query) {
                    $query->name('sv_device')->where('device_code', $this->payload['deviceId'])->field('persona_id');
                })->findOrEmpty();
                if ($groupStrategy->isEmpty()) {
                    throw new \Exception('24h任务微信群配置不存在');
                }
                self::setLog('24h任务微信群配置策略：' . Db::getLastSql(), 'msg');
            } else {
                $groupStrategy = \app\common\model\sv\SvWechatStrategy::where('user_id', $device->user_id)->where('device_code', $this->payload['deviceId'])->findOrEmpty();
                if ($groupStrategy->isEmpty()) {
                    throw new \Exception('手动任务微信群配置不存在');
                }
                self::setLog('手动微信群配置策略：' . Db::getLastSql(), 'msg');
            }
            if ($groupStrategy === null) {
                self::setLog('私域与运营设置不存在：' . Db::getLastSql(), 'msg');
            } else {
                $this->setLog($groupStrategy->toArray(), 'msg');
                $isAiPersonaAutoTask = (int)$device->auto_type === 1;
                $isAutoGroup = $isAiPersonaAutoTask
                    ? AiPersonaOptionService::isEnabledForPersonaId((int)$device->persona_id, 'private_operation.options.auto_add_group')
                    : $groupStrategy->is_auto_group === 1;
                if ($isAutoGroup) {
                    if (is_null($groupStrategy->group_name_template) || empty($groupStrategy->sales_wechat)) {
                        throw new \Exception('微信群名称模板或销售微信不存在');
                    }
                    $contents = $payload['content']['replyContent'] ?? [];
                    $contents = array_filter($contents, function ($item) {
                        return strpos($item, '&& 1') !== false;
                    });
                    // 用户侧文本（去掉 ' && 1' 标记）
                    $cleanContents = str_replace(' && 1', '', $contents);
                    $groupname = str_replace(['{客户名}', '{销售名}', '{日期}'], [$payload['content']['replyName'], $groupStrategy->sales_wechat[0] ?? '', date('Y-m-d')], $groupStrategy->group_name_template);
                    $find = \app\common\model\wechat\AiWechatCreateGroupLog::where('device_code', $this->payload['deviceId'])
                        ->where('user_id', $device->user_id)
                        ->where('friend_id', $payload['content']['replyName'])
                        ->where('status', 1)
                        ->where('group_name', str_replace(date('Y-m-d'), '', $groupname))
                        ->where('create_time', 'between', [strtotime(date('Y-m-d 00:00:00')), strtotime(date('Y-m-d 23:59:59'))])
                        ->findOrEmpty();
                    // 触发模式分流：2=自定义关键词模糊匹配；其它（含手动策略无该字段时）走 AI 意图识别
                    if ($find->isEmpty()) {
                        if ((int)($groupStrategy->group_trigger_mode ?? 0) === \app\common\model\aiPersona\AiPersonaWechatInteractionConfig::GROUP_TRIGGER_MODE_KEYWORD) {
                            $intentStatus = $this->matchGroupKeywords($cleanContents, $groupStrategy->group_trigger_keywords ?: []);
                        } else {
                            $intentStatus = $this->getIntent(['keywords' => implode(',', $cleanContents)]);
                        }
                    } else {
                        $intentStatus = 0;
                    }

                    $result = [
                        'is_auto_group' => $groupStrategy->is_auto_group,
                        'sales_wechat' => $groupStrategy->sales_wechat,
                        'group_name_template' => $groupname,
                        'is_greeting' => $groupStrategy->is_greeting,
                        'greeting_text' => XhsPrivateMessageReplyAllocator::replaceGreetingPlaceholders((string)$groupStrategy->greeting_text, (string)($payload['content']['replyName'] ?? '')),
                        'is_share_chats' => $groupStrategy->is_share_chats,
                        'intent_status' => $intentStatus, //意图
                        'message_content' => implode(',', $cleanContents),
                    ];
                    $payload['reply']['intent'] = $result;
                } else {
                    self::setLog('没有开启自动创建微信群', 'msg');
                }
            }
        } catch (\Throwable $th) {
            //throw $th;
            $this->setLog('意图识别失败：' . $th->__toString(), 'msg');
        }
    }

    private function getIntent(array $params): int
    {
        try {
            $response = \app\common\service\ToolsService::Coze()->groupIntention($params);
            // continue;
            if ((int)$response['code'] !== 10000 || !isset($response['data']['content'])) {
                $this->setLog($response['msg'] ?? '获取意图失败', 'msg');
                return 0;
            }
            $intent = $response['data']['content'] ?? 0;
            return $intent;
        } catch (\Throwable $th) {
            //throw $th;
            $this->setLog('获取意图失败：' . $th->__toString(), 'msg');
            return 0;
        }
    }

    /**
     * 自定义关键词模糊匹配（仅匹配用户内容，不分词、不调AI）
     * @param array $contents 用户消息文本（已去掉 ' && 1' 标记）
     * @param array $keywords 自定义触发关键词
     * @return int 命中返回1，否则0
     */
    private function matchGroupKeywords(array $contents, array $keywords): int
    {
        return GroupTriggerKeywordMatcher::match($contents, $keywords);
    }

    /**
     * 拆分复合关键词（如「嗯嗯，好的」）后做双向模糊匹配
     */
    private function isGroupKeywordMatched(string $text, string $keyword): bool
    {
        return GroupTriggerKeywordMatcher::isMatched($text, $keyword);
    }

    /**
     * 按常见分隔符拆分关键词片段
     * @return string[]
     */
    private function splitGroupKeywordParts(string $keyword): array
    {
        return GroupTriggerKeywordMatcher::splitParts($keyword);
    }

    private function getReplyFiles(array $contents): array
    {
        $replyFiles = [];
        foreach ($contents as $reply) {
            $images = extractAllImageUrls($reply);
            foreach ($images as $ik => $image) {
                $replyFiles[] = \app\common\service\FileService::getFileUrl($image);
            }
        }
        return $replyFiles;
    }

    /**
     * 发送错误响应
     * @param array $request 请求参数
     * @param mixed $content 错误内容
     * @return void
     */
    private function sendErrorResponse(array $request, $content)
    {
        try {
            $payload['reply'] = array(
                'type' => 1,
                'content' => [$content],
                'link' => '',
                'targetRecipient' => $request['replyName'] ?? ($request['content']['replyName'] ?? ''),
                'lastMessageContent' => $request['replyContent'] ?? ($request['content']['replyContent'] ?? '')
            );
            $payload['type'] = 6;
            $this->setLog('sendErrorResponse', 'msg');
            $this->setLog($payload, 'msg');

            if (!empty($this->uid)) {
                //$this->sendResponse($this->uid, $payload, $payload['reply']);
            }
        } catch (\Exception $e) {
            $this->setLog('sendErrorResponse' . $e, 'error');
        }
    }

    /**
     * 发送到Web端
     * @param array|\think\Model $account 账号信息(SvAccount模型)
     * @param array $content 内容信息
     * @return void
     */
    private function sendToWeb($account, array $content)
    {
        try {
            $userId = $account['user_id'];
            $sources = WorkerEnum::WS_SOURCES;
            foreach ($sources as $source) {
                $uid = $this->service->getRedis()->get("xhs:user:{$source}:{$userId}");
                if ($uid) {
                    $message = array(
                        'messageId' => $uid,
                        'type' => $content['type'],
                        'appType' => $this->appType,
                        'deviceId' => $account['device_code'],
                        'appVersion' => $this->payload['appVersion'] ?? WorkerEnum::APP_VERSION,
                        'code' => WorkerEnum::SUCCESS_CODE,
                        'reply' => $content
                    );
                    $this->sendResponse($uid,  $message,  $message['reply']);
                }
            }
            // $uid = $this->service->getRedis()->get("xhs:user:pc:{$userId}") ?? $this->service->getRedis()->get("xhs:user:wmprog:{$userId}");
            // if ($uid) {
            //     $message = array(
            //         'messageId' => $uid,
            //         'type' => $content['type'],
            //         'appType' => 3,
            //         'deviceId' => $account['device_code'],
            //         'appVersion' => $this->payload['appVersion'] ?? WorkerEnum::APP_VERSION,
            //         'code' => WorkerEnum::SUCCESS_CODE,
            //         'reply' => $content
            //     );
            //     $this->sendResponse($uid,  $message,  $message['reply']);
            // }
        } catch (\Exception $e) {
            $this->setLog('sendToWeb' . $e, 'error');
        }
    }
}
