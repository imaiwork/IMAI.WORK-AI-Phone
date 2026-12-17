<?php

namespace app\api\logic\sora;

use app\api\logic\ApiLogic;
use app\api\logic\service\TokenLogService;
use app\api\logic\WechatLogic;
use app\common\enum\user\AccountLogEnum;
use app\common\logic\AccountLogLogic;
use app\common\model\notice\NoticeRecord;
use app\common\model\sora\SoraAnchor;
use app\common\model\sora\SoraVideoSetting;
use app\common\model\sora\SoraVideoTask;
use app\common\model\user\User;
use app\common\model\user\UserAuth;
use app\common\service\CopyGuard;
use app\common\service\copywriting\VideoPromptService;
use think\facade\Db;
use think\facade\Log;

/**
 * SoraVideoTaskLogic
 * sora视频任务逻辑处理
 */
class SoraVideoSettingLogic extends ApiLogic
{
    const SORA_VIDEO_CREATE = 'sora_video_create';
    const SORA_PRO_VIDEO_CREATE = 'sora_pro_video_create';
    const SORA_COPYWRITING_CREATE = 'sora_copywriting_create';
    const SORA_VIDEO_STATUS = 'sora_video_status';
    const SEEDANCE2_480P_IMAGE2VIDEO_CREATE = 'seedance2_480p_image2video_create';
    const SEEDANCE2_480P_VIDEO2VIDEO_CREATE = 'seedance2_480p_video2video_create';
    const SEEDANCE2_720P_IMAGE2VIDEO_CREATE = 'seedance2_720p_image2video_create';
    const SEEDANCE2_720P_VIDEO2VIDEO_CREATE = 'seedance2_720p_video2video_create';
    const SEEDANCE2_VIDEO_STATUS = 'seedance2_video_status';


