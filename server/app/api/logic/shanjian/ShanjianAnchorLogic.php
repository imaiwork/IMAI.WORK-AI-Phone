<?php

namespace app\api\logic\shanjian;

use app\api\logic\ApiLogic;
use app\api\logic\service\TokenLogService;
use app\common\enum\user\AccountLogEnum;
use app\common\logic\AccountLogLogic;
use app\common\model\shanjian\ShanjianAnchor;
use app\common\model\user\User;
use app\common\model\user\UserTokensLog;
use app\common\service\ConfigService;
use app\common\service\digitalHuman\PublicAnchorBindService;
use app\common\service\FileService;
use app\common\service\UserDisplaySanitizer;
use think\exception\HttpResponseException;
use think\facade\Log;

class ShanjianAnchorLogic extends ApiLogic
{
    const SHANJIAN_AVATAR = 'shanjianAvatar';
    const SHANJIAN_AVATAR_PRO = 'shanjianAvatarPro';
    const SHANJIAN_VOICE = 'shanjianVoice';
    const SHANJIAN_VIDEO = 'shanjianVideo';

    const CLONE_TYPE_FAST = 1;
    const CLONE_TYPE_PRO = 2;


    public static function add(array $params)
    {
        Log::channel('shanjiannotice')->write('定时任务闪剪');
        $user_id      = $params['user_id'] ?? self::$uid;
        $dh_id        = $params['dh_id'];

        // 并发去重：本用户同 dh_id 进行中/成功则跳过；失败软删后重提
        $exists = PublicAnchorBindService::takeOwnShanjianForSubmit((int)$dh_id, (int)$user_id, self::CLONE_TYPE_FAST);
        $placeholder = null;
        if (!empty($exists)) {
            if (trim((string)$exists->task_id) !== '') {
                Log::channel('shanjiannotice')->write('极速克隆记录已存在，跳过：dh_id=' . $dh_id . ' user_id=' . $user_id);
                self::$returnData = ['id' => $exists->id];
                return true;
            }
            $placeholder = $exists;
        }

        $digitalHuman = PublicAnchorBindService::ownedPublic((int)$dh_id, (int)$user_id);
        if (empty($digitalHuman)) {
            Log::channel('shanjiannotice')->write('公共形象不属于当前用户：dh_id=' . $dh_id . ' user_id=' . $user_id);
            self::setError('公共形象不属于当前用户');
            return false;
        }
        $task_ids = json_decode((string)$digitalHuman->task_ids, true) ?: [];

        $name                            = $params['name'] ?? '形象合成' . date('YmdHi');
        $task_id                         = generate_unique_task_id();
        $task_ids['shanjian']['task_id'] = $task_id;
        $param['task_id']                = $task_id;
        $param['user_id']                = $user_id;
        $param['videoUrl']               = $params['anchor_url'] ?? "";
        $param['authVideoUrl']           = $params['authorized_url'] ?? "";
        $shanjianAuth                    = ConfigService::get('digital_human', 'shanjian_auth', '数字人');
        $param['authText']               = UserDisplaySanitizer::digitalHumanAuthName($shanjianAuth);
        $scene                           = self::SHANJIAN_AVATAR;
        $response                        = self::requestUrl($param, $scene, $user_id, $task_id);
        if (isset($response['code']) && $response['code'] == 10000) {
            $digitalHuman->task_ids = json_encode($task_ids);
            $digitalHuman->save();

            $data  = [
                'user_id'        => $user_id,
                'task_id'        => $task_id,
                'pic'            => $params['pic'] ?? '',
                'name'           => $name,
                'anchor_url'     => $params['anchor_url'] ?? '',
                'authorized_pic' => $params['authorized_pic'] ?? '',
                'authorized_url' => $params['authorized_url'] ?? '',
                'create_time'    => time(),
                'dh_id'          => $dh_id,
                'clone_type'     => self::CLONE_TYPE_FAST,
                'remark'         => '',
            ];
            if (!empty($placeholder)) {
                unset($data['create_time']);
                $placeholder->save($data);
                $data['id'] = $placeholder->id;
            } else {
                $model = new ShanjianAnchor();
                $model->save($data);
                $data['id'] = $model->id;
            }
            self::$returnData = $data;
            return true;
        } else {
            $msg = $response['message'] ?? '检验失败';
            if (!empty($placeholder)) {
                $placeholder->save([
                    'status' => 2,
                    'remark' => $msg,
                ]);
            }
            Log::channel('shanjiannotice')->write('定时任务闪剪形象创建失败，' . $msg);
            $task_ids['shanjian']['status'] = 2;
            $digitalHuman->task_ids         = json_encode($task_ids);
            $digitalHuman->remark           = $msg;
            $digitalHuman->status           = 3;
            $digitalHuman->save();
            self::setError($msg);
            return false;
        }
    }