    public static function add(array $params): bool
    {
        $successNum   = 0;
        $errorNum     = 0;
        $errorMsg     = '';
        $content      = $params['content'] ?? '';
        $gender       = $params['gender'] ?? '无';
        $image_urls   = $params['image_urls'] ?? [];
        $video_urls   = $params['video_urls'] ?? [];

        // 记录标题：优先用用户填的 / 前端从 AI 提示词里带过来的名字，
        // 只有拿到前端那个「时间戳 + 一句话生成视频」默认名时才自己从提示词里提炼。
        // 旧逻辑是 mb_substr($content, 0, 10)，而 content 是 AI 提示词，
        // 头十个字符正好是「7秒竖屏9:16，写」这类参数前缀，主题全丢。
        $title = self::resolveTitle((string)($params['name'] ?? ''), (string)$content);

        if (!empty($video_urls)){
            $inDuration = 0;
            foreach ($video_urls as $video_url){
                $inDuration += $video_url['duration'];
            }
            if ($inDuration > 15){
                message('参考视频总时长不能超过15秒');
            }
        }
        $aspect_ratio = $params['aspect_ratio'];    //输出比例
        $proportion   = explode(':', $aspect_ratio);
        $width        = $proportion[0];
        $height       = $proportion[1];
        $duration     = !empty($params['duration']) ? $params['duration'] : 4;  //输出时长
        $number       = $params['number'] ?? 1;                                 //生成视频数量
        $taskId       = generate_unique_task_id();
        $ai_type      = $params['ai_type'] ?? 0;
        if ($params['model'] == 'sora-2'){
            $model = 1;
        } else if ($params['model'] == 'sora2-pro'){
            $model = 2;
        } else if ($params['model'] == 'seedance2.0' && $params['first_last_frame'] == 0 && $params['resolution'] == '480p'){
            $model = empty($video_urls)? 3 : 4;
            $scene = $model == 3 ? self::SEEDANCE2_480P_IMAGE2VIDEO_CREATE : self::SEEDANCE2_480P_VIDEO2VIDEO_CREATE;
        } else if ($params['model'] == 'seedance2.0' && $params['first_last_frame'] == 0 && $params['resolution'] == '720p'){
            $model = empty($video_urls)? 5 : 6;
            $scene = $model == 5 ? self::SEEDANCE2_720P_IMAGE2VIDEO_CREATE : self::SEEDANCE2_720P_VIDEO2VIDEO_CREATE;
        } else if ($params['model'] == 'seedance2.0' && $params['first_last_frame'] == 1){
            $model = $params['resolution'] == '480p' ? 3 : 5;
            $scene = $model == 3 ? self::SEEDANCE2_480P_IMAGE2VIDEO_CREATE : self::SEEDANCE2_720P_IMAGE2VIDEO_CREATE;
        }else{
            message('模型参数错误');
        }

        // 所有模型走同一个标题口径。旧代码 sora-2 用前端传的默认名、seedance 用 content 前 10 字，
        // 同一句需求在两个模型下标题风格完全不同。
        $name = $title;

        $anchor_ids   = $params['anchor_ids'] ?? [];

        $keywords = $content;
        if (!empty($anchor_ids)) {
            foreach ($anchor_ids as $anchor_id) {
                $anchor = SoraAnchor::where('anchor_id', '=', $anchor_id)->where('status', '=', 1)->findOrEmpty();
                if ($anchor->isEmpty()) {
                    message('角色不存在');
                }
                $keywords = str_replace($anchor['name'], ' @' . $anchor['anchor_id'] . ' ', $keywords);
            }
        }

        if (empty($name) || empty($number)) {
            message('参数错误');
        }

        if ($params['first_last_frame'] == 1){
            if (empty($image_urls) || count($image_urls)!=2){
                message('请上传首尾帧图片');
            }
        }

        try {
            Db::startTrans();
            $insert  = [
                'user_id'       => self::$uid,
                'name'          => $name,
                'task_id'       => $taskId,
                'status'        => 0,
                'video_count'   => $number,
                'copywriting'   => $keywords,
                'ai_type'       => $ai_type,
                'pic'           => 'static/images/creationRecord.jpg',
                'model_version' => $model,
            ];
            $setting = SoraVideoSetting::create($insert);

            // sora创建视频任务
            if (in_array($model, [1, 2])){
                for ($i = 0; $i < $number; $i++) {
                    $request = [
                        'test_sora'    => 1,
                        'prompt'       => !empty($keywords) ? $keywords : '无',
                        'aspect_ratio' => $aspect_ratio,
                        'duration'     => $duration,
                        'model'        => $model,
                    ];
                    if ($request['duration'] == 15) {
                        $request['quality'] = 'high';
                    } else {
                        $request['quality'] = 'standard';
                    }

                    // 素材图片不为空
                    if (!empty($image_urls)) {
                        // 生成的视频选择素材图片，按顺序只可选择一张
                        if (count($image_urls) == 1) {
                            $key = 0;
                        } else {
                            if ($i > count($image_urls)) {
                                $key = $i % count($image_urls);
                            } else {
                                $key = $i;
                            }
                        }
                        $request['image_urls'][] = $image_urls[$key];
                    }

                    $scene       = $model == 2 ? self::SORA_PRO_VIDEO_CREATE : self::SORA_VIDEO_CREATE;
                    $videoTaskId = generate_unique_task_id();
                    $insertTask  = [
                        'user_id'          => self::$uid,
                        'video_setting_id' => $setting->id,
                        'name'             => $name . '_' . ($i + 1),
                        'task_id'          => $videoTaskId,
                        'pic'              => 'static/images/creationRecord.jpg',
                        'status'           => 0,
                        'gender'           => $gender,
                        'ai_type'          => $ai_type,
                        'duration'         => $duration,
                        'msg'              => $keywords,
                        'create_time'      => time(),
                        'update_time'      => time(),
                        'model_version'    => $model,
                        'width'            => $width,
                        'height'           => $height,
                    ];
                    $result      = self::requestUrl($request, $scene, self::$uid, $videoTaskId);
                    if (!empty($result) && isset($result['code']) && $result['code'] == 10000) {
                        self::$returnData['id'][] = $result['data']['id'] ?? '';
                        $insertTask['extra']      = json_encode([
                                                                    'copywriting' => $keywords,
                                                                    'image_urls'  => $image_urls,
                                                                    'video_id'    => $result['data']['id'] ?? '',
                                                                    'anchor_ids'  => $anchor_ids,
                                                                ], JSON_UNESCAPED_UNICODE);
                        SoraVideoTask::create($insertTask);
                    } else {
                        $errorNum += 1;
                    }
                    usleep(100000);
                }
            }else{
                // seedance2.0
                $contents = [];
                // 首尾帧生成视频参数
                if ($params['first_last_frame'] == 1){
                    if (!empty($keywords)) {
                        $contents[] = [
                            "type" => "text",
                            "text" => $keywords,
                        ];
                    }
                    $contents[] = [
                        "type"      => "image_url",
                        "image_url" => [
                            "url" => $image_urls[0],
                        ],
                        "role" => "first_frame",
                    ];
                    $contents[] = [
                        "type"      => "image_url",
                        "image_url" => [
                            "url" => $image_urls[1],
                        ],
                        "role" => "last_frame",
                    ];
                }else{
                    // 常规生成视频参数
                    if (!empty($keywords)) {
                        $contents[] = [
                            "type" => "text",
                            "text" => $keywords,
                        ];
                    }
                    if (!empty($image_urls)) {
                        foreach ($image_urls as $image_url){
                            $contents[] = [
                                "type"      => "image_url",
                                "image_url" => [
                                    "url" => $image_url,
                                ],
                                "role" => "reference_image",
                            ];
                        }
                    }
                    if (!empty($video_urls)) {
                        foreach ($video_urls as $video_url){
                            $contents[] = [
                                "type"      => "video_url",
                                "video_url" => [
                                    "url" => $video_url['url'],
                                ],
                                "role" => "reference_video",
                            ];
                        }
                    }
                }

                for ($i = 0; $i < $number; $i++) {
                    $request = [
                        'model'          => 'doubao-seedance-2-5-260628',
                        'content'        => $contents,
                        'generate_audio' => True,
                        // 首尾帧模式必须传 adaptive：画面比例由首帧决定，显式比例会被中台判为生成失败
                        'ratio'          => $params['first_last_frame'] == 1 ? 'adaptive' : $aspect_ratio,
                        'duration'       => (int)$duration,
                        'resolution'     => $params['resolution'] == '720p' ? '720p' : '480p',
                        'model_version'  => $model,
                    ];
                    $videoTaskId = generate_unique_task_id();
                    $insertTask  = [
                        'user_id'          => self::$uid,
                        'video_setting_id' => $setting->id,
                        'name'             => $i == 0 ? $name : $name . '_' . ($i + 1),
                        'task_id'          => $videoTaskId,
                        'pic'              => 'static/images/creationRecord.jpg',
                        'status'           => 0,
                        'gender'           => $gender,
                        'ai_type'          => $ai_type,
                        'duration'         => $duration,
                        'msg'              => $keywords,
                        'create_time'      => time(),
                        'update_time'      => time(),
                        'model_version'    => $model,
                        'width'            => $width,
                        'height'           => $height,
                    ];
                    $result      = self::requestUrl($request, $scene, self::$uid, $videoTaskId);
                    if (!empty($result) && isset($result['code']) && $result['code'] == 10000) {
                        self::$returnData['id'][] = $result['data']['id'] ?? '';
                        $insertTask['extra']      = json_encode([
                                                                    'copywriting' => $keywords,
                                                                    'image_urls'  => $image_urls,
                                                                    'video_urls'  => $video_urls,
                                                                    'video_id'    => $result['data']['id'] ?? '',
                                                                ], JSON_UNESCAPED_UNICODE);
                        SoraVideoTask::create($insertTask);
                    } else {
                        $errorMsg .= $result['message'] ?? '生成失败，请更换素材或提示词重试' . ' ';
                        $errorNum += 1;
                    }
                    usleep(100000);
                }
            }

            self::$returnData                = $setting->toArray();
            self::$returnData['success_num'] = $successNum;
            self::$returnData['error_num']   = $errorNum;
            self::$returnData['task_id']     = $taskId;
            self::$returnData['total_num']   = $number;
            $update                          = [
                'extra'       => json_encode([
                                                 'image_urls' => $image_urls,
                                             ], JSON_UNESCAPED_UNICODE),
                'status'      => $errorNum == 0 ? 2 : ($errorNum == $number ? 4 : 5),
                'success_num' => $successNum,
                'error_num'   => $errorNum
            ];
            SoraVideoSetting::update($update, ['id' => $setting->id]);
            if ($update['status'] == 4){
                self::setError($errorMsg);
                return false;
            }

            $mnpMessage = [
                'openid'   => UserAuth::mnpOpenid((int)self::$uid),
                'scene_id' => 402,
                'name'     => $name,
                'time'     => date('Y-m-d H:i:s', time()),
                'status'   => '开始'
            ];
            WechatLogic::sendMnpMessage($mnpMessage);
            Db::commit();
            return true;
        } catch (\Exception $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * 创作记录标题。
     *
     * 用户填了名字（含前端从 AI 提示词里带过来的标题）就用用户的；只有拿到前端那个
     * 「时间戳 + 一句话生成视频」默认名时，才从提示词里提炼。
     * 提炼不出来（空提示词 / 整段都是参数）时给一个带时间的兜底名，至少能在列表里区分。
     */
    private static function resolveTitle(string $name, string $content): string
    {
        $name = trim($name);
        if ($name !== '' && !self::isAutoName($name)) {
            // 用户自己填的名字原样保留，只按字段长度收口，不做标点/字数规整
            return mb_substr($name, 0, 50);
        }

        $derived = VideoPromptService::fallbackTitle($content);
        if ($derived !== '') {
            return $derived;
        }

        return '一句话视频 ' . date('m-d H:i');
    }

    /** 前端「视频名称」输入框的默认值，不当作真实标题 */
    private static function isAutoName(string $name): bool
    {
        // 202610291545一句话生成视频 / 202610291545一句话视频
        if (preg_match('/^\d{10,14}\s*一句话(生成)?视频$/u', $name)) {
            return true;
        }
        // 后端历史默认名：一句话视频-SD2.5(480p)2026-10-29 15:45:01 / 一句话视频-(sora2)...
        if (preg_match('/^一句话(生成)?视频\s*[-－—]?\s*[（(]?\s*(sora2(-pro)?|sora-2|SD2(\.\d+)?(\((480|720)p\))?)\s*[）)]?[\s\d\-:：]*$/iu', $name)) {
            return true;
        }
        // 兜底名：一句话视频 10-29 15:45
        return (bool)preg_match('/^一句话(生成)?视频\s+\d{1,2}-\d{1,2}\s+\d{1,2}:\d{2}$/u', $name);
    }

    /**
     * @desc 失败任务重试
     * @param int $id
     * @return bool
     * @date 2026/3/2 12:00
     * @author MonitorAllen
     */
    public static function retry($id)
    {
        if (!$id) {
            self::setError('参数错误');
            return false;
        }

        // 获取当前失败任务
        $task = SoraVideoTask::where('id', $id)->find();
        if (!$task) {
            self::setError('任务不存在');
            return false;
        }

        if (!in_array($task->status, [2, 3])) {
            self::setError('不支持的任务状态');
            return false;
        }

        Db::startTrans();

        // 重置 taskId
        $newTaskId     = generate_unique_task_id();
        $task->task_id = $newTaskId;

        // 重置状态为重试中
        $task->status = 4;
        $task->remark = '';

        // 更新任务
        $newTask = SoraVideoTask::update($task, ['id' => $task->id]);
        if (!$newTask) {
            Db::rollback();
            self::setError('重试时更新任务失败');
            return false;
        }

        $scene = $task->model_version == 2 ? self::SORA_PRO_VIDEO_CREATE : self::SORA_VIDEO_CREATE;

        // 重试任务
        $request = [
            'test_sora'    => 1,
            'prompt'       => $task->msg,
            'aspect_ratio' => $task->width . ':' . $task->height,
            'duration'     => $task->duration,
            'model'        => $task->model_version,
        ];

        // 素材图片不为空
        if (!empty($task->extra['image_urls'])) {
            // 生成的视频选择素材图片，按顺序只可选择一张
            if (count($task->extra['image_urls']) == 1) {
                $key = 0;
            } else {
                if ($task->id > count($task->extra['image_urls'])) {
                    $key = $task->id % count($task->extra['image_urls']);
                } else {
                    $key = $task->id;
                }
            }
            $request['image_urls'][] = $task->extra['image_urls'][$key];
        }

        $result = self::requestUrl($request, $scene, $task->user_id, $newTaskId);
        if (!empty($result) && isset($result['code']) && $result['code'] == 10000) {
            self::$returnData = $result;
        } else {
            self::setError('生成失败');
            return false;
        }

        Db::commit();

        return true;
    }

    public static function status($params)
    {
        $taskId = $params['task_id'] ?? '';
        if (!$taskId) {
            message('参数错误');
        }

        $scene = self::SORA_VIDEO_STATUS;

        if (!empty($result) && isset($result['code']) && $result['code'] == 10000) {
            self::$returnData = $result;
        } else {
            self::setError('生成失败');
            return false;
        }
        return true;
    }

    public static function copywriting(array $params)
    {
        $keywords = CopyGuard::appendToKeywords((string)($params['keywords'] ?? ''));
        $message = '创作一段适合SORA生成视频的文案，你只需要回答生成的文案内容，视频描述如下：' . $keywords;
        $number  = $params['number'] ?? 1;
        if (empty($keywords) || empty($number)) {
            message('参数错误');
        }

        $taskId  = generate_unique_task_id();
        $request = [
            'keywords' => $message,
            'number'   => $number,
        ];
        $scene   = self::SORA_COPYWRITING_CREATE;

        $result = self::requestUrl($request, $scene, self::$uid, $taskId);
        Log::channel('sora')->write('扣费请求返回' . json_encode($result));
        if (!empty($result) && isset($result['data']['message'])) {
            self::$returnData = ['message' => CopyGuard::sanitizeText((string)$result['data']['message'])];
            return true;
        }
        Log::channel('sora')->write('生成文案失败' . json_encode($result));
        self::setError('生成文案失败');
        return false;
    }

    private static function requestUrl(array $request, string $scene, int $userId, string $taskId)
    {

        try {
            $response = \app\common\service\ToolsService::sora();
            [$tokenScene, $tokenCode] = match ($scene) {
                self::SORA_COPYWRITING_CREATE => ['sora_copywriting_create', AccountLogEnum::TOKENS_DEC_SORA_COPYWRITING],
                self::SORA_VIDEO_CREATE       => ['sora_video_create', AccountLogEnum::TOKENS_DEC_SORA_VIDEO],
                self::SORA_PRO_VIDEO_CREATE   => ['sora_pro_video_create', AccountLogEnum::TOKENS_DEC_SORA_PRO_VIDEO],
                self::SEEDANCE2_480P_IMAGE2VIDEO_CREATE   => ['seedance2_480p_image2video_create', AccountLogEnum::TOKENS_DEC_SEEDANCE_IMAGE2VIDEO_480P],
                self::SEEDANCE2_480P_VIDEO2VIDEO_CREATE   => ['seedance2_480p_video2video_create', AccountLogEnum::TOKENS_DEC_SEEDANCE_VIDEO2VIDEO_480P],
                self::SEEDANCE2_720P_IMAGE2VIDEO_CREATE   => ['seedance2_720p_image2video_create', AccountLogEnum::TOKENS_DEC_SEEDANCE_IMAGE2VIDEO_720P],
                self::SEEDANCE2_720P_VIDEO2VIDEO_CREATE   => ['seedance2_720p_video2video_create', AccountLogEnum::TOKENS_DEC_SEEDANCE_VIDEO2VIDEO_720P],
            };
            $duration           = $request['duration'] ?? 4;
            $unit               = TokenLogService::checkToken($userId, $tokenScene, $duration);
            $request['task_id'] = $taskId;
            $request['user_id'] = $userId;
            $request['now']     = time();

            switch ($scene) {
                case self::SORA_COPYWRITING_CREATE:
                    $response = $response->text($request);
                    break;
                case self::SORA_VIDEO_CREATE:
                    $response = $response->create($request);
                    break;
                case self::SORA_PRO_VIDEO_CREATE:
                    $response = $response->proCreate($request);
                    break;
                case self::SEEDANCE2_480P_IMAGE2VIDEO_CREATE:
                case self::SEEDANCE2_480P_VIDEO2VIDEO_CREATE:
                case self::SEEDANCE2_720P_IMAGE2VIDEO_CREATE:
                case self::SEEDANCE2_720P_VIDEO2VIDEO_CREATE:
                    $response = $response->seedanceCreate($request);
                    break;
                default:
            }
            Log::channel('sora')->write('扣费请求返回' . json_encode($response));
            //成功响应，需要扣费
            if (isset($response['code']) && $response['code'] == 10000) {
                if ($tokenScene == self::SORA_PRO_VIDEO_CREATE){
                    $points = $unit;
                }else{
                    $points = $unit * $request['duration'];
                }

                Log::channel('sora')->write('扣费数量' . $points);
                if ($points > 0) {
                    $extra = [];
                    switch ($scene) {
                        case self::SORA_COPYWRITING_CREATE:
                            $extra = ['扣费项目' => '一句话生成视频AI优化文案', '算力单价' => $unit, '实际消耗算力' => $points];
                            break;
                        case self::SORA_VIDEO_CREATE:
                            $extra = ['扣费项目' => '一句话生成视频', '算力单价' => $unit, '实际消耗算力' => $points];
                            break;
                        case self::SORA_PRO_VIDEO_CREATE:
                            $extra = ['扣费项目' => '一句话生成视频(pro)', '算力单价' => $unit, '实际消耗算力' => $points];
                            break;
                        case self::SEEDANCE2_480P_IMAGE2VIDEO_CREATE:
                            $extra = ['扣费项目' => '一句话生成视频(seedance2.5，不含参考视频480p)', '算力单价' => $unit, '实际消耗算力' => $points];
                            break;
                        case self::SEEDANCE2_480P_VIDEO2VIDEO_CREATE:
                            $extra = ['扣费项目' => '一句话生成视频(seedance2.5，含参考视频480p)', '算力单价' => $unit, '实际消耗算力' => $points];
                            break;
                        case self::SEEDANCE2_720P_IMAGE2VIDEO_CREATE:
                            $extra = ['扣费项目' => '一句话生成视频(seedance2.5，不含参考视频720p)', '算力单价' => $unit, '实际消耗算力' => $points];
                            break;
                        case self::SEEDANCE2_720P_VIDEO2VIDEO_CREATE:
                            $extra = ['扣费项目' => '一句话生成视频(seedance2.5，含参考视频720p)', '算力单价' => $unit, '实际消耗算力' => $points];
                            break;
                        default:
                    }

                    //token扣除
                    User::userTokensChange($userId, $points);
                    //记录日志
                    AccountLogLogic::recordUserTokensLog(true, $userId, $tokenCode, $points, $taskId, $extra);
                }
                return $response ?? [];
            }
            return $response;
        } catch (\Exception $e) {
            throw new \Exception($e->getMessage());
        }
    }

    public static function updateName(array $params): bool
    {
        try {
            $find = SoraVideoSetting::where('id', $params['id'])->where('user_id', self::$uid)->findOrEmpty();

            if ($find->isEmpty()) {
                self::setError('视频设置不存在');
                return false;
            }
            $find->name        = $params['name'];
            $find->update_time = time();
            $find->save();
            self::$returnData = $find->refresh()->toArray();
            return true;
        } catch (\Throwable $th) {
            self::setError($th->getMessage());
            return false;
        }
    }

    /**
     * 获取sora视频设置详情
     * @param int $id
     * @return bool
     */
    public static function detail(int $id): bool
    {
        try {
            $setting = SoraVideoSetting::where('id', $id)
                                       ->where('user_id', self::$uid)
                                       ->find();

            if (!$setting) {
                self::setError('视频设置不存在');
                return false;
            }

            $settingData = $setting->toArray();

            // 处理JSON字段
            $jsonFields = ['anchor', 'voice', 'copywriting', 'character_design', 'material', 'clip', 'music', 'extra'];
            foreach ($jsonFields as $field) {
                if (!empty($settingData[$field])) {
                    $settingData[$field] = json_decode($settingData[$field], true);
                } else {
                    $settingData[$field] = [];
                }
            }

            self::$returnData = $settingData;
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * 删除sora视频设置
     * @param int $id
     * @return bool
     */
    public static function delete($id): bool
    {
        try {
            if (is_string($id)) {
                SoraVideoSetting::destroy(['id' => $id]);
            } else {
                SoraVideoSetting::whereIn('id', $id)->select()->delete();
            }
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function checkStatus()
    {
        $settings = SoraVideoSetting::where('status', 'in', [2, 5])->where('create_time', '<=', strtotime('-40 minutes'))->select()->toArray();
        foreach ($settings as $setting) {
            $num = $setting['success_num'] + $setting['error_num'];
            if ($setting['video_count'] == $num) {
                $send = false;
                if ($setting['error_num'] > 0 && $setting['error_num'] < $num) {
                    SoraVideoSetting::where('id', $setting['id'])->update(['status' => 5]);
                } else if ($setting['error_num'] > 0 && $setting['error_num'] == $num) {
                    SoraVideoSetting::where('id', $setting['id'])->update(['status' => 4]);
                    $send   = true;
                    $status = '生成失败';
                } else {
                    SoraVideoSetting::where('id', $setting['id'])->update(['status' => 3]);
                    $send   = true;
                    $status = '生成成功';
                }
                //发送小程序消息通知
                if ($send) {
                    $old = NoticeRecord::where('title', 'like', '%' . $setting['name'] . '%')->findOrEmpty();
                    //回调时已通知，避免重复通知
                    if (!$old->isEmpty()) {
                        continue;
                    }
                    $mnpMessage = [
                        'openid'   => UserAuth::mnpOpenid((int)$setting['user_id']),
                        'scene_id' => 402,
                        'name'     => $setting['name'],
                        'time'     => date('Y-m-d H:i:s', time()),
                        'status'   => $status
                    ];
                    WechatLogic::sendMnpMessage($mnpMessage);
                }
            }
        }
        return true;
    }
}