    /**
     * 专业数字人克隆（一克三）
     */
    public static function addPro(array $params)
    {
        Log::channel('shanjiannotice')->write('定时任务闪剪专业克隆');
        $user_id      = $params['user_id'] ?? self::$uid;
        $dh_id        = $params['dh_id'];

        // 并发去重：本用户同 dh_id 进行中/成功则跳过；失败软删后重提
        $exists = PublicAnchorBindService::takeOwnShanjianForSubmit((int)$dh_id, (int)$user_id, self::CLONE_TYPE_PRO);
        $placeholder = null;
        if (!empty($exists)) {
            if (trim((string)$exists->task_id) !== '') {
                Log::channel('shanjiannotice')->write('专业克隆记录已存在，跳过：dh_id=' . $dh_id . ' user_id=' . $user_id);
                self::$returnData = ['id' => $exists->id];
                return true;
            }
            $placeholder = $exists;
        }

        $digitalHuman = PublicAnchorBindService::ownedPublic((int)$dh_id, (int)$user_id);
        if (empty($digitalHuman)) {
            Log::channel('shanjiannotice')->write('公共形象不属于当前用户：dh_id=' . $dh_id . ' user_id=' . $user_id);
            self::setError('公共形象不属于当前用户');
            return false;
        }
        $task_ids = json_decode((string)$digitalHuman->task_ids, true) ?: [];

        $name                                = $params['name'] ?? '专业形象合成' . date('YmdHi');
        $task_id                             = generate_unique_task_id();
        $task_ids['shanjian_pro']            = $task_ids['shanjian_pro'] ?? ['task_id' => '', 'status' => 0];
        $task_ids['shanjian_pro']['task_id'] = $task_id;
        $param['task_id']                    = $task_id;
        $param['user_id']                    = $user_id;
        $param['videoUrl']                   = $params['anchor_url'] ?? "";
        $param['authVideoUrl']               = $params['authorized_url'] ?? "";
        $shanjianAuth                        = ConfigService::get('digital_human', 'shanjian_auth', '数字人');
        $param['authText']                   = UserDisplaySanitizer::digitalHumanAuthName($shanjianAuth);
        if (!empty($params['resolution'])) {
            $param['resolution'] = (int)$params['resolution'];
        }
        $response = self::requestUrl($param, self::SHANJIAN_AVATAR_PRO, $user_id, $task_id);
        if (isset($response['code']) && $response['code'] == 10000) {
            $digitalHuman->task_ids = json_encode($task_ids);
            $digitalHuman->save();

            $data  = [
                'user_id'        => $user_id,
                'task_id'        => $task_id,
                'pic'            => $params['pic'] ?? '',
                'name'           => $name,
                'anchor_url'     => $params['anchor_url'] ?? '',
                'authorized_pic' => $params['authorized_pic'] ?? '',
                'authorized_url' => $params['authorized_url'] ?? '',
                'create_time'    => time(),
                'dh_id'          => $dh_id,
                'clone_type'     => self::CLONE_TYPE_PRO,
                'remark'         => '',
            ];
            if (!empty($placeholder)) {
                unset($data['create_time']);
                $placeholder->save($data);
                $data['id'] = $placeholder->id;
            } else {
                $model = new ShanjianAnchor();
                $model->save($data);
                $data['id'] = $model->id;
            }
            self::$returnData = $data;
            return true;
        }

        $msg = $response['message'] ?? '检验失败';
        if (!empty($placeholder)) {
            $placeholder->save([
                'status' => 2,
                'remark' => $msg,
            ]);
        }
        Log::channel('shanjiannotice')->write('定时任务闪剪专业形象创建失败，' . $msg);
        $task_ids['shanjian_pro']['status'] = 2;
        $digitalHuman->task_ids             = json_encode($task_ids);
        $digitalHuman->remark               = $msg;
        $digitalHuman->status               = 3;
        $digitalHuman->save();
        self::setError($msg);
        return false;
    }


    public static function delete($id)
    {
        try {
            if (is_string($id)) {
                ShanjianAnchor::destroy(['id' => $id, 'user_id' => self::$uid]);
            } else {
                ShanjianAnchor::whereIn('id', $id)->where('user_id', self::$uid)
                    ->select()->delete();
            }
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function detail(array $params)
    {
        $model = ShanjianAnchor::where('id', $params['id'])
            ->where('user_id', self::$uid)
            ->findOrEmpty();
        if ($model->isEmpty()) {
            self::setError('记录不存在');
            return false;
        }
        self::$returnData = $model->toArray();
        return true;
    }


    private static function requestUrl(array $request, string $scene, int $userId, string $taskId): array
    {

        $requestService = \app\common\service\ToolsService::Shanjian();

        [$tokenScene, $tokenCode] = match ($scene) {
            self::SHANJIAN_AVATAR => ['human_avatar_shanjian', AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_SHANJIAN],
            self::SHANJIAN_AVATAR_PRO => ['human_avatar_shanjian_pro', AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_SHANJIAN_PRO],
            self::SHANJIAN_VOICE => ['human_voice_shanjian', AccountLogEnum::TOKENS_DEC_HUMAN_VOICE_SHANJIAN],
            self::SHANJIAN_VIDEO => ['human_video_shanjian', AccountLogEnum::TOKENS_DEC_HUMAN_VIDEO_SHANJIAN],
        };

        //计费
        $unit = TokenLogService::checkToken($userId, $tokenScene);
        // 添加辅助参数
        $request['task_id'] = $taskId;
        $request['user_id'] = $userId;
        $request['now'] = time();
        switch ($scene) {
            case self::SHANJIAN_AVATAR:
                $response = $requestService->fastTrain($request);
                break;
            case self::SHANJIAN_AVATAR_PRO:
                $response = $requestService->trainPro($request);
                break;
            case self::SHANJIAN_VOICE:
                $response = $requestService->voiceTrain($request);
                break;
            case self::SHANJIAN_VIDEO:
                $response = $requestService->virtualmanBroadcast($request);
                break;
            default:
        }
        //成功响应，需要扣费
        if (isset($response['code']) && $response['code'] == 10000) {

            $points = $unit;

            if ($points > 0) {

                $extra = [];
                switch ($scene) {
                    case self::SHANJIAN_AVATAR:
                    case self::SHANJIAN_AVATAR_PRO:
                    case self::SHANJIAN_VOICE:
                        $extra = ['算力单价' => $unit, '实际消耗算力' => $points];
                        break;
                    case self::SHANJIAN_VIDEO:
                        $duration = $response['data']['duration'] ?? 1;
                        $points = round($duration * $unit,2);
                        $extra = ['视频时长' => $duration, '算力单价' => $unit, '实际消耗算力' => $points];
                        break;
                    default:
                }
                //token扣除
                User::userTokensChange($userId, $points);

                //记录日志
                AccountLogLogic::recordUserTokensLog(true, $userId, $tokenCode, $points, $taskId, $extra);
            }
        }

        return $response;
    }

    public static function updateAnchor(array $data): bool
    {
        $model = ShanjianAnchor::where('task_id', $data['task_id'])->where('user_id', $data['user_id'])->where('status', 1)->select()
            ->each(function ($item) use ($data) {
                // 公共数字人形象：必须与子任务同属一个用户
                $digitalHuman = PublicAnchorBindService::ownedPublic((int)$item->dh_id, (int)$item->user_id);
                if (empty($digitalHuman)) {
                    PublicAnchorBindService::logSkipUnowned((int)$item->dh_id, (int)$item->user_id, 'ShanjianAnchorLogic::updateAnchor');
                }
                $task_ids = !empty($digitalHuman) ? (json_decode((string)$digitalHuman->task_ids, true) ?: []) : [];
                $cloneType = (int)($item->clone_type ?? self::CLONE_TYPE_FAST);
                $taskKey = $cloneType === self::CLONE_TYPE_PRO ? 'shanjian_pro' : 'shanjian';
                $refundScene = $cloneType === self::CLONE_TYPE_PRO ? 'human_avatar_shanjian_pro' : 'human_avatar_shanjian';

                $owned = !empty($digitalHuman);
                if (in_array($data['status'], ['failed', 'succeed'])) {
                    $item->status = ($data['status'] == 'succeed') ? 3 : 2;
                    // TODO 失败退费
                    if ($item->status == 2) {
                        $task_ids[$taskKey] = $task_ids[$taskKey] ?? ['task_id' => '', 'status' => 0];
                        $task_ids[$taskKey]['status'] = 2;
                        if ($owned) {
                            $digitalHuman->task_ids = json_encode($task_ids);
                            $digitalHuman->status = 3;
                            $digitalHuman->remark = $data['errorMessage'] ?? '合成失败';
                        }

                        self::refundTokens($item->user_id, $data['taskId'], $data['task_id'], $refundScene);
                        $item->remark = $data['errorMessage'];
                    } else {
                        $item->anchor_id = $data['result']['virtualmanId'];
                        // 专业克隆成功只落库形象，不串联音色
                        if ($cloneType === self::CLONE_TYPE_PRO) {
                            $task_ids['shanjian_pro'] = $task_ids['shanjian_pro'] ?? ['task_id' => '', 'status' => 0];
                            $task_ids['shanjian_pro']['status'] = 3;
                            if ($owned) {
                                $digitalHuman->task_ids = json_encode($task_ids);
                            }
                            $item->status = 3;
                        } else {
                            $param = [
                                'audioUrl' => $item->anchor_url,
                                'user_id' => $item->user_id,
                                'task_id' => $item->task_id,
                            ];
                            try {
                                $scene = self::SHANJIAN_VOICE;
                                $response = self::requestUrl($param, $scene, $item->user_id, $item->task_id);
                                Log::channel('shanjiannotice')->write('闪剪音色结果返回'.json_encode($response,JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                                if (isset($response['code']) && $response['code'] == 10000) {
                                    $task_ids['shanjian']['status'] = 1;
                                    if ($owned) {
                                        $digitalHuman->task_ids = json_encode($task_ids);
                                        $digitalHuman->status = 1;
                                    }

                                    $item->status = 4;
                                }else{
                                    $task_ids['shanjian']['status'] = 2;
                                    $item->status = 5;
                                    $item->remark = $response['message'] ?? '';
                                    if ($owned) {
                                        $digitalHuman->task_ids = json_encode($task_ids);
                                        $digitalHuman->status = 3;
                                        $digitalHuman->remark = $item->remark;
                                    }
                                }
                            } catch (HttpResponseException $e) {
                                $task_ids['shanjian']['status'] = 2;
                                $item->status = 5;
                                $response = $e->getResponse();   // 先拿到 Response 对象
                                $responsedata     = $response->getData(); // 返回的就是数组
                                Log::channel('shanjiannotice')->write('闪剪音色结果返回2'.json_encode($responsedata,JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

                                $item->remark = $responsedata['msg'] ?? '';
                                if ($owned) {
                                    $digitalHuman->task_ids = json_encode($task_ids);
                                    $digitalHuman->status = 3;
                                    $digitalHuman->remark = $item->remark;
                                }
                            }catch (\Exception $e) {
                                $task_ids['shanjian']['status'] = 2;
                                $item->status = 5;
                                $item->remark = $e->getMessage() ?? '';
                                if ($owned) {
                                    $digitalHuman->task_ids = json_encode($task_ids);
                                    $digitalHuman->status = 3;
                                    $digitalHuman->remark = $item->remark;
                                }
                            }
                        }
                    }


                }
                if ($owned) {
                    $digitalHuman->save();
                }
                $item->save();

                // 多 key 池：专业克隆 status=3 即终态（不串音色），实时上报资产绑定；
                // 极速克隆此处 status=3/4 是中间态，等 updateVoice 推到 6 再报。
                if ($cloneType === self::CLONE_TYPE_PRO && (int)$item->status === 3) {
                    \app\common\service\ShanjianAssetReportService::reportAvatarRow($item);
                }
            });

        return true;
    }



    /**
     * @desc 退费
     * @param int $userId
     * @param int $id
     * @param string $taskId
     * @param string $type
     * @return bool
     */
    public static function refundTokens(int $userId, string $result_id, string $taskId, string $type): bool
    {

        try {
            [$typeIndex, $typeID] = match ($type) {
                'human_avatar_shanjian' => [1, AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_SHANJIAN],
                'human_avatar_shanjian_pro' => [1, AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_SHANJIAN_PRO],
                'human_voice_shanjian' => [2, AccountLogEnum::TOKENS_DEC_HUMAN_VOICE_SHANJIAN],
                'human_video_shanjian' => [4, AccountLogEnum::TOKENS_DEC_HUMAN_VIDEO_SHANJIAN],
            };
            // 请求查询接口
            $requestParams = [
                'taskId' => $result_id,
                'task_id' => $taskId
            ];
            $response = \app\common\service\ToolsService::Shanjian()->status($requestParams);
            $fastAvatarFailed = $typeID === AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_SHANJIAN
                && ($response['data']['status'] ?? null) === 'failed';
            if (!$fastAvatarFailed && isset($response['code']) && $response['code'] == 10000) {
                return true;
            }
            AccountLogLogic::refundTaskOnce((int)$userId, (int)$typeID, (string)$taskId);

            return true;
        } catch (\Throwable $e) {
            Log::channel('shanjiannotice')->write('闪剪退费失败'.$e->getMessage());
            return false;
        }
    }

    public static function updateVoice(array $data): bool
    {
        $model = ShanjianAnchor::where('task_id', $data['task_id'])->where('user_id', $data['user_id'])->where('status', 4)->select()
            ->each(function ($item) use ($data) {

                if (in_array($data['status'], ['failed', 'succeed'])) {
                    $item->status = ($data['status'] == 'succeed') ? 6 : 5;
                    // TODO 失败退费
                    if ($item->status == 5) {
                        self::refundTokens($item->user_id,  $data['taskId'],$data['task_id'], 'human_voice_shanjian');
                        $item->remark = $data['errorMessage'];
                    }else{
                        $item->voice_id = $data['result']['speakerId'] ?? '';
                        $item->voice_url = FileService::downloadFileBySource($data['result']['demoAudioUrl'], 'audio');

                    }

                }
                $item->save();

                // 多 key 池：极速克隆 status=6（形象+音色完整终态）实时上报资产绑定
                if ((int)$item->status === 6) {
                    \app\common\service\ShanjianAssetReportService::reportAvatarRow($item);
                }
            });

        return true;
    }

    /**
     * 一克三隐藏同批普通（极速）记录，只展示专业记录
     * 表名通过 name() 自动带数据库前缀，不硬编码 la_
     *
     * @param mixed $query
     * @param string $alias 主表别名，如 sj；无别名传空字符串
     * @return mixed
     */
    public static function applyCloneModeFilter($query, string $alias = '')
    {
        $prefix = $alias !== '' ? $alias . '.' : '';
        $cloneTypeCol = $prefix . 'clone_type';
        $dhIdCol = $prefix . 'dh_id';

        return $query->where(function ($q) use ($cloneTypeCol, $dhIdCol) {
            $q->where($cloneTypeCol, '<>', self::CLONE_TYPE_FAST)
                ->whereOr($dhIdCol, '=', 0)
                ->whereOr(function ($q2) use ($dhIdCol) {
                    $q2->whereNotExists(function ($sub) use ($dhIdCol) {
                        $sub->name('digital_human_anchor')
                            ->whereColumn('id', $dhIdCol)
                            ->where('clone_mode', 3)
                            ->whereNull('delete_time');
                    });
                });
        });
    }

    public static function authorizedList($data)
    {
        //TODO 新增分页
        $pageNo = ($data['page_no'] - 1) * $data['page_size'];
        $pageSize = $data['page_size'];
        $name = $data['name'] ?? '';

        $result = self::applyCloneModeFilter(
            ShanjianAnchor::where(['user_id' => self::$uid])
                ->where('status', '>', 2)
        )
            ->limit($pageNo, $pageSize)
            ->when($name, function ($query) use ($name) {
                $query->where('name', 'like', '%' . $name . '%');
            })
            ->order('create_time', 'desc')
            ->group('authorized_url')
            ->select()
            ->toArray();

        $count = self::applyCloneModeFilter(
            ShanjianAnchor::where(['user_id' => self::$uid])
                ->when($name, function ($query) use ($name) {
                    $query->where('name', 'like', '%' . $name . '%');
                })
                ->where('status', '>', 2)
        )
            ->group('authorized_url')
            ->count();

        $data = [
            'lists' => $result,
            'count' =>  $count,
            'page_no' => $data['page_no'],
            'page_size' => $data['page_size'],
        ];
        return $data;
    }

}
