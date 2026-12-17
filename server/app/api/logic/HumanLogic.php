<?php

namespace app\api\logic;

use app\api\logic\service\TokenLogService;
use app\api\logic\shanjian\ShanjianAnchorLogic;
use app\api\logic\shanjian\ShanjianVideoSettingLogic;
use app\api\logic\shanjian\ShanjianVideoTaskLogic;
use app\common\enum\user\AccountLogEnum;
use app\common\logic\AccountLogLogic;
use app\common\model\aiPersona\AiPersonaDigitalAvatar;
use app\common\model\aiPersona\AiPersonaDigitalVoice;
use app\common\model\digitalHuman\DigitalHumanAnchor;
use app\common\model\human\HumanAnchor;
use app\common\model\human\HumanAudio;
use app\common\model\human\HumanTask;
use app\common\model\human\HumanVideoTask;
use app\common\model\human\HumanVoice;
use app\common\model\ModelConfig;
use app\common\model\user\User;
use app\common\model\user\UserTokensLog;
use app\common\service\ConfigService;
use app\common\service\CopyGuard;
use app\common\service\digitalHuman\ChanjingAnchorVideoValidator;
use app\common\service\digitalHuman\PublicAnchorBindService;
use app\common\service\FileService;
use app\common\service\UserDisplaySanitizer;
use think\db\exception\DataNotFoundException;
use think\db\exception\DbException;
use think\db\exception\ModelNotFoundException;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

class HumanLogic extends ApiLogic
{

    const AVATAR_TRAINING = 'avatarTraining'; //形象训练
    const VOICE_TRAINING = 'voiceTraining'; //音色训练
    const AUDIO_TRAINING = 'audioTraining'; //文字转音频
    const VIDEO_TRAINING = 'videoTraining'; //视频训练
    const COPYWRITING_CREATE = 'copywritingCreate'; //文案创作
    const HUMAN_COPYWRITING = 'humanCopywriting';
    const AVATAR_TRAINING_PRO = 'avatarTrainingPro'; //形象训练
    const VOICE_TRAINING_PRO = 'voiceTrainingPro'; //音色训练
    const AUDIO_TRAINING_PRO = 'audioTrainingPro'; //文字转音频
    const VIDEO_TRAINING_PRO = 'videoTrainingPro'; //视频训练

    const AVATAR_TRAINING_YM = 'avatarTrainingYm'; //形象训练
    const VOICE_TRAINING_YM = 'voiceTrainingYm'; //音色训练
    const AUDIO_TRAINING_YM = 'audioTrainingYm'; //文字转音频
    const VIDEO_TRAINING_YM = 'videoTrainingYm'; //视频训练


    const AVATAR_TRAINING_YMT = 'avatarTrainingYmt'; //形象训练
    const VOICE_TRAINING_YMT = 'voiceTrainingYmt'; //音色训练
    const AUDIO_TRAINING_YMT = 'audioTrainingYmt'; //文字转音频
    const VIDEO_TRAINING_YMT = 'videoTrainingYmt'; //视频训练

    const AVATAR_TRAINING_CHANJING = 'avatarTrainingChanjing'; //形象训练
    const VOICE_TRAINING_CHANJING = 'voiceTrainingChanjing'; //音色训练
    const AUDIO_TRAINING_CHANJING = 'audioTrainingChanjing'; //文字转音频
    const VIDEO_TRAINING_CHANJING = 'videoTrainingChanjing'; //视频训练

    private static function chanjingErrorMessage(array $data, string $fallback): string
    {
        foreach (['err_msg', 'err_reason', 'msg', 'message'] as $key) {
            $message = $data[$key] ?? '';
            if (is_string($message) && trim($message) !== '') {
                return trim($message);
            }
        }
        return $fallback;
    }

    /**
     * 回调落库的终态 CAS：只在该行仍是 status=0（生成中）时写入
     *
     * 四个 update* 回调都是「按 status=0 取行 → 下载文件 → save」，中间可能隔几十秒到几分钟，
     * 这期间 setTimeoutTask() 可能已把同一行收口成失败并退费；这时再无条件 save 会把终态
     * 翻回成功，用户既拿到结果又拿到退款。抢不到就丢弃本次写入，退费幂等由 refundTaskOnce 保证。
     *
     * @param \think\Model $item 由 where('status', 0) 取出的模型实例
     * @return bool 是否真的写入
     */
    private static function saveIfPending($item): bool
    {
        $changed = $item->getChangedData();
        if (!$changed) {
            return true;
        }
        $changed['update_time'] = time();
        $modelClass = get_class($item);
        $affected = $modelClass::where('id', $item->id)->where('status', 0)->update($changed);
        if (!$affected) {
            Log::channel('human')->warning('回调落库被跳过：行已不是生成中, ' . get_class($item) . ' id=' . $item->id);
            return false;
        }
        return true;
    }

    /**
     * 更新形象
     * @param array $data
     * @param string $modelVersion
     * @return bool
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public static function updateAnchor(array $data, string $modelVersion): bool
    {
        $model = HumanAnchor::where('model_version', $modelVersion)->where('status', 0);

        if (in_array($modelVersion,[1,7])) {

            $model = $model->where('anchor_id', $data['id']);
        }elseif ($modelVersion == 2) {
            // 目前是同步的  没有回调

            return true;
        } else {

            return false;
        }

        $model->select()
            ->each(function ($item) use ($data) {
                // 公共数字人形象：必须与子任务同属一个用户
                $digitalHuman = null;
                $task_ids = [];
                if (!empty($item->dh_id)) {
                    $digitalHuman = PublicAnchorBindService::ownedPublic((int)$item->dh_id, (int)$item->user_id);
                    if (empty($digitalHuman)) {
                        PublicAnchorBindService::logSkipUnowned((int)$item->dh_id, (int)$item->user_id, 'HumanLogic::updateAnchor');
                    } else {
                        $task_ids = json_decode((string)$digitalHuman->task_ids, true) ?: [];
                    }
                }

                if ($item->model_version === 1) { //标准版

                    if (in_array($data['current_status'], ['completed', 'failed'])) {

                        $item->status = ($data['current_status'] == 'completed') ? 1 : 2;
                        if (!empty($digitalHuman)){
                            $task_ids['weiju']['status'] = 1;
                            $digitalHuman->task_ids = json_encode($task_ids);
                            $digitalHuman->status = 1;
                        }

                        // TODO 失败退费
                        if ($item->status == 2) {
                            if (!empty($digitalHuman)){
                                $task_ids['weiju']['status'] = 2;
                                $digitalHuman->task_ids = json_encode($task_ids);
                                $digitalHuman->status = 3;
                            }
                            self::refundTokens($item->user_id, $item->anchor_id, $item->task_id, 'human_anchor');
                        }
                    } else {
                        $item->status = 0;
                    }
                } elseif ($item->model_version === 2) {

                }elseif ($item->model_version === 7) {

                    if (in_array($data['status'], [2, 4, 5])) {
                        $item->status = ($data['status'] == 2) ? 1 : 2;
                        // TODO 失败退费
                        if ($item->status == 2) {
                            if (!empty($digitalHuman)){
                                $task_ids['chanjing']['status'] = 2;
                                $digitalHuman->task_ids = json_encode($task_ids);
                                $digitalHuman->status = 3;
                                $digitalHuman->remark = $data['err_reason'] ?? '';
                                $digitalHuman->save();
                            }
                            self::refundTokens($item->user_id, $item->anchor_id, $item->task_id, 'human_anchor_chanjing');
                        }else{
                            if (!empty($digitalHuman) && (int)$digitalHuman->status === 4){
                                    $shanjianAuth = ConfigService::get('digital_human', 'shanjian_auth', '数字人');
                                    $shanjianAuth = UserDisplaySanitizer::digitalHumanAuthName($shanjianAuth);
                                    $sqmsg = "我授权" . $shanjianAuth . "使用视频中的肖像、声音，为我生成定制数字人及声音，并在本人账号中创作使用。";
                                    $adddata = [
                                        'user_id' => $digitalHuman->user_id,
                                        'name' => $digitalHuman->name . 'ai授权视频',
                                        'pic' => $digitalHuman->image,
                                        'gender' => $item->gender ?? 'male',
                                        'width' => $item->width,
                                        'height' => $item->height,
                                        'audio_type' => 1,
                                        'anchor_id' => $data['id'],
                                        'anchor_name' => $digitalHuman->name,
                                        'voice_id' => "",
                                        'voice_name' => $digitalHuman->name . '音色',
                                        'msg' => $sqmsg,
                                        'task_id' => $item->task_id,
                                        'model_version' => 7,
                                        'upload_video_url' => $digitalHuman->result_url,
                                        'upload_audio_url' => "",
                                        'music_url' => "",
                                        'music_type' => 1,
                                        'automatic_clip' => 0,
                                        'clip_type' => 1,
                                        'is_ai' => 1,
                                    ];
                                    HumanVideoTask::create($adddata);
                                    $task_ids['chanjing']['status'] = 1;
                                    $task_ids['chanjing']['task_id'] = $item->task_id;
                                    $digitalHuman->task_ids = json_encode($task_ids);
                                    $digitalHuman->save();
                            }else{
                                $voice_id = HumanVideoTask::where('task_id', $item->task_id)->value('voice_id') ?? '';
                                if (isset($data['audio_man_id']) && $data['audio_man_id'] != '' && $voice_id == '') {
                                    $addData = [
                                        'user_id'       => $item->user_id,
                                        'status'        => 1,
                                        'voice_id'      => $data['audio_man_id'],
                                        'name'          => $data['name'],
                                        'gender'        => $item->gender,
                                        'model_version' => 7,
                                        'task_id'       => $item->task_id,
                                        'voice_urls'    => $item->url
                                    ];
                                    HumanVoice::create($addData);
                                    HumanVideoTask::where('task_id', $item->task_id)->update([
                                        'voice_id' => $data['audio_man_id']
                                    ]);
                                }
                            }

                            $item->width = $data['width'] ?? '';
                            $item->height = $data['height'] ?? '';
                        }
                    } else {
                        $item->status = 0;
                    }
                    $item->remark = $data['err_reason'] ?? '';
                }
                self::saveIfPending($item);
            });

        return true;
    }

    /**
     * 更新音色
     * @param array $data
     * @param string $modelVersion
     * @return bool
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public static function updateVoice(array $data, string $modelVersion): bool
    {

        //查询形象
        $model = HumanVoice::where('model_version', $modelVersion)->where('status', 0);
        if (in_array($modelVersion,[1,7])) {
            $model = $model->where('voice_id', $data['id']);
        } elseif ($modelVersion == 2) {
            // 目前是同步的  没有回调
            return true;
        } else {

            return false;
        }

        $model->select()
            ->each(function ($item) use ($data) {
                if ($item->model_version === 1) { //标准版
                    if (in_array($data['current_status'], ['completed', 'failed'])) {
                        $item->status = ($data['current_status'] == 'completed') ? 1 : 2;

                        // TODO 失败退费
                        if ($item->status == 2) {
                            self::refundTokens($item->user_id, $item->anchor_id, $item->task_id, 'human_anchor');
                        }

                    } else {
                        $item->status = 0;
                    }
                }
                if ($item->model_version === 7) {

                    $errorMessage = self::chanjingErrorMessage($data, 'ai生成授权视频音色克隆失败');

                    if (in_array($data['status'], [2, 3, 4])) {
                        $item->status = ($data['status'] == 2) ? 1 : 2;
                        // TODO 失败退费
                        if ($item->status == 2) {
                           $dh_id  = HumanAnchor::where('model_version', 7)->where('task_id', $item->task_id)->where('user_id', $item->user_id)->value('dh_id');
                           if (!empty($dh_id) && PublicAnchorBindService::ownedPublic((int)$dh_id, (int)$item->user_id)){
                               $squpdate= [
                                   'status' => 3,
                                   'remark'=> $errorMessage
                               ];
                               DigitalHumanAnchor::where('id', $dh_id)->update($squpdate);
                           } else if (!empty($dh_id)) {
                               PublicAnchorBindService::logSkipUnowned((int)$dh_id, (int)$item->user_id, 'HumanLogic::updateVoice');
                           }
                            self::refundTokens($item->user_id, $item->voice_id, $item->task_id, 'human_voice_chanjing');

                        }


                    } else {
                        $item->status = 0;
                    }
                    $item->remark       = $item->status == 2 ? $errorMessage : ($data['err_msg'] ?? '');
                }
                self::saveIfPending($item);
            });

        return true;
    }

    /**
     * 更新音频
     * @param array $data
     * @param string $modelVersion
     * @return bool
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public static function updateAudio(array $data, string $modelVersion): bool
    {

        //查询形象
        $model = HumanAudio::where('model_version', $modelVersion)->where('status', 0);
        if (in_array($modelVersion,[1,7])) {
            $model = $model->where('audio_id', $data['id']);
        } elseif ($modelVersion == 2) {
            // 目前是同步的  没有回调
            return true;
        } else {

            return false;
        }

        $model->select()
            ->each(function ($item) use ($data) {

                if ($item->model_version === 1) { //标准版

                    $item->status = ($data['url'] != "") ? 1 : 2;
                    $item->url = FileService::downloadFileBySource($data['url'], 'audio');

                    // TODO 失败退费
                    if ($item->status == 2) {
                        self::refundTokens($item->user_id, $item->audio_id, $item->task_id, 'human_audio');
                    }

                    // 更新视频
                    HumanVideoTask::where('task_id', $item->task_id)->update([
                        'audio_url' => FileService::setFileUrl($item->url)
                    ]);
                }

                if ($item->model_version === 7) { //标准版
                    $audio_url = $data['full']['url'] ?? '';
                    if ($audio_url != '' && $data['status'] == 9) {
                        $item->url = FileService::downloadFileBySource($audio_url, 'audio');
                        $item->status = 1;
                    }
                    if ($audio_url == '' && $data['status'] == 9) {
                        $item->status = 2;
                    }

                    // TODO 失败退费
                    if ($item->status == 2) {
                        $item->remark = $data['err_reason'] ?? '';
                        self::refundTokens($item->user_id, $item->audio_id, $item->task_id, 'human_audio_chanjing');
                    }

                    if ($audio_url != ''){
                        // 更新视频
                        HumanVideoTask::where('task_id', $item->task_id)->update([
                            'audio_url' => FileService::setFileUrl($item->url)
                        ]);
                    }

                }
                self::saveIfPending($item);
            });

        return true;
    }

    /**
     * 更新视频
     * @param array $data
     * @param string $modelVersion
     * @return bool
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     */
    public static function updateVideo(array $data, string $modelVersion): bool
    {

        //查询形象
        $model = HumanVideoTask::where('model_version', $modelVersion)->where('status', 0);
        if (in_array($modelVersion,[1,7])) {
            $model = $model->where('result_id', $data['id']);
        }elseif (in_array($modelVersion,[4,6])) {
            $model = $model->where('result_id', $data['job_id']);
        }elseif ($modelVersion == 2) {
            return true;
        } else {

            return false;
        }
        $model->select()
            ->each(function ($item) use ($data) {
                $notice = false;
                $statusmsg = '合成成功';
                if ($item->model_version === 1) { //标准版

                    if (in_array($data['current_status'], ['success', 'fail'])) {
                        $notice = true;
                        $item->status = ($data['current_status'] == 'success') ? 1 : 2;
                        if ($item->status == 2) {
                            self::refundTokens($item->user_id, $item->result_id, $item->task_id, 'human_video');
                            $statusmsg = '合成失败';
                        }


                    } else {
                        $item->status = 0;
                    }
                    $item->result_url   = FileService::downloadFileBySource($data['result'], 'video');
                    $item->remark       = $data['msg'] ?? '';
                }
                if (in_array($item->model_version,[4,6])) { //高级版
                    //这里对应 status=3 或 status=4） 3成功 4失败
                    if (in_array($data['status'], [3,4])) {
                        $notice = true;
                        $item->status = ($data['status'] == 3) ? 1 : 2;
                        $scene = $item->model_version == 4 ? "human_video_ym" : "human_video_ymt";

                        if($item->status == 2){
                            self::refundTokens($item->user_id, $item->result_id, $item->task_id, $scene);
                            $statusmsg = '合成失败';
                        }

                    } else {
                        $item->status = 0;
                    }
                    $item->result_url   =  FileService::downloadFileBySource($data['video_Url'], 'video');
                    $item->remark       = $data['msg'] ?? '';
                }
                if ((int)$item->model_version === 7) { //蝉镜
                    $status = (int)$data['status'];
                    $errorMessage = self::chanjingErrorMessage($data, 'ai生成授权视频视频合成失败');
                    if ($status != 10) {
                        $item->status = ($data['status'] == 30) ? 1 : 2;
                        $notice = true;
                        if ($item->status == 2) {
                            $dh_id  = HumanAnchor::where('model_version', 7)->where('task_id', $item->task_id)->where('user_id', $item->user_id)->value('dh_id');
                            if (!empty($dh_id) && PublicAnchorBindService::ownedPublic((int)$dh_id, (int)$item->user_id)){
                                $squpdate= [
                                    'status' => 3,
                                    'remark'=> $errorMessage
                                ];
                                DigitalHumanAnchor::where('id', $dh_id)->update($squpdate);
                            } else if (!empty($dh_id)) {
                                PublicAnchorBindService::logSkipUnowned((int)$dh_id, (int)$item->user_id, 'HumanLogic::updateVideo.fail');
                            }
                            self::refundTokens($item->user_id, $item->result_id, $item->task_id, 'human_video_chanjing');
                            $statusmsg = '合成失败';
                        }

                    } else {
                        $item->status = 0;
                    }

                    if ($status == 30){
                        if (!empty($data['video_url'])) {
                            $item->result_url = FileService::downloadFileBySource((string)$data['video_url'], 'video');
                        }
                        // 音频驱动回调常不带 audio_urls；缺省时保留创建时已有 audio_url，避免中断落库与 type5 桥接回写
                        $audioRemote = '';
                        if (!empty($data['audio_urls']) && is_array($data['audio_urls'])) {
                            $audioRemote = trim((string)($data['audio_urls'][0] ?? ''));
                        }
                        if ($audioRemote !== '') {
                            $item->audio_url = FileService::downloadFileBySource($audioRemote, 'audio');
                        }
                        $item->duration   = $data['duration'] ?? 0;
                        $user = User::find( $item->user_id);
                        $unit = ModelConfig::where('scene', 'human_video_chanjing')->value('score', 0);
                        $duration = $data['duration'] ?? 1;
                        $points = round($duration * $unit,2);
                        $newpoints = UserTokensLog::where('user_id', $item->user_id)->where('change_type', AccountLogEnum::TOKENS_DEC_HUMAN_VIDEO_CHANJING)->where('task_id',  $item->task_id )->value('change_amount') ?? 0;

                        $sl = round($newpoints - $points, 2);
                        if ($sl > 0) {
                            // 结余退费必须走企业钱包(勿直接改 user.tokens,否则团队模式剩余不涨)
                            $kf = '克隆数字人视频预扣费超额扣费退费：'.$sl.'算力';
                            $logTeamId = \app\common\service\TeamBillingService::refundByOriginalLog(
                                (int)$user->id,
                                $sl,
                                AccountLogEnum::TOKENS_DEC_HUMAN_VIDEO_CHANJING,
                                (string)$item->task_id
                            );
                            AccountLogLogic::add(
                                $user->id,
                                AccountLogEnum::TOKENS_INC_HUMAN,
                                AccountLogEnum::INC,
                                $sl,
                                1,
                                (string)$item->task_id,
                                $kf,
                                [],
                                $logTeamId
                            );
                        } else {
                            $sl = round($points - $newpoints, 2);
                            $kf = '克隆数字人视频预扣费补足费用补扣：'.$sl.'算力';
                            // 补扣主体按预扣那一次的空间(用户切换空间后仍算原空间)
                            $logTeamId = \app\common\service\TeamBillingService::deductByOriginalLog(
                                (int)$user->id,
                                $sl,
                                AccountLogEnum::TOKENS_DEC_HUMAN_VIDEO_CHANJING,
                                (string)$item->task_id
                            );
                            AccountLogLogic::add(
                                $user->id,
                                AccountLogEnum::TOKENS_DEC_HUMAN_EXT,
                                AccountLogEnum::DEC,
                                $sl,
                                1,
                                (string)$item->task_id,
                                $kf,
                                [],
                                $logTeamId
                            );
                        }

                        $dh_id  = HumanAnchor::where('model_version', 7)->where('task_id', $item->task_id)->where('user_id', $item->user_id)->value('dh_id');
                        $digitalHumanAnchor = !empty($dh_id)
                            ? PublicAnchorBindService::ownedPublic((int)$dh_id, (int)$item->user_id)
                            : null;
                        if (!empty($digitalHumanAnchor)){
                            $squpdate= [
                                'authorized_url' => $item->result_url,
                                'authorized_pic'=> $item->pic
                            ];
                            DigitalHumanAnchor::where('id', $digitalHumanAnchor->id)->update($squpdate);
                            $shanjianData = [
                                'user_id'        => $item->user_id,
                                'dh_id'          => $digitalHumanAnchor->id,
                                'name'           => $item->name,
                                'anchor_url'     => $item->upload_video_url,
                                'pic'            => $item->pic,
                                'authorized_url' => $item->result_url,
                                'authorized_pic' =>  $item->pic,
                            ];
                            $addOk = ShanjianAnchorLogic::add($shanjianData);
                            Log::channel('digital')->write('ai授权视频,闪剪视频头像克隆：' . json_encode($shanjianData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                            if ($addOk) {
                                PublicAnchorBindService::markPartialAfterShanjianSubmit((int)$digitalHumanAnchor->id, (int)$item->user_id);
                            }
                            // 一克三：AI 授权视频就绪后随极速克隆一起提交专业克隆
                            if ((int)($digitalHumanAnchor['clone_mode'] ?? 2) === 3) {
                                try {
                                    $shanjianData['resolution'] = DigitalHumanLogic::resolveShanjianResolution($digitalHumanAnchor['width'] ?? 0, $digitalHumanAnchor['height'] ?? 0);
                                    ShanjianAnchorLogic::addPro($shanjianData);
                                    Log::channel('digital')->write('ai授权视频,闪剪专业形象克隆：' . json_encode($shanjianData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                                } catch (\Exception $e) {
                                    // 回调链路中隔离异常（如算力不足），避免第三方重推回调导致极速克隆重复提交
                                    Log::channel('digital')->write('ai授权视频,闪剪专业形象克隆提交失败: dh_id=' . $digitalHumanAnchor->id . ' err=' . $e->getMessage());
                                }
                            }
                        } else if (!empty($dh_id)) {
                            PublicAnchorBindService::logSkipUnowned((int)$dh_id, (int)$item->user_id, 'HumanLogic::updateVideo.success');
                        }
                    }
                    $item->remark = $item->status == 2 ? $errorMessage : ($data['msg'] ?? '');
                }

                // type5 蝉镜桥接：成功/失败回写闪剪 type5，成功且开智剪则派生闪剪包装
                $isType5ChanjingBridge = false;
                if ((int)$item->model_version === 7) {
                    try {
                        $isType5ChanjingBridge = ShanjianVideoTaskLogic::syncType5BridgeFromChanjing($item);
                    } catch (\Throwable $e) {
                        Log::channel('shanjiannotice')->write('蝉镜桥接回写失败 task_id=' . $item->task_id . ' err=' . $e->getMessage());
                    }
                }

                // type5 桥接任务走闪剪包装，跳过旧 Sv()->clip
                if ($item->status == 1 && $item->automatic_clip == 1 && $item->clip_status == 1 && !$isType5ChanjingBridge) {
                    $unit = TokenLogService::checkToken($item->user_id, 'video_clip');
                    $result_url = FileService::getFileUrl($item->result_url);
                    $params = [
                        'video_id' => $item->id,
                        'task_id' => $item->task_id,
                        'clip_type' => $item->clip_type,
                        'music_url' => $item->music_url,
                        'music_type' => $item->music_type,
                        'result_url' => $result_url,
                        'msg' => $item->msg,
                        'type' => 1,
                    ];

                    $response = \app\common\service\ToolsService::Sv()->clip($params);
                    if (isset($response['code']) && $response['code'] == 10000) {

                        $points = $unit;

                        if ($points > 0) {
                            $extra = [];
                            //token扣除
                            User::userTokensChange($item->user_id, $points);

                            //记录日志
                            AccountLogLogic::recordUserTokensLog(true, $item->user_id, AccountLogEnum::TOKENS_DEC_VIDEO_CLIP, $points,  $item->task_id, $extra);
                        }
                        $item->clip_status = 2;
                    }

                }

                if ($notice){
                    ApiLogic::sendNotice([
                        'userId' => $item->user_id,
                        'content' => $item->name,
                        'status' => $statusmsg
                    ], 402);
                }
                self::saveIfPending($item);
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
    public static function refundTokens(int $userId, string $id, string $taskId, string $type): bool
    {

        try {

            [$typeIndex, $typeID] = match ($type) {
                'human_anchor' => [1, AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR],
                'human_voice' => [2, AccountLogEnum::TOKENS_DEC_HUMAN_VOICE],
                'human_audio' => [3, AccountLogEnum::TOKENS_DEC_HUMAN_AUDIO],
                'human_video' => [4, AccountLogEnum::TOKENS_DEC_HUMAN_VIDEO],
                'human_anchor_pro' => [1, AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_PRO],
                'human_voice_pro' => [2, AccountLogEnum::TOKENS_DEC_HUMAN_VOICE_PRO],
                'human_audio_pro' => [3, AccountLogEnum::TOKENS_DEC_HUMAN_AUDIO_PRO],
                'human_video_pro' => [4, AccountLogEnum::TOKENS_DEC_HUMAN_VIDEO_PRO],
                'human_anchor_ym' => [1, AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_YM],
                'human_voice_ym' => [2, AccountLogEnum::TOKENS_DEC_HUMAN_VOICE_YM],
                'human_audio_ym' => [3, AccountLogEnum::TOKENS_DEC_HUMAN_AUDIO_YM],
                'human_video_ym' => [4, AccountLogEnum::TOKENS_DEC_HUMAN_VIDEO_YM],
                'human_anchor_ymt' => [1, AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_YMT],
                'human_voice_ymt' => [2, AccountLogEnum::TOKENS_DEC_HUMAN_VOICE_YMT],
                'human_audio_ymt' => [3, AccountLogEnum::TOKENS_DEC_HUMAN_AUDIO_YMT],
                'human_video_ymt' => [4, AccountLogEnum::TOKENS_DEC_HUMAN_VIDEO_YMT],
                'human_anchor_chanjing' => [1, AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_CHANJING],
                'human_voice_chanjing' => [2, AccountLogEnum::TOKENS_DEC_HUMAN_VOICE_CHANJING],
                'human_audio_chanjing' => [3, AccountLogEnum::TOKENS_DEC_HUMAN_AUDIO_CHANJING],
                'human_video_chanjing' => [4, AccountLogEnum::TOKENS_DEC_HUMAN_VIDEO_CHANJING],
            };
            // 请求查询接口
            $requestParams = [
                'id' => $id,
                'task_id' => $taskId,
                'type' => $typeIndex
            ];

            if (strpos($type, '_ymt') !== false) {
                $response = \app\common\service\ToolsService::Human()->detailYmt($requestParams);
            }elseif (strpos($type, '_ym') !== false) {
                $response = \app\common\service\ToolsService::Human()->detailYm($requestParams);
            }elseif (strpos($type, '_pro') !== false) {
                $response = \app\common\service\ToolsService::Human()->detailPro($requestParams);
            }elseif (strpos($type, '_chanjing') !== false) {
                $response = \app\common\service\ToolsService::Human()->detailChanjing($requestParams);
            } else {
                $response = \app\common\service\ToolsService::Human()->detail($requestParams);
            }
            if(isset($response['data']['task_status']) && $response['data']['task_status'] == 1) {
                return true;
            }
            AccountLogLogic::refundTaskOnce((int)$userId, (int)$typeID, (string)$taskId);

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }


    /**
     * @desc 视频生成任务
     * @param $request
     * @return bool
     * @date 2024/9/30 17:55
     * @throws \GuzzleHttp\Exception\GuzzleException
     * @author dagouzi
     */
    public static function videoTask($request)
    {
        try {
            $anchor_id = $request['anchor_id'] ?? '';
            $anchor_name = $request['anchor_name'] ?? '';
            $name = trim((string)($request['name'] ?? ''));
            // 未填视频名称时给默认名（前端清空输入框会传空串）
            if ($name === '') {
                $name = '数字人口播' . date('mdHi');
            }
            $gender = $request['gender'] ?? 'male';
            $pic = $request['pic'] ?? '';
            $video_url = $request['video_url'] ?? '';
            $msg = $request['msg'] ?? '';
            $audio_url = $request['audio_url'] ?? '';
            $model_version = $request['model_version'] ?? '';
            $voice_id = $request['voice_id'] ?? '';
            $voice_name = $request['voice_name'] ?? '';
            $voice_type = $request['voice_type'] ?? 1;
            $width = $request['width'] ?? '';
            $height = $request['height'] ?? '';
            $clip_type = $request['clip_type'] ?? 1;
            $automatic_clip = $request['automatic_clip'] ?? 0;
            $music_url = $request['music_url'] ?? '';
            $music_type = $request['music_type'] ?? 1;

            // 蝉镜 + MiniMax：旧 videoTask 按 model_version=7 查音色会误报「音色不存在」。
            // MiniMax(model_version=10/11) 需先 TTS 再音频驱动蝉镜，统一走 type5 蝉镜引擎桥接。
            if ((int)$model_version === 7
                && trim((string)$voice_id) !== ''
                && (string)$voice_id !== '-1'
                && ShanjianVideoSettingLogic::isMinimaxVoiceId((string)$voice_id, (int)self::$uid)
            ) {
                return self::videoTaskViaType5ChanjingMinimax($request);
            }

            if (empty($anchor_name) || !in_array($model_version, [1, 2, 4, 6, 7]) || !in_array($gender, ['male', 'female'])) {

                throw new \Exception('参数错误');
            }



            //生成一个唯一任务ID
            $taskId = generate_unique_task_id();

            // 驱动类型 1：文字驱动 2：音频驱动
            $audio_type = $request['audio_type'] ?? 0;

            switch ($audio_type) {
                case 1: // 文字驱动
                    //模型1 字数超过150字节
                    if ($model_version == 1 && mb_strlen($msg) > 150) {

                        throw new \Exception('字数不能超过150字节');
                    }

                    //模型2 字数超过30000字节
                    if ($model_version == 2 && mb_strlen($msg) > 30000) {

                        throw new \Exception('字数不能超过30000字节');
                    }
                    //模型2 字数超过2000字
                    if (in_array($model_version, [4, 6]) &&  mb_strlen($msg, 'UTF-8') > 6200) {

                        throw new \Exception('字数不能超过2000');
                    }

                    if ($model_version == 7) {
                        $string = $msg;
                        $result = '';
                        $length = mb_strlen($string);

                        for ($i = 0; $i < $length; $i++) {
                            $char = mb_substr($string, $i, 1);
                            $codePoint = mb_ord($char);

                            // 定义各个范围
                            if ($codePoint >= 0x1F600 && $codePoint <= 0x1F64F) { // 表情符号
                                continue;
                            }
                            if ($codePoint >= 0x1F300 && $codePoint <= 0x1F5FF) { // 杂项符号和象形文字
                                continue;
                            }
                            if ($codePoint >= 0x1F680 && $codePoint <= 0x1F6FF) { // 交通工具和地图符号
                                continue;
                            }
                            if ($codePoint >= 0x1F700 && $codePoint <= 0x1F77F) { // Alchemical Symbols (炼金术符号)
                                continue;
                            }
                            if ($codePoint >= 0x1F900 && $codePoint <= 0x1F9FF) { // 补充象形文字
                                continue;
                            }
                            if ($codePoint >= 0x2600 && $codePoint <= 0x26FF) { // 杂项符号
                                continue;
                            }
                            if ($codePoint >= 0x2700 && $codePoint <= 0x27BF) { // Dingbats
                                continue;
                            }
                            if ($codePoint >= 0x1F1E6 && $codePoint <= 0x1F1FF) { // 区域标志符号
                                continue;
                            }
                            if ($codePoint >= 0x1F3FB && $codePoint <= 0x1F3FF) { // Emoji 修饰符
                                continue;
                            }
                            $result .= $char;
                        }
                        $msg = $result;
                    }
                    break;
                case 2: // 音频驱动
                    $msg = '';
                    if (in_array($model_version, [1])) {

                        throw new \Exception('目前不支持标准版');
                    }

                    // 音频驱动 音频链接不能为空
                    if (empty($audio_url)) {
                        throw new \Exception('音频文件不能为空');
                    }
                    break;
                default:
                    throw new \Exception('参数错误');
            }

            //标题 只能有数字与字母、中文组成
            $pattern = '/^[a-zA-Z0-9\x{4e00}-\x{9fa5}]*$/u';

            if (!preg_match($pattern, $name)) {

                throw new \Exception('标题只能有数字与字母、中文组成, 且10个字符以内');
            }
            // 验证余额
            if ($model_version == 1) {
                TokenLogService::checkToken(self::$uid, self::VIDEO_TRAINING);
            } elseif ($model_version == 4) {
                TokenLogService::checkToken(self::$uid, self::VIDEO_TRAINING_YM);
            } elseif ($model_version == 6) {
                TokenLogService::checkToken(self::$uid, self::VIDEO_TRAINING_YMT);
            }elseif ($model_version == 7) {
                TokenLogService::checkToken(self::$uid, self::VIDEO_TRAINING_CHANJING);
            }else {
                TokenLogService::checkToken(self::$uid, self::VIDEO_TRAINING_PRO);
            }

            // 形象ID 已有形象
            if ($anchor_id) {
                $anchor = HumanAnchor::where('anchor_id', $anchor_id)->where('model_version',$model_version)->where('status',1)->findOrEmpty();
                if ($anchor->isEmpty()) {
                    if (HumanAnchor::where('anchor_id', $anchor_id)
                        ->where('model_version', $model_version)
                        ->where('status', ShanjianVideoSettingLogic::memberFrozenStatus())
                        ->whereNull('delete_time')
                        ->count() > 0) {
                        throw new \Exception(ShanjianVideoSettingLogic::frozenAnchorTip());
                    }
                    throw new \Exception('形象不存在');
                }
                $video_url =  $anchor['url'];
            }
            if ( $pic == ''){
                $pic = self::getVideoThumbnailFromUrl($video_url);
                if ( $pic == false){
                    Log::write('获取图片任务失败' . $pic);
                    throw new \Exception('封面获取失败');
                }
            }

            // 音色ID 已有音色
            if ($voice_id && $voice_type == 1) {
                $voice = HumanVoice::where('voice_id', $voice_id)->where('model_version',$model_version)->where('status',1)->findOrEmpty();
                if ($voice->isEmpty()) {
                    if (ShanjianVideoSettingLogic::isVoiceMemberFrozen((string)$voice_id, (int)self::$uid)) {
                        throw new \Exception(ShanjianVideoSettingLogic::frozenVoiceTip());
                    }
                    throw new \Exception('音色不存在');
                }
                $voice_name =  $voice['name'];
            }elseif ($voice_id && $voice_type == 0){
                $voice_id = HumanVoice::getBuiltInVoice($voice_id,$model_version);
                if ($voice_name == '') {
                    throw new \Exception('音色名称不能为空');
                }
                if ($voice_id === '00000') {
                    throw new \Exception('音色错误');
                }
            }
            if ($model_version == 7 & (trim($width) == '' || trim($height) == '' || $width == 0 || $height == 0)){
                $modelName = UserDisplaySanitizer::digitalHumanModelNameByVersion((int)$model_version) ?: '数字人';
                throw new \Exception($modelName . '模型宽高不能为空');
            }
            if ((int)$model_version === 7 && $anchor_id) {
                [$width, $height] = self::resolveChanjingVideoDimensions($anchor, $width, $height);
            }

           

            $videoTaskData = [
                'user_id' => self::$uid,
                'name' => $name,
                'pic' => $pic,
                'gender' => $gender,
                'width' => $width,
                'height' => $height,
                'audio_type' => $audio_type,
                'anchor_id' => $anchor_id,
                'anchor_name' => $anchor_name,
                'voice_id' => $voice_id,
                'voice_name' => $voice_name,
                'msg' => $msg,
                'task_id' => $taskId,
                'model_version' => $model_version,
                'upload_video_url' => $video_url,
                'upload_audio_url' => $audio_url,
                'music_url' => $music_url,
                'music_type' => $music_type,
                'automatic_clip' => $automatic_clip,
                'clip_type' => $clip_type,
            ];

            if ($audio_type == 2) {
                $videoTaskData['audio_url'] = $audio_url;
            }
            $videoTask = HumanVideoTask::create($videoTaskData);

            self::$returnData = $videoTask->toArray();

            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * 旧入口 /human/videoTask 兼容：蝉镜 + MiniMax 转发到 type5 蝉镜引擎
     * （含 MiniMax TTS 占位 → 回填 audio → videoTaskCron）
     */
    private static function videoTaskViaType5ChanjingMinimax(array $request): bool
    {
        $audioType = (int)($request['audio_type'] ?? 1);
        $audioUrl = trim((string)($request['audio_url'] ?? ''));
        $msg = (string)($request['msg'] ?? '');
        $voiceId = trim((string)($request['voice_id'] ?? ''));

        if ($audioType === 1 && trim($msg) === '') {
            self::setError('选择MiniMax音色时，必须填写文案');
            return false;
        }
        if ($audioType === 2 && $audioUrl === '') {
            self::setError('音频文件不能为空');
            return false;
        }

        $videoName = trim((string)($request['name'] ?? ''));
        if ($videoName === '') {
            $videoName = '数字人口播' . date('mdHi');
        }

        $params = [
            'name' => $videoName,
            'pic' => (string)($request['pic'] ?? ''),
            'shanjian_type' => 5,
            'engine_type' => ShanjianVideoSettingLogic::ENGINE_TYPE_CHANJING,
            // 旧 automatic_clip 走 Sv()->clip；type5 包装用 ai_clip_enabled，此处不映射以免混用
            'ai_clip_enabled' => 0,
            'anchor' => [
                ['anchor_id' => trim((string)($request['anchor_id'] ?? ''))],
            ],
            'voice' => [
                ['voice_id' => $voiceId],
            ],
            'extra' => [
                'video_count' => 1,
                'volume' => 0.3,
                'width' => (string)($request['width'] ?? ''),
                'height' => (string)($request['height'] ?? ''),
            ],
        ];

        if ($audioType === 2) {
            $params['audio'] = [['url' => $audioUrl]];
        } else {
            $params['copywriting'] = [['content' => $msg]];
        }

        $ok = ShanjianVideoSettingLogic::addType5($params);
        if ($ok) {
            self::$returnData = ShanjianVideoSettingLogic::getReturnData();
            return true;
        }
        self::setError(ShanjianVideoSettingLogic::getError() ?: '创建失败');
        return false;
    }

    /**
     * type5 无包装(蝉镜引擎)创建 HumanVideoTask(model_version=7)
     * 复用 videoTask 的蝉镜规则；MiniMax 时 audio_type=2 且 audio_url 可先空，等 TTS 回填
     * 视频原音时 voice_id 为空，videoTaskCron 会用形象视频克隆音色后再合成
     *
     * @param array $params
     * @return HumanVideoTask
     * @throws \Exception
     */
    public static function createType5ChanjingVideoTask(array $params): HumanVideoTask
    {
        $userId = (int)($params['user_id'] ?? self::$uid);
        $anchorId = trim((string)($params['anchor_id'] ?? ''));
        $voiceId = trim((string)($params['voice_id'] ?? ''));
        $isOriginalVoice = ShanjianVideoSettingLogic::isChanjingOriginalVoiceId($voiceId);
        if ($isOriginalVoice) {
            $voiceId = '';
        }
        $name = trim((string)($params['name'] ?? ''));
        if ($name === '') {
            $name = '数字人口播' . date('mdHi');
        }
        $msg = (string)($params['msg'] ?? '');
        $audioType = (int)($params['audio_type'] ?? 1);
        $audioUrl = trim((string)($params['audio_url'] ?? ''));
        $width = trim((string)($params['width'] ?? ''));
        $height = trim((string)($params['height'] ?? ''));
        $pic = trim((string)($params['pic'] ?? ''));
        $taskId = trim((string)($params['task_id'] ?? ''));
        $minimaxPending = !empty($params['minimax_pending']);

        if ($userId <= 0) {
            $modelName = UserDisplaySanitizer::digitalHumanModelNameByVersion(7) ?: '数字人';
            throw new \Exception($modelName . '任务缺少用户ID');
        }
        if ($anchorId === '') {
            $modelName = UserDisplaySanitizer::digitalHumanModelNameByVersion(7) ?: '数字人';
            throw new \Exception($modelName . '形象不能为空');
        }
        if ($width === '' || $height === '' || (float)$width <= 0 || (float)$height <= 0) {
            $modelName = UserDisplaySanitizer::digitalHumanModelNameByVersion(7) ?: '数字人';
            throw new \Exception($modelName . '模型宽高不能为空');
        }
        if ($taskId === '') {
            $taskId = generate_unique_task_id();
        }

        $anchor = HumanAnchor::where('anchor_id', $anchorId)
            ->where('model_version', 7)
            ->where('status', 1)
            ->findOrEmpty();
        if ($anchor->isEmpty()) {
            if (ShanjianVideoSettingLogic::isChanjingAnchorMemberFrozen($anchorId, $userId)) {
                throw new \Exception(ShanjianVideoSettingLogic::frozenAnchorTip());
            }
            $modelName = UserDisplaySanitizer::digitalHumanModelNameByVersion(7) ?: '数字人';
            throw new \Exception($modelName . '形象不存在');
        }
        [$width, $height] = self::resolveChanjingVideoDimensions($anchor, $width, $height);
        $videoUrl = (string)($anchor['url'] ?? '');
        $gender = (string)($anchor['gender'] ?? 'male');
        if (!in_array($gender, ['male', 'female'], true)) {
            $gender = 'male';
        }
        $anchorName = (string)($anchor['name'] ?? $name);

        if ($pic === '') {
            $thumb = self::getVideoThumbnailFromUrl($videoUrl);
            if ($thumb === false || $thumb === '') {
                throw new \Exception('封面获取失败');
            }
            $pic = (string)$thumb;
        }

        $voiceName = '';
        // 视频原音：同一形象视频已克隆成功过音色时直接复用
        // 否则一次提交多条视频会按 task_id 各克隆一次，重复调上游并重复扣算力
        if ($isOriginalVoice && $audioType === 1 && !$minimaxPending && $videoUrl !== '') {
            $clonedVoice = HumanVoice::where('user_id', $userId)
                ->where('model_version', 7)
                ->where('voice_urls', $videoUrl)
                ->where('status', 1)
                ->where('voice_id', '<>', '')
                ->order('id', 'desc')
                ->findOrEmpty();
            if (!$clonedVoice->isEmpty()) {
                $voiceId = (string)$clonedVoice['voice_id'];
                $voiceName = (string)($clonedVoice['name'] ?? '');
                $isOriginalVoice = false;
            }
        }
        if (!$minimaxPending && $audioType === 1 && !$isOriginalVoice) {
            if ($voiceId === '') {
                throw new \Exception('音色不能为空');
            }
            if (ShanjianVideoSettingLogic::isVoiceMemberFrozen($voiceId, $userId)) {
                throw new \Exception(ShanjianVideoSettingLogic::frozenVoiceTip());
            }
            // MiniMax 已在上层识别；此处仅校验蝉镜音色
            if (!ShanjianVideoSettingLogic::isMinimaxVoiceId($voiceId, $userId)) {
                $voice = HumanVoice::where('voice_id', $voiceId)
                    ->where('model_version', 7)
                    ->where('status', 1)
                    ->findOrEmpty();
                if ($voice->isEmpty()) {
                    $modelName = UserDisplaySanitizer::digitalHumanModelNameByVersion(7) ?: '数字人';
                    throw new \Exception($modelName . '音色不存在');
                }
                $voiceName = (string)($voice['name'] ?? '');
            }
        }

        if ($audioType === 1) {
            $msg = self::stripEmojiForChanjing($msg);
        } elseif ($audioType === 2 && !$minimaxPending && $audioUrl === '') {
            throw new \Exception('音频文件不能为空');
        }

        $pattern = '/^[a-zA-Z0-9\x{4e00}-\x{9fa5}]*$/u';
        if (!preg_match($pattern, $name)) {
            // 与 videoTask 标题规则对齐；宽松降级截断为合法字符
            $name = preg_replace('/[^a-zA-Z0-9\x{4e00}-\x{9fa5}]/u', '', $name) ?: ('数字人口播' . date('mdHi'));
        }
        $name = mb_substr($name, 0, 10, 'UTF-8');

        $videoTaskData = [
            'user_id' => $userId,
            'name' => $name,
            'pic' => $pic,
            'gender' => $gender,
            'width' => $width,
            'height' => $height,
            'audio_type' => $audioType,
            'anchor_id' => $anchorId,
            'anchor_name' => $anchorName,
            'voice_id' => $voiceId,
            'voice_name' => $voiceName,
            'msg' => $msg,
            'task_id' => $taskId,
            'model_version' => 7,
            'upload_video_url' => $videoUrl,
            'upload_audio_url' => $audioUrl,
            'music_url' => '',
            'music_type' => 1,
            'automatic_clip' => 0, // type5 包装走闪剪，不走旧 Sv()->clip
            'clip_type' => 1,
            'status' => 0,
        ];
        if ($audioType === 2) {
            $videoTaskData['audio_url'] = $audioUrl;
        }

        return HumanVideoTask::create($videoTaskData);
    }

    private static function resolveChanjingVideoDimensions(HumanAnchor $anchor, $width, $height): array
    {
        if ((int)$anchor->width > 0 && (int)$anchor->height > 0) {
            return [(string)$anchor->width, (string)$anchor->height];
        }

        return [$width, $height];
    }

    /**
     * 蝉镜文案去表情（对齐 videoTask model=7）
     */
    public static function stripEmojiForChanjing(string $string): string
    {
        $result = '';
        $length = mb_strlen($string);
        for ($i = 0; $i < $length; $i++) {
            $char = mb_substr($string, $i, 1);
            $codePoint = mb_ord($char);
            if ($codePoint >= 0x1F600 && $codePoint <= 0x1F64F) {
                continue;
            }
            if ($codePoint >= 0x1F300 && $codePoint <= 0x1F5FF) {
                continue;
            }
            if ($codePoint >= 0x1F680 && $codePoint <= 0x1F6FF) {
                continue;
            }
            if ($codePoint >= 0x1F700 && $codePoint <= 0x1F77F) {
                continue;
            }
            if ($codePoint >= 0x1F900 && $codePoint <= 0x1F9FF) {
                continue;
            }
            if ($codePoint >= 0x2600 && $codePoint <= 0x26FF) {
                continue;
            }
            if ($codePoint >= 0x2700 && $codePoint <= 0x27BF) {
                continue;
            }
            if ($codePoint >= 0x1F1E6 && $codePoint <= 0x1F1FF) {
                continue;
            }
            if ($codePoint >= 0x1F3FB && $codePoint <= 0x1F3FF) {
                continue;
            }
            $result .= $char;
        }
        return $result;
    }

    /**
     * @desc 创建形象
     * @param $data
     * @return bool
     * @throws \Exception
     * @date 2024/9/28 17:46
     * @author dagouzi
     */
    public static function createAnchor($data)
    {
        $user_id       = $data['user_id'] ?? self::$uid;
        $model_version = $data['model_version'] ?? '';
        $dh_id         = $data['dh_id'] ?? 0;
        $digitalHuman  = null;
        $task_ids      = [];
        $placeholder   = null;
        if (!empty($dh_id)) {
            $digitalHuman = PublicAnchorBindService::ownedPublic((int)$dh_id, (int)$user_id);
            if (empty($digitalHuman)) {
                self::setError('公共形象不属于当前用户');
                return false;
            }
            $task_ids = json_decode((string)$digitalHuman->task_ids, true) ?: [];
            if ((int)$model_version === 7) {
                $active = HumanAnchor::where('dh_id', $dh_id)
                    ->where('user_id', $user_id)
                    ->where('model_version', 7)
                    ->where('status', 'in', [0, 1])
                    ->order('id', 'desc')
                    ->find();
                if (!empty($active)) {
                    // anchor_id 为空是分发前占位行，继续提交并回写这一行，避免再插一条
                    if (trim((string)$active->anchor_id) !== '') {
                        Log::channel('digital')->write(
                            '蝉镜形象已存在，跳过：dh_id=' . $dh_id . ' user_id=' . $user_id . ' id=' . $active->id
                        );
                        return true;
                    }
                    $placeholder = $active;
                }
                $failedRows = HumanAnchor::where('dh_id', $dh_id)
                    ->where('user_id', $user_id)
                    ->where('model_version', 7)
                    ->where('status', 2)
                    ->select();
                foreach ($failedRows as $failedRow) {
                    $oldId = (int)$failedRow->id;
                    $failedRow->delete();
                    Log::channel('digital')->write(
                        '失败蝉镜记录已清理，准备重提：dh_id=' . $dh_id . ' user_id=' . $user_id . ' old_id=' . $oldId
                    );
                }
            }
        }

        // 检查余额
        if ($data['model_version'] == 1) {
            TokenLogService::checkToken($user_id, 'human_anchor');
        } elseif ($data['model_version'] == 4){
            TokenLogService::checkToken($user_id, 'human_anchor_ym');
        }elseif ($data['model_version'] == 6){
            TokenLogService::checkToken($user_id, 'human_anchor_ymt');
        }elseif ($data['model_version'] == 7){
            TokenLogService::checkToken($user_id, 'human_anchor_chanjing');
        }else {
            TokenLogService::checkToken($user_id, 'human_anchor_pro');
        }

        $name          = $data['name'] ?? '';
        $width         = $data['width'] ?? '';
        $height        = $data['height'] ?? '';
        $gender        = $data['gender'] ?? 'male';
        $anchor_url    = $data['url'] ?? '';

        if (empty($name) || !in_array($model_version, [1, 2, 4, 6, 7]) || !in_array($gender, ['male', 'female']) || empty($anchor_url)) {
            message('参数错误');
        }

        //标题 只能有数字与字母、中文组成
        $pattern = '/^[a-zA-Z0-9\x{4e00}-\x{9fa5}]*$/u';

        if (!preg_match($pattern, $name)) {

            message('标题只能有数字与字母、中文组成, 且10个字符以内');
        }
        $pic =  $data['pic'] ?? '';
        if ($pic == ''){
            $pic = self::getVideoThumbnailFromUrl($anchor_url);
            if ( $pic == false){
                self::setError('封面获取失败');
                return false;
            }
        }
        $taskId = ($placeholder && trim((string)$placeholder->task_id) !== '')
            ? (string)$placeholder->task_id
            : generate_unique_task_id();

        if (in_array($data['model_version'], [2, 4, 6])) {

            $addData = [
                'user_id'       => $user_id,
                'status'        => 1,
                'anchor_id'     => uniqid(),
                'name'          => $name,
                'gender'        => $gender,
                'url'           => $anchor_url,
                'task_id'       => $taskId,
                'model_version' => $model_version,
                'pic'           => $pic,
            ];
            $anchor  = HumanAnchor::create($addData);

            self::$returnData = [
                'id'     => $anchor->anchor_id,
                'pic'    => $pic,
                'picurl' => FileService::getFileUrl($pic),
            ];
            return true;
        }

        $request = [
            'video_url' => $anchor_url,
            'name' => $name,
            'gender' => $gender,
        ];

        switch ($model_version)
        {
            case  1:
                $scene = self::AVATAR_TRAINING;
                $task_ids['weiju'] = ['task_id' => $taskId, 'status' => 0];
                break;
            case  2:
                $scene = self::AVATAR_TRAINING_PRO;
                break;
            case 4:
                $scene = self::AVATAR_TRAINING_YM;
                break;
            case 6:
                $scene = self::AVATAR_TRAINING_YMT;
                break;
            case 7:
                $scene = self::AVATAR_TRAINING_CHANJING;
                $task_ids['chanjing'] = ['task_id' => $taskId, 'status' => 0];
                break;
            default:
                $scene = self::AVATAR_TRAINING;
                break;
        }

        $result = self::requestUrl($request, $scene, $user_id, $taskId);

        if (!empty($result) && isset($result['id'])) {
            // 更新数字人公共形象
            if (!empty($digitalHuman)) {
                $digitalHuman->task_ids = json_encode($task_ids);
                $digitalHuman->save();
            }
            $result['pic']    = $pic;
            $result['picurl'] = FileService::getFileUrl($pic);
            self::$returnData = $result;
            $addData          = [
                'user_id'       => $user_id,
                'status'        => $result['status'] == 'completed' ? 1 : 0,
                'anchor_id'     => $result['id'],
                'name'          => $name,
                'gender'        => $gender,
                'width'         => $width,
                'height'        => $height,
                'url'           => $anchor_url,
                'task_id'       => $taskId,
                'model_version' => $model_version,
                'pic'           => $pic,
                'dh_id'         => $dh_id,
                'remark'        => '',
            ];
            if (!empty($placeholder)) {
                $placeholder->save($addData);
            } else {
                HumanAnchor::create($addData);
            }
        } else {
            $error = (int)$model_version === 7 && is_string($result['message'] ?? null)
                ? $result['message'] : '';
            if (!empty($digitalHuman)) {
                $digitalHuman->task_ids = json_encode($task_ids);
                $digitalHuman->status = 3;
                $modelName = UserDisplaySanitizer::digitalHumanModelNameByVersion((int)$model_version) ?: '数字人';
                $digitalHuman->remark = $error ?: $modelName . '形象合成失败';
                $digitalHuman->save();
            }
            if (!empty($placeholder)) {
                $placeholder->save([
                    'status' => 2,
                    'remark' => !empty($digitalHuman) ? (string)$digitalHuman->remark : ($error ?: '形象合成失败'),
                ]);
            }
            self::setError($error ?: '合成失败');
            return false;
        }
        return true;
    }


    /**
     * @desc 形象重试
     * @param $data
     * @return bool
     * @throws \Exception
     * @date 2024/9/28 17:46
     * @author dagouzi
     */
    public static function anchorRetry(int $id)
    {
        $anchor = HumanAnchor::where('id', $id)->where('user_id', self::$uid)->findOrEmpty();
        if ($anchor->isEmpty()) {

            message('形象不存在');
        }

        if ($anchor->model_version == 2) {
            message('当前模型无需重试');
        }

        //状态不对
        if ($anchor->status != 2) {
            message('当前任务不是失败状态，请勿提交');
        }

        //提交时间间隔1分钟
        if (strtotime($anchor->update_time) > strtotime('-1 minute')) {
            message('任务训练间隔1分钟，请勿频繁提交');
        }

        //保存更新时间
        $anchor->update_time = time();
        $anchor->save();

        $request = [
            'video_url' => $anchor->url,
            'name'      => $anchor->name,
            'gender'    => $anchor->gender,
        ];

        switch ( $anchor->model_version)
        {
            case  1:
                $scene = self::AVATAR_TRAINING;
                break;
            case  2:
                $scene = self::AVATAR_TRAINING_PRO;
                break;
            case 4:
                $scene = self::AVATAR_TRAINING_YM;
                break;
            case 6:
                $scene = self::AVATAR_TRAINING_YMT;
                break;
            case 7:
                $scene = self::AVATAR_TRAINING_CHANJING;
                break;
            default:
                $scene = self::AVATAR_TRAINING;
                break;
        }

        $result = self::requestUrl($request, $scene, $anchor->user_id, $anchor->task_id);

        if (!empty($result) && isset($result['id'])) {

            $anchor->anchor_id  = $result['id'];
            $anchor->status    = 0;
            $anchor->save();
            self::$returnData = $anchor->toArray();
        } else {

            $error = (int)$anchor->model_version === 7 && is_string($result['message'] ?? null)
                ? $result['message'] : '';
            self::setError($error ?: '重试失败');
            return false;
        }
        return true;
    }

    /**
     * @desc 形象列表
     * @param $data
     * @return array
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     * @date 2024/9/28 18:25
     * @author dagouzi
     */
    public static function anchorLists($data): array
    {
        //TODO 新增分页
        $pageNo = ($data['page_no'] - 1) * $data['page_size'];
        $pageSize = $data['page_size'];
        $modelVersion = $data['model_version'] ?? '';
        $status = $data['status'] ?? '';
        $name = $data['name'] ?? '';
        $type = $data['type'] ?? '';
        $result = HumanAnchor::where(['user_id' => self::$uid])
            ->when($name, function ($query) use ($name) {
                $query->where('name', 'like', '%' . $name . '%');
            })
            ->when($modelVersion, function ($query) use ($modelVersion) {
                $query->where('model_version', 'in', explode(',', $modelVersion));
            })
            ->when($type != "", function ($query) use ($type) {
                $query->where('type', $type);

            })
            ->when($status != "", function ($query) use ($status) {
                $query->whereIn('status', $status);
            })
            ->limit($pageNo, $pageSize)
            ->order('create_time', 'desc')
            ->select()->toArray();

        $data = [
            'lists' => $result,
            'count' => HumanAnchor::where(['user_id' => self::$uid])
                ->when($modelVersion, function ($query) use ($modelVersion) {
                    $query->where('model_version', 'in', explode(',', $modelVersion));
                })
                ->when($name, function ($query) use ($name) {
                    $query->where('name', 'like', '%' . $name . '%');
                })
                ->when($type != "", function ($query) use ($type) {
                    $query->where('type', $type);

                })
                ->when($status != "", function ($query) use ($status) {
                    $query->where('status', $status);
                })
                ->count(),
            'page_no' => $data['page_no'],
            'page_size' => $data['page_size'],
        ];
        return $data;
    }

    /**
     * @desc 删除形象
     * @param array $data
     * @return bool
     * @date 2024/9/28 18:31
     * @author dagouzi
     */
    public static function anchorDelete(array $data)
    {

        try {

            if (is_string($data['id'])) {
                HumanAnchor::destroy(['id' => $data['id'], 'user_id' => self::$uid]);
            } else {
                HumanAnchor::whereIn('id', $data['id'])->where('user_id', self::$uid)->select()->delete();
            }

            return true;
        } catch (\Exception $exception) {
            self::setError($exception->getMessage());
            return false;
        }
    }

    /**
     * @desc 语音克隆
     * @param $data
     * @return bool
     * @date 2024/9/28 18:36
     * @throws \GuzzleHttp\Exception\GuzzleException
     * @author dagouzi
     */
    public static function createVoice($data)
    {
        // 检查余额
        if ($data['model_version'] == 1) {
            TokenLogService::checkToken(self::$uid, 'human_voice');
        }elseif ($data['model_version'] == 4) {
            TokenLogService::checkToken(self::$uid, 'human_voice_ym');
        }elseif ($data['model_version'] == 6) {
            TokenLogService::checkToken(self::$uid, 'human_voice_ymt');
        }elseif ($data['model_version'] == 7) {
            TokenLogService::checkToken(self::$uid, 'human_voice_chanjing');
        }else {
            TokenLogService::checkToken(self::$uid, 'human_voice_pro');
        }
        $name = $data['name'] ?? '';
        $gender = $data['gender'] ?? 'male';
        $voice_url = $data['url'] ?? '';
        $model_version = $data['model_version'] ?? '';
        if (empty($name) || !in_array($model_version, [1, 2, 4, 6, 7]) || !in_array($gender, ['male', 'female']) || empty($voice_url)) {
            message('参数错误');
        }

        //标题
        $pattern = '/^[a-zA-Z0-9\p{Han}]{1,10}$/u';

        if (!preg_match($pattern, $name)) {

            message('标题只能有数字与字母、中文组成, 且10个字符以内');
        }

        $taskId = generate_unique_task_id();

        $request = [
            'name' => $name,
            'gender' => $gender,
            'audio_url' => $voice_url
        ];

        switch ($model_version) {
            case 1:
                $scene = self::VOICE_TRAINING;
                break;
            case 2:
                $scene = self::VOICE_TRAINING_PRO;
                break;
            case 4:
                $scene = self::VOICE_TRAINING_YM;
                break;
            case 6:
                $scene = self::VOICE_TRAINING_YMT;
                break;
            case 7:
                $scene = self::VOICE_TRAINING_CHANJING;
                break;
            default:
                $scene = self::VOICE_TRAINING_PRO;
                break;
        }


        $result = self::requestUrl($request, $scene, self::$uid, $taskId);

        if (!empty($result) && isset($result['id'])) {
            self::$returnData = $result;
            $addData = [
                'user_id'       => self::$uid,
                'status'        => $model_version == 2 ? 1 : 0,
                'voice_id'      => $result['id'],
                'name'          => $name,
                'gender'        => $gender,
                'model_version' => $model_version,
                'task_id'       => $taskId,
                'voice_urls'    => $voice_url
            ];
            HumanVoice::create($addData);

            if(in_array( $model_version,[4,6])){
                HumanTask::create([
                    'user_id' => self::$uid,
                    'video_task_id' => 0,
                    'task_id' => $taskId,
                    'model_version' => $model_version,
                    'data_id'=> $result['id'],
                    'type' => 2,
                ]);
            }

        } else {
            Log::channel('human')->write(
                '音色合成失败: ' . json_encode([
                    'user_id' => self::$uid,
                    'scene' => $scene,
                    'model_version' => $model_version,
                    'task_id' => $taskId,
                    'request' => $request,
                    'result' => $result,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            );
            self::setError('合成失败');
            return false;
        }
        return true;
    }

    /**
     * @desc 音色重试
     * @param $data
     * @return bool
     * @throws \Exception
     * @date 2024/9/28 17:46
     * @author dagouzi
     */
    public static function voiceRetry(int $id)
    {
        $voice = HumanVoice::where('id', $id)->where('user_id', self::$uid)->findOrEmpty();
        if ($voice->isEmpty()) {

            message('音色不存在');
        }

        //状态不对
        if ($voice->status != 2) {
            message('当前任务不是失败状态，请勿提交');
        }

        //提交时间间隔1分钟
        if (strtotime($voice->update_time) > strtotime('-1 minute')) {
            message('任务训练间隔1分钟，请勿频繁提交');
        }

        //保存更新时间
        $voice->update_time = time();
        $voice->save();


        if(!empty($voice->voice_urls)){
            $request = [
                'name'      => $voice->name,
                'gender'    => $voice->gender,
                'audio_url' => $voice->voice_urls
            ];

            switch ($voice->model_version) {
                case 1:
                    $scene = self::VOICE_TRAINING;
                    break;
                case 2:
                    $scene = self::VOICE_TRAINING_PRO;
                    break;
                case 4:
                    $scene = self::VOICE_TRAINING_YM;
                    break;
                case 6:
                    $scene = self::VOICE_TRAINING_YMT;
                    break;
                case 7:
                    $scene = self::VOICE_TRAINING_CHANJING;
                    break;
                default:
                    $scene = self::VOICE_TRAINING_PRO;
                    break;
            }
            $result = self::requestUrl($request, $scene, $voice->user_id, $voice->task_id);
        }else{
            $result = [];
        }


        if (!empty($result) && isset($result['id'])) {

            $voice->voice_id  = $result['id'];
            $voice->status    = $voice->model_version == 2 ? 1 : 0;
            $voice->save();

            // 更新音频
            HumanAudio::where('task_id', $voice->task_id)->update([
                'voice_id' => $result['id']
            ]);

            self::$returnData = $voice->toArray();
        } else {
            self::setError('重试失败');
            return false;
        }
        return true;
    }

    /**
     * @desc 音色列表
     * @param $data
     * @return array
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     * @date 2024/9/28 18:25
     * @author dagouzi
     */
    public static function voiceLists($data): array
    {
        //TODO 新增分页
        $pageNo = ($data['page_no'] - 1) * $data['page_size'];
        $pageSize = $data['page_size'];
        $name = $data['name'] ?? '';

        // if (empty($data['model_version'])){
        //     $modelVersion = '';
        // }else{
        //     $modelVersion = json_decode($data['model_version'],true);
        //     $modelVersion = is_array($modelVersion) ? $modelVersion : [(int)$modelVersion];
        // }

        $modelVersion = HumanVoice::expandListModelVersions((string)($data['model_version'] ?? ''));

        $status = $data['status'] ?? '';



        $builtin = $data['builtin'] ?? 3;
        $type = $data['type'] ?? '';
        $result = [];
        $count = 0;
        if (in_array($builtin,[1,3])) {
            $result = HumanVoice::where(['user_id' => self::$uid])
                ->limit($pageNo, $pageSize)
                ->when($name, function ($query) use ($name) {
                    $query->where('name', 'like', '%' . $name . '%');
                })
                ->when($modelVersion, function ($query) use ($modelVersion) {
                    $query->where('model_version', 'in' , explode(',', $modelVersion));
                })
                ->when($type!= "", function ($query) use ($type) {
                    $query->where('type', $type);
                })
                ->when($status != "", function ($query) use ($status) {
                    $query->where('status', $status);
                })
                ->order('create_time', 'desc')
                ->select()->each(function ($item) {
                    $item->builtin = 1;
                })
                ->toArray();

            $count = HumanVoice::where(['user_id' => self::$uid])
                ->when($name, function ($query) use ($name) {
                    $query->where('name', 'like', '%' . $name . '%');
                })
                ->when($type != "", function ($query) use ($type) {
                    $query->where('type', $type);
                })
                ->when($modelVersion, function ($query) use ($modelVersion) {
                    $query->where('model_version', 'in' ,  explode(',', $modelVersion));
                })
                ->when($status != "", function ($query) use ($status) {
                    $query->where('status', $status);
                })
                ->count();
        }

        if (in_array($builtin,[0,3])) {
            $voice = HumanVoice::getModelList((string)$type);
            if ($voice) {
                foreach ($voice['voice'] as $key => &$v) {
                    $v['builtin'] = 0;
                    if ($name != '' && strpos($v['name'], $name) === false) {
                        unset($voice['voice'][$key]); // 移除匹配的元素
                    }
                };
                $result = array_merge($voice['voice'], $result);
            }
            $count = count( $result);
        }

        $data = [
            'lists' => $result,
            'count' =>  $count,
            'page_no' => $data['page_no'],
            'page_size' => $data['page_size'],
        ];
        return $data;
    }

    /**
     * @desc 删除音色
     * @param $data
     * @return bool
     * @date 2024/9/28 18:31
     * @author dagouzi
     */
    public static function voiceDelete($data)
    {
        Db::startTrans();
        try {
            $ids = self::normalizeVoiceDeleteIds($data);
            if (empty($ids)) {
                throw new \Exception('请选择要删除的音色');
            }
            $now = time();

            $thirdVoiceIds = HumanVoice::whereIn('id', $ids)
                ->where('user_id', self::$uid)
                ->whereNull('delete_time')
                ->where('voice_id', '<>', '')
                ->column('voice_id');
            $deleted = HumanVoice::whereIn('id', $ids)
                ->where('user_id', self::$uid)
                ->whereNull('delete_time')
                ->update([
                    'delete_time' => $now,
                    'update_time' => $now,
                ]);
            $deleted += AiPersonaDigitalVoice::whereIn('voice_id', $ids)
                ->where('user_id', self::$uid)
                ->whereNull('delete_time')
                ->update([
                    'delete_time' => $now,
                    'update_time' => $now,
                ]);
            if (!empty($thirdVoiceIds)) {
                $deleted += AiPersonaDigitalAvatar::whereIn('third_voice_id', $thirdVoiceIds)
                    ->where('user_id', self::$uid)
                    ->where('is_original_voice', 0)
                    ->whereNull('delete_time')
                    ->update([
                        'delete_time' => $now,
                        'update_time' => $now,
                    ]);
            }
            if (!$deleted) {
                throw new \Exception('音色不存在或已删除');
            }

            Db::commit();
            return true;
        } catch (\Exception $exception) {
            Db::rollback();
            self::setError($exception->getMessage());
            return false;
        }
    }

    private static function normalizeVoiceDeleteIds(array $data): array
    {
        $value = $data['id'] ?? ($data['ids'] ?? ($data['voice_id'] ?? []));
        if (is_string($value)) {
            $value = explode(',', $value);
        } elseif (!is_array($value)) {
            $value = [$value];
        }
        return array_values(array_unique(array_filter(array_map('intval', $value))));
    }

    /**
     * @desc 创建音频
     * @param $data
     * @return bool
     * @date 2024/9/28 18:36
     * @throws \GuzzleHttp\Exception\GuzzleException
     * @author dagouzi
     */
    public static function createAudio($data)
    {
        // 检查余额
        if ($data['model_version'] == 1) {
            TokenLogService::checkToken(self::$uid, 'human_audio');
        }elseif ($data['model_version'] == 4){
            TokenLogService::checkToken(self::$uid, 'human_audio_ym');
        }elseif ($data['model_version'] == 6){
            TokenLogService::checkToken(self::$uid, 'human_audio_ymt');
        }elseif ($data['model_version'] == 7){
            TokenLogService::checkToken(self::$uid, 'human_audio_chanjing');
        }else {
            TokenLogService::checkToken(self::$uid, 'human_audio_pro');
        }
        $msg = $data['msg'] ?? '';
        $name = $data['name'] ?? '';
        $voice_id = $data['voice_id'] ?? '';
        $model_version = $data['model_version'] ?? '';

        if (empty($msg) || !in_array($model_version, [1, 2, 4,5,6,7]) || empty($voice_id)) {
            message('参数错误');
        }

        //字数超过150字节
        if ($model_version == 1 && mb_strlen($msg) > 150) {
            message('字数不能超过150字节');
        }

        if ($model_version == 2 && mb_strlen($msg) > 30000) {
            message('字数不能超过30000字节');
        }

        $request = [
            'msg' => $msg,
            'voice_id' => $voice_id
        ];

        // 检查音色ID
        $voice = HumanVoice::where('voice_id', $voice_id)->findOrEmpty();
        if ($voice->status != 1) {
            self::setError('请等待音色创建完成');
            return false;
        }

        $taskId = generate_unique_task_id();

        switch ($model_version) {
            case 1:
                $scene = self::AUDIO_TRAINING;
                break;
            case 2:
                $scene = self::AUDIO_TRAINING_PRO;
                break;
            case 4:
                $scene = self::AUDIO_TRAINING_YM;
                break;
            case 6:
                $scene = self::AUDIO_TRAINING_YMT;
                break;
            case 7:
                $scene = self::AUDIO_TRAINING_CHANJING;
                break;
            default:
                $scene = self::AUDIO_TRAINING_PRO;
                break;
        }

        $result = self::requestUrl($request, $scene, self::$uid, $taskId);

        if (!empty($result) && isset($result['url'])) {
            self::$returnData = $result;
            $addData = [
                'user_id' => self::$uid,
                'status' => 0,
                'name' => $name,
                'msg' => $msg,
                'voice_id' => $voice_id,
                'model_version' => $model_version,
                'task_id' => $taskId,
                'audio_id' => $result['id']
            ];

            if ($model_version == 2) {
                $addData['url'] = FileService::downloadFileBySource($result['url'], 'audio');
            }

            HumanAudio::create($addData);
        } else {
            self::setError('合成失败');
            return false;
        }
        return true;
    }

    /**
     * @desc 音频重试
     * @param $data
     * @return bool
     * @throws \Exception
     * @date 2024/9/28 17:46
     * @author dagouzi
     */
    public static function audioRetry(int $id)
    {
        $audio = HumanAudio::where('id', $id)->where('user_id', self::$uid)->findOrEmpty();
        if ($audio->isEmpty()) {

            message('音频不存在');
        }

        if (HumanVoice::where('voice_id', $audio->voice_id)->where('status', 1)->count() == 0) {
            self::setError('请等待音色创建完成');
            return false;
        }

        //状态不对
        if ($audio->status != 2) {
            message('当前任务不是失败状态，请勿提交');
        }

        //提交时间间隔1分钟
        if (strtotime($audio->update_time) > strtotime('-1 minute')) {
            message('任务训练间隔1分钟，请勿频繁提交');
        }

        //保存更新时间
        $audio->update_time = time();
        $audio->save();

        $request = [
            'msg'       => $audio->msg,
            'voice_id'  => $audio->voice_id
        ];

        switch ($audio->model_version)
        {
            case 1:
                $scene = self::AUDIO_TRAINING;
                break;
            case 2:
                $scene = self::AUDIO_TRAINING_PRO;
                break;
            case 4:
                $scene = self::AUDIO_TRAINING_YM;
                break;
            case 6:
                $scene = self::AUDIO_TRAINING_YMT;
                break;
            case 7:
                $scene = self::AUDIO_TRAINING_CHANJING;
                break;
            default:
                $scene = self::AUDIO_TRAINING_PRO;
                break;
        }

        $result = self::requestUrl($request, $scene, $audio->user_id, $audio->task_id);

        if ($audio->model_version == 2 && isset($result['url']) && $result['url']) {
            $audio->url = FileService::downloadFileBySource($result['url'], 'audio');
            $audio->status = 1;
            $audio->save();

            // 更新视频
            HumanVideoTask::where('task_id', $audio->task_id)->update([
                'audio_url' => FileService::setFileUrl($audio->url)
            ]);
        } else if (isset($result['id']) && $result['id']) {
            $audio->audio_id = $result['id'];
            $audio->status = 0;
            $audio->save();
        } else {
            self::setError('重试失败');
            return false;
        }

        return true;
    }


    /**
     * @desc 视频重试
     * @param $data
     * @return bool
     * @throws \Exception
     * @date 2024/9/28 17:46
     * @author dagouzi
     */
    public static function videoRetry(int $id)
    {
        $video = HumanVideoTask::where('id', $id)->where('user_id', self::$uid)->findOrEmpty();
        if ($video->isEmpty()) {

            message('视频不存在');
        }

        if ($video->anchor_id == "") {
            self::setError('请等待形象创建完成');
            return false;
        }

        if ($video->audio_url == "") {
            self::setError('请等待音频创建完成');
            return false;
        }

        //状态不对
        if ($video->status != 2) {
            message('当前任务不是失败状态，请勿提交');
        }

        //提交时间间隔1分钟
        if (strtotime($video->update_time) > strtotime('-1 minute')) {
            message('任务训练间隔1分钟，请勿频繁提交');
        }

        //保存更新时间
        $video->update_time = time();
        $video->save();

        $request = [
            'name'       => $video->name,
            'avatar_id'  => $video->anchor_id,
            'video_url'  => $video->upload_video_url,
            'audio_url'  => $video->audio_url
        ];

        switch ($video->model_version)
        {
            case 1:
                $scene = self::VIDEO_TRAINING;
                break;
            case 2:
                $scene = self::VIDEO_TRAINING_PRO;
                break;
            case 4:
                $scene = self::VIDEO_TRAINING_YM;
                break;
            case 6:
                $scene = self::VIDEO_TRAINING_YMT;
                break;
            case 7:
                $scene = self::VIDEO_TRAINING_CHANJING;
                break;
            default:
                $scene = self::VIDEO_TRAINING_PRO;
                break;
        }

        $result = self::requestUrl($request, $scene, $video->user_id, $video->task_id);

        if (!empty($result) && isset($result['id'])) {

            $video->result_id = $result['id'];
            $video->remark    = "";
            $video->status    = 0;
            $video->save();
            self::$returnData = $video->toArray();
        } else {
            self::setError('重试失败');
            return false;
        }
        return true;
    }


    /**
     * @desc 音频列表
     * @param $data
     * @return array
     * @throws DataNotFoundException
     * @throws DbException
     * @throws ModelNotFoundException
     * @date 2024/9/28 18:25
     * @author dagouzi
     */
    public static function audioLists($data): array
    {
        //TODO 新增分页
        $pageNo = ($data['page_no'] - 1) * $data['page_size'];
        $pageSize = $data['page_size'];
        $name = $data['name'] ?? '';
        $modelVersion = $data['model_version'] ?? '';
        $status = $data['status'] ?? '';
        $type = $data['type'] ?? '';
        $result = HumanAudio::where(['user_id' => self::$uid])
            ->limit($pageNo, $pageSize)
            ->when($name, function ($query) use ($name) {
                $query->where('name', 'like', '%' . $name . '%');
            })
            ->when($type != "", function ($query) use ($type) {
                $query->where('type',  $type );
            })
            ->when($modelVersion, function ($query) use ($modelVersion) {
                $query->where('model_version', $modelVersion);
            })
            ->when($status != "", function ($query) use ($status) {
                $query->where('status', $status);
            })
            ->order('create_time', 'desc')
            ->select()
            ->toArray();

        $data = [
            'lists' => $result,
            'count' => HumanAudio::where(['user_id' => self::$uid])
                ->when($modelVersion, function ($query) use ($modelVersion) {
                    $query->where('model_version', $modelVersion);
                })
                ->when($name, function ($query) use ($name) {
                    $query->where('name', 'like', '%' . $name . '%');
                })
                ->when($type != "", function ($query) use ($type) {
                    $query->where('type',  $type );
                })
                ->when($status != "", function ($query) use ($status) {
                    $query->where('status', $status);
                })
                ->count(),
            'page_no' => $data['page_no'],
            'page_size' => $data['page_size'],
        ];
        return $data;
    }

    /**
     * @desc 删除音频
     * @param $data
     * @return bool
     * @date 2024/9/28 18:31
     * @author dagouzi
     */
    public static function audioDelete($data)
    {
        try {

            if (is_string($data['id'])) {
                HumanAudio::destroy(['id' => $data['id'], 'user_id' => self::$uid]);
            } else {
                HumanAudio::whereIn('id', $data['id'])->where('user_id', self::$uid)->select()->delete();
            }

            return true;
        } catch (\Exception $exception) {
            self::setError($exception->getMessage());
            return false;
        }
    }


    /**
     * @desc 视频列表
     * @return array
     * @date 2024/9/28 18:25
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     * @author dagouzi
     */
    public static function videoLists(array $data)
    {
        $modelVersion = $data['model_version'] ?? '';
        $name = $data['name'] ?? '';
        $status = $data['status'] ?? '';
        $pageNo = ($data['page_no'] - 1) * $data['page_size'];
        $pageSize = $data['page_size'];
        $result = HumanVideoTask::where(['user_id' => self::$uid])
            ->when($modelVersion, function ($query) use ($modelVersion) {
                $query->where('model_version', $modelVersion);
            })
            ->when($name, function ($query) use ($name) {
                $query->where('name', 'like', '%' . $name . '%');
            })
            ->when($status != "", function ($query) use ($status) {
                $query->where('status', $status);
            })
            ->order('create_time', 'desc')
            ->limit($pageNo, $pageSize)
            ->select()
            ->toArray();

        $data = [
            'lists' => $result,
            'count' => HumanVideoTask::where(['user_id' => self::$uid])
                ->when($modelVersion, function ($query) use ($modelVersion) {
                    $query->where('model_version', $modelVersion);
                })
                ->when($name, function ($query) use ($name) {
                    $query->where('name', 'like', '%' . $name . '%');
                })
                ->count(),
            'page_no' => $data['page_no'],
            'page_size' => $data['page_size'],
        ];

        return $data;
    }

    /**
     * @desc 删除视频
     * @param $data
     * @return bool
     * @date 2024/9/28 18:31
     * @author dagouzi
     */
    public static function videoDelete($data)
    {
        try {

            if (is_string($data['id'])) {
                HumanVideoTask::destroy(['id' => $data['id'], 'user_id' => self::$uid]);
            } else {
                HumanVideoTask::whereIn('id', $data['id'])->where('user_id', self::$uid)->select()->delete();
            }

            return true;
        } catch (\Exception $exception) {
            self::setError($exception->getMessage());
            return false;
        }
    }


    /**
     * @desc 视频定时任务
     * @return bool|void
     * @date 2024/10/2 10:36
     * @throws \GuzzleHttp\Exception\GuzzleException
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     * @author dagouzi
     */
    public static function videoTaskCron(string $taskId = '')
    {
        try {
            if ($taskId == '') {
                // 请求30分钟内，还处于0状态的任务
                HumanVideoTask::where('status', 0)
                    ->where('result_id', '')
                    ->where('create_time', '<=', strtotime('-50 minutes'))
                    ->select()
                    ->each(function ($item) {
                        self::setTimeoutTask($item->task_id);
                    });
            }
            // 第一步：获取任务列表
            $taskModel = HumanVideoTask::where('status', 0)
                ->where('result_id', '')
                ->where('tries', '<', 3)
                ->limit(5);

            if ($taskId) {

                $taskModel = $taskModel->where('task_id', $taskId);
            }
            $modellist = HumanVoice::getModelList();

            //第二步遍历任务
            $taskModel->select()->each(function ($item) {
                // //如果存在失败，且还没到执行时间（1分钟后执行）
                if ($item->tries >= 1 && strtotime($item->update_time) > strtotime('-1 minute')) {

                    return true;
                }
                // 任务执行中锁：走 redis，存在则跳过，避免并发重复执行
                $lockKey = 'human:video_task:running:' . $item->task_id;
                $redis = Cache::store('concurrent_redis');
                if ($redis->has($lockKey)) {
                    return true;
                }
                $redis->set($lockKey, time(), 300);
                try {
                    $tries = $item->tries;
                    //step1 形象：优先按 task_id 查（含软删），避免唯一键 (model_version, task_id) 重复插入
                    $anchor = self::findOrCreateHumanAnchor($item);
                    if ($anchor === null) {
                        return true;
                    }

                    if ($anchor->anchor_id == ""){
                        switch ($item->model_version) {
                            case 1:
                                $scene = self::AVATAR_TRAINING;
                                break;
                            case 4:
                                $scene = self::AVATAR_TRAINING_YM;
                                break;
                            case 6:
                                $scene = self::AVATAR_TRAINING_YMT;
                                break;
                            case 7:
                                $scene = self::AVATAR_TRAINING_CHANJING;
                                break;
                            default:
                                $scene = self::AVATAR_TRAINING_PRO;
                                break;
                        }
                        //请求形象接口
                        $response = self::requestUrl([
                            'name' => $anchor->name,
                            'gender' => $anchor->gender,
                            'video_url' => $anchor->url,
                        ], $scene, $item->user_id, $item->task_id);
                        if (empty($response['id'])) {
                            Log::channel('human')->write(
                                '形象创建失败: task_id=' . $item->task_id .
                                ', user_id=' . $item->user_id .
                                ', model_version=' . $item->model_version .
                                ', scene=' . $scene .
                                ', response=' . json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                            );
                            $item->remark = $response['message'] ?? '形象创建失败';
                            $item->save();
                            message($item->remark);
                        }

                        if($item->model_version == 1 && $response['status'] == 'completed'){
                            $anchor->status = 1;
                        }

                        if (in_array($item->model_version,[2,4,6])) {

                            $anchor->status = 1;
                        }

                        $anchor->anchor_id = $response['id'];
                        $anchor->save();

                        // 保存形象id
                        $item->anchor_id = $anchor->anchor_id;
                        $item->save();
                    }
                    // 形象还没有训练完成
                    if ($anchor->status != 1) {

                        return true;
                    }
                    // 文案驱动
                    if ($item->audio_type == 1) {
                        //step2 音色：优先按 task_id 查（含软删），避免唯一键重复插入
                        $voiceResult = self::findOrCreateHumanVoice($item);
                        if ($voiceResult === null) {
                            return true;
                        }
                        $voice = $voiceResult['voice'];
                        $voiceres = $voiceResult['voiceres'];


                        // 如果没有训练，请求训练
                        if ($voice->voice_id == "" && !$voiceres) {
                            switch ($item->model_version) {
                                case 1:
                                    $scene = self::VOICE_TRAINING;
                                    break;
                                case 2:
                                    $scene = self::VOICE_TRAINING_PRO;
                                    break;
                                case 4:
                                    $scene = self::VOICE_TRAINING_YM;
                                    $item->upload_video_url = FileService::getFileUrl($item->upload_video_url);
                                    break;
                                case 6:
                                    $scene = self::VOICE_TRAINING_YMT;
                                    $item->upload_video_url = FileService::getFileUrl($item->upload_video_url);
                                    break;
                                case 7:
                                    $scene = self::VOICE_TRAINING_CHANJING;
                                    break;
                                default:
                                    $scene = self::VOICE_TRAINING_PRO;
                                    break;
                            }
                            $response = self::requestUrl([
                                'name' => $voice->name,
                                'gender' => $voice->gender,
                                'is_video' => true,
                                'audio_url' => $item->upload_video_url
                            ], $scene, $item->user_id, $item->task_id);
                            if (empty($response['id'])) {
                                $item->remark = $response['message'] ?? '音色创建失败';
                                $item->save();
                                message('音色创建失败');
                            }

                            if ($item->model_version == 2) {

                                $voice->status = 1;
                            }

                            $voice->voice_id = $response['id'];
                            $voice->save();

                            $item->voice_id = $response['id'];
                            $item->save();
                            if(in_array($item->model_version,[4,6])){
                                $humantask = HumanTask::where([
                                    'user_id'=> $item['user_id'],
                                    'video_task_id' => $item->id,
                                    'task_id' => $item->task_id,
                                    'type' => 2,
                                    'model_version' => $item->model_version,
                                ])->findOrEmpty();

                                // 如果音色不存在，则创建音色
                                if ($humantask->isEmpty()) {

                                    HumanTask::create([
                                        'user_id' => $item['user_id'],
                                        'video_task_id' => $item->id,
                                        'task_id' => $item->task_id,
                                        'model_version' => $item->model_version,
                                        'data_id'=> $response['id'],
                                        'type' => 2,
                                    ]);

                                    $item->tries = 6;
                                    $item->save();
                                }
                            }
                        }
                        // 音色还没有训练完成
                        if ($voice->status != 1 && !$voiceres) {

                            return true;
                        }
                        if ($item->model_version == 7) {

                            $scene = self::VIDEO_TRAINING_CHANJING;
                            $response = self::requestUrl([
                                'name'      => $item->name,
                                'msg'       => $item->msg,
                                'width'     => $item->width,
                                'height'    => $item->height,
                                'avatar_id' => $item->anchor_id,
                                'voice_id'  => $item->voice_id,
                                'video_url' => $item->upload_video_url,
                                'audio_url' => $item->audio_url
                            ], $scene, $item->user_id, $item->task_id);
                            // Log::write( $item->task_id .'高级版视频合成' . json_encode($response));
                            if (empty($response['id'])) {
                                $item->remark = $response['message'] ?? '视频创建失败';
                                $item->save();
                                message('视频创建失败');
                            }
                            $item->voice_name = $item->voice_name ? $item->voice_name : $item->name;
                            $item->result_id = $response['id'];
                            $item->save();
                            return ;
                        }
                        //step3 音频：优先按 task_id 查（含软删），避免唯一键重复插入
                        $audio = self::findOrCreateHumanAudio($item, $voice->voice_id);
                        if ($audio === null) {
                            return true;
                        }

                        // 如果没有训练，请求训练
                        if ($audio->audio_id == "") {
                            switch ($item->model_version) {
                                case 1:
                                    $scene = self::AUDIO_TRAINING;
                                    break;
                                case 2:
                                    $scene = self::AUDIO_TRAINING_PRO;
                                    break;
                                case 4:
                                    $scene = self::AUDIO_TRAINING_YM;
                                    break;
                                case 6:
                                    $scene = self::AUDIO_TRAINING_YMT;
                                    break;
                                default:
                                    $scene = self::AUDIO_TRAINING_PRO;
                                    break;
                            }
                            // 请求合成音频
                            $response = self::requestUrl([
                                'msg' => $item->msg,
                                'voice_id' => $voice->voice_id
                            ], $scene, $item->user_id, $item->task_id);
                            //      Log::write( $item->task_id .'高级版音频合成' . json_encode($response));
                            if ($item->model_version == 2) {

                                if (empty($response['url'])) {

                                    message('音频创建失败');
                                }

                                $audio->audio_id = uniqid();
                                $audio->url = FileService::downloadFileBySource($response['url'], 'audio');
                                $audio->status = 1;
                                $audio->save();
                            }  elseif(in_array($item->model_version,[4,6])){
                                if (empty($response['id'])) {

                                    message('音频创建失败');
                                }

                                $audio->audio_id = $response['id'];
                                $audio->status = 0;
                                $audio->save();
                                $humantask = HumanTask::where([
                                    'task_id' => $item->task_id,
                                    'video_task_id' => $item->id,
                                    'model_version' => $item->model_version,
                                    'type' => 3,
                                    'user_id'=> $item['user_id'],
                                ])->findOrEmpty();

                                // 如果声音不存在，则创建
                                if ($humantask->isEmpty()) {

                                    HumanTask::create([
                                        'task_id' => $item->task_id,
                                        'video_task_id' => $item->id,
                                        'model_version' => $item->model_version,
                                        'data_id'=> $response['id'],
                                        'type' => 3,
                                        'user_id' => $item['user_id']
                                    ]);

                                    $item->tries = 6;
                                    $item->save();
                                }
                            }else {

                                if (empty($response['id'])) {

                                    message('音频创建失败');
                                }

                                $audio->audio_id = $response['id'];
                                $audio->save();
                            }
                        }

                        // 音频还没有训练完成
                        if ($audio->status != 1) {

                            return true;
                        }

                        // 保存音频url
                        $item->audio_url = $audio->url;
                        $item->save();

                    }

                    //最终合成视频 有形象了，有音频了
                    if ($item->anchor_id != "" && $item->audio_url != "") {

                        switch ($item->model_version) {
                            case 1:
                                $scene = self::VIDEO_TRAINING;
                                break;
                            case 2:
                                $scene = self::VIDEO_TRAINING_PRO;
                                break;
                            case 4:
                                $scene = self::VIDEO_TRAINING_YM;
                                break;
                            case 6:
                                $scene = self::VIDEO_TRAINING_YMT;
                                break;
                            case 7:
                                $scene = self::VIDEO_TRAINING_CHANJING;
                                break;
                            default:
                                $scene = self::VIDEO_TRAINING_PRO;
                                break;
                        }

                        $response = self::requestUrl([
                            'name'      => $item->name,
                            'avatar_id' => $item->anchor_id,
                            'video_url' => $item->upload_video_url,
                            'audio_url' => $item->audio_url,
                            'msg'       => $item->msg,
                            'width'     => $item->width,
                            'height'    => $item->height,
                        ], $scene, $item->user_id, $item->task_id);
                        // Log::write( $item->task_id .'高级版视频合成' . json_encode($response));
                        if (empty($response['id'])) {

                            message('视频创建失败');
                        }

                        $item->result_id = $response['id'];
                        $item->save();
                    }

                    return true;
                } catch (\think\exception\HttpResponseException $e) {
                    $item->tries = $tries + 1;
                    $item->save();
                    //失败3次 更新任务失败
                    if ($item->tries >= 3) {
                        $remark = $e->getResponse()->getData()['msg'] ?? '';
                        self::updateFailTask($item->task_id, $remark);
                    }
                    return true;
                } catch (\Throwable $e) {
                    // 单任务异常隔离，避免中断后续任务（如唯一键冲突、DB异常等）
                    Log::channel('human')->write(
                        '数字人单任务错误: task_id=' . ($item->task_id ?? '') .
                        ', msg=' . $e->getMessage()
                    );
                    try {
                        $item->tries = ($tries ?? $item->tries) + 1;
                        $item->remark = mb_substr($e->getMessage(), 0, 200);
                        $item->save();
                        if ($item->tries >= 3) {
                            self::updateFailTask($item->task_id, $item->remark);
                        }
                    } catch (\Throwable $inner) {
                        Log::channel('human')->write('数字人单任务状态更新失败:'.$inner->getMessage());
                    }
                    return true;
                } finally {
                    Cache::store('concurrent_redis')->delete($lockKey);
                }
            });
        } catch (\Exception $e) {
            Log::channel('human')->write('数字人错误:'.$e->getMessage());
            return false;
        }
        return true;
    }

    /**
     * 查找或创建形象记录（含软删恢复），避免 (model_version, task_id) 唯一键冲突
     */
    private static function findOrCreateHumanAnchor($item)
    {
        // 1) 任务已有 anchor_id：按业务 id 查
        if ($item->anchor_id !== '' && $item->anchor_id !== null) {
            $anchor = HumanAnchor::where('user_id', $item['user_id'])
                ->where('model_version', $item['model_version'])
                ->where('anchor_id', $item->anchor_id)
                ->findOrEmpty();
            if (!$anchor->isEmpty()) {
                return $anchor;
            }
        }

        // 2) 按唯一键查（含软删）
        $anchor = HumanAnchor::withTrashed()
            ->where('model_version', $item->model_version)
            ->where('task_id', $item->task_id)
            ->findOrEmpty();

        if (!$anchor->isEmpty()) {
            if (!empty($anchor->delete_time)) {
                $anchor->restore();
            }
            // 补齐可能缺失的字段
            $needSave = false;
            if ($anchor->user_id != $item['user_id']) {
                $anchor->user_id = $item['user_id'];
                $needSave = true;
            }
            if ($needSave) {
                $anchor->save();
            }
            return $anchor;
        }

        // 3) 创建；并发冲突时再查一次
        // 任务已带可用 anchor_id（如 type5 公共/已克隆形象）时直接落为完成，避免重复训练卡住合成
        try {
            $createData = [
                'task_id' => $item->task_id,
                'model_version' => $item->model_version,
                'height' => $item->height,
                'width' => $item->width,
                'name' => $item->anchor_name,
                'gender' => $item->gender,
                'status' => 0,
                'pic' => $item->pic,
                'url' => $item->upload_video_url,
                'user_id' => $item['user_id'],
            ];
            $existingAnchorId = trim((string)($item->anchor_id ?? ''));
            if ($existingAnchorId !== '') {
                $createData['anchor_id'] = $existingAnchorId;
                $createData['status'] = 1;
            }
            return HumanAnchor::create($createData);
        } catch (\Throwable $e) {
            if (strpos($e->getMessage(), 'Duplicate entry') === false && strpos($e->getMessage(), '1062') === false) {
                throw $e;
            }
            $anchor = HumanAnchor::withTrashed()
                ->where('model_version', $item->model_version)
                ->where('task_id', $item->task_id)
                ->findOrEmpty();
            if ($anchor->isEmpty()) {
                Log::channel('human')->write('形象唯一键冲突后仍未找到: task_id=' . $item->task_id);
                return null;
            }
            if (!empty($anchor->delete_time)) {
                $anchor->restore();
            }
            // 冲突恢复后若任务已有 anchor_id，补齐以免继续卡在训练
            $existingAnchorId = trim((string)($item->anchor_id ?? ''));
            if ($existingAnchorId !== '' && trim((string)($anchor->anchor_id ?? '')) === '') {
                $anchor->anchor_id = $existingAnchorId;
                $anchor->status = 1;
                $anchor->save();
            }
            return $anchor;
        }
    }

    /**
     * 查找或创建音色记录（含软删恢复）
     * @return array{voice: mixed, voiceres: bool}|null
     */
    private static function findOrCreateHumanVoice($item)
    {
        $BuiltInVoice = HumanVoice::getBuiltInVoiceList($item->model_version);
        // 内置音色：无需落库训练
        if ($item->voice_id !== '' && $item->voice_id !== null && in_array($item->voice_id, $BuiltInVoice)) {
            $voice = HumanVoice::where('user_id', $item['user_id'])
                ->where('model_version', $item['model_version'])
                ->where('voice_id', $item->voice_id)
                ->findOrEmpty();
            if ($voice->isEmpty()) {
                $voice = new HumanVoice();
                $voice->voice_id = $item->voice_id;
                $voice->status = 1;
            }
            return ['voice' => $voice, 'voiceres' => true];
        }

        // 1) 已有 voice_id：按业务 id 查
        if ($item->voice_id !== '' && $item->voice_id !== null) {
            $voice = HumanVoice::where('user_id', $item['user_id'])
                ->where('model_version', $item['model_version'])
                ->where('voice_id', $item->voice_id)
                ->findOrEmpty();
            if (!$voice->isEmpty()) {
                return ['voice' => $voice, 'voiceres' => false];
            }
        }

        // 2) 按唯一键查（含软删）
        $voice = HumanVoice::withTrashed()
            ->where('model_version', $item->model_version)
            ->where('task_id', $item->task_id)
            ->findOrEmpty();

        if (!$voice->isEmpty()) {
            if (!empty($voice->delete_time)) {
                $voice->restore();
            }
            return ['voice' => $voice, 'voiceres' => false];
        }

        // 3) 蝉镜视频原音：同一形象视频已在克隆或已克隆完成时复用，避免同批任务各克隆一份
        if ((int)$item->model_version === 7
            && ($item->voice_id === '' || $item->voice_id === null)
            && !empty($item->upload_video_url)
        ) {
            $sibling = HumanVoice::where('user_id', $item['user_id'])
                ->where('model_version', 7)
                ->where('voice_urls', $item->upload_video_url)
                ->where('voice_id', '<>', '')
                ->whereIn('status', [0, 1])
                ->order('id', 'desc')
                ->findOrEmpty();
            if (!$sibling->isEmpty()) {
                // 还在训练中，等下一轮，别再发一次克隆请求
                if ((int)$sibling->status !== 1) {
                    return null;
                }
                $item->voice_id = $sibling->voice_id;
                $item->voice_name = $item->voice_name ?: $sibling->name;
                $item->save();
                return ['voice' => $sibling, 'voiceres' => true];
            }
        }

        // 4) 创建；并发冲突时再查一次
        try {
            $voice = HumanVoice::create([
                'task_id' => $item->task_id,
                'model_version' => $item->model_version,
                'name' => $item->voice_name ? $item->voice_name : $item->name,
                'gender' => $item->gender,
                'voice_urls' => $item->upload_video_url,
                'user_id' => $item['user_id']
            ]);
            return ['voice' => $voice, 'voiceres' => false];
        } catch (\Throwable $e) {
            if (strpos($e->getMessage(), 'Duplicate entry') === false && strpos($e->getMessage(), '1062') === false) {
                throw $e;
            }
            $voice = HumanVoice::withTrashed()
                ->where('model_version', $item->model_version)
                ->where('task_id', $item->task_id)
                ->findOrEmpty();
            if ($voice->isEmpty()) {
                Log::channel('human')->write('音色唯一键冲突后仍未找到: task_id=' . $item->task_id);
                return null;
            }
            if (!empty($voice->delete_time)) {
                $voice->restore();
            }
            return ['voice' => $voice, 'voiceres' => false];
        }
    }

    /**
     * 查找或创建音频记录（含软删恢复）
     */
    private static function findOrCreateHumanAudio($item, $voiceId)
    {
        $audio = HumanAudio::withTrashed()
            ->where('user_id', $item['user_id'])
            ->where('task_id', $item->task_id)
            ->findOrEmpty();

        if (!$audio->isEmpty()) {
            if (!empty($audio->delete_time)) {
                $audio->restore();
            }
            return $audio;
        }

        // 再按唯一键兜底（不同 user 同 task 极少见，但唯一键不含 user_id）
        $audio = HumanAudio::withTrashed()
            ->where('model_version', $item->model_version)
            ->where('task_id', $item->task_id)
            ->findOrEmpty();
        if (!$audio->isEmpty()) {
            if (!empty($audio->delete_time)) {
                $audio->restore();
            }
            return $audio;
        }

        try {
            return HumanAudio::create([
                'user_id' => $item['user_id'],
                'task_id' => $item->task_id,
                'model_version' => $item->model_version,
                'name' => $item->name,
                'msg' => $item->msg,
                'voice_id' => $voiceId
            ]);
        } catch (\Throwable $e) {
            if (strpos($e->getMessage(), 'Duplicate entry') === false && strpos($e->getMessage(), '1062') === false) {
                throw $e;
            }
            $audio = HumanAudio::withTrashed()
                ->where('model_version', $item->model_version)
                ->where('task_id', $item->task_id)
                ->findOrEmpty();
            if ($audio->isEmpty()) {
                Log::channel('human')->write('音频唯一键冲突后仍未找到: task_id=' . $item->task_id);
                return null;
            }
            if (!empty($audio->delete_time)) {
                $audio->restore();
            }
            return $audio;
        }
    }


    /**
     * @desc 删除失败任务
     * @param string $taskId
     * @param string $remark
     * @return void
     * @date 2024/10/2 10:43
     * @author dagouzi
     */
    private static function updateFailTask(string $taskId, string $remark): void
    {
        //更新音频失败任务, status=0,2
        HumanAudio::where('task_id', $taskId)->where('status', 0)->update([
            'status' => 2,
        ]);

        //更新音色失败任务, status=0,2
        HumanVoice::where('task_id', $taskId)->where('status', 0)->update([
            'status' => 2,
        ]);

        //更新形象失败任务, status=0,2
        HumanAnchor::where('task_id', $taskId)->where('status', 0)->update([
            'status' => 2,
        ]);

        //更新视频失败任务, status=0,2
        HumanVideoTask::where('task_id', $taskId)->where('status', 0)->update([
            'status' => 2,
            'remark' => $remark
        ]);

        // type5 蝉镜桥接任务需同步失败态，避免列表一直「合成中」
        self::syncType5BridgeAfterHumanUpdate($taskId);
    }

    /**
     * human 状态变更后同步 type5 蝉镜桥接（成功/失败）
     */
    private static function syncType5BridgeAfterHumanUpdate(string $taskId): void
    {
        try {
            $human = HumanVideoTask::where('task_id', $taskId)->where('model_version', 7)->find();
            if (!$human) {
                return;
            }
            ShanjianVideoTaskLogic::syncType5BridgeFromChanjing($human);
        } catch (\Throwable $e) {
            Log::channel('shanjiannotice')->write(
                '蝉镜桥接回写失败 task_id=' . $taskId . ' err=' . $e->getMessage()
            );
        }
    }

    /**
     * @desc 超时任务
     * @param $taskId
     * @return void
     * @date 2024/10/2 10:43
     * @author dagouzi
     */
    private static function setTimeoutTask(string $taskId): void
    {
        $item = HumanVideoTask::where('task_id', $taskId)->findOrEmpty()->toArray();

        // 任务超时  
        $Audio = HumanAudio::where('task_id', $taskId)->whereIn('status', 0)->update(['status' => 2]);
        if ($Audio) {
            switch ($item['model_version'])
            {
                case  1:
                    $scene = 'human_audio';
                    break;
                case  2:
                    $scene = 'human_audio_pro';
                    break;
                case  4:
                    $scene = 'human_audio_ym';
                    break;
                case  6:
                    $scene = 'human_audio_ymt';
                    break;
                default:
                    $scene = 'human_audio';
                    break;
            }
            self::refundTokens($item['user_id'], $item['audio_id'], $item['task_id'], $scene);
        }

        $Voice =  HumanVoice::where('task_id', $taskId)->whereIn('status', 0)->update(['status' => 2]);
        if ($Voice) {
            switch ($item['model_version'])
            {
                case  1:
                    $scene = 'human_voice';
                    break;
                case  2:
                    $scene = 'human_video_pro';
                    break;
                case  4:
                    $scene = 'human_video_ym';
                    break;
                case  6:
                    $scene = 'human_video_ymt';
                    break;
                case  7:
                    $scene = 'human_voice_chanjing';
                    break;     
                default:
                    $scene = 'human_video';
                    break;
            }
            self::refundTokens($item['user_id'], $item['voice_id'], $item['task_id'], $scene);

        }

        $Anchor = HumanAnchor::where('task_id', $taskId)->whereIn('status', 0)->update(['status' => 2]);


        $Video = HumanVideoTask::where('task_id', $taskId)->whereIn('status', 0)->update(['status' => 2, 'remark' => '创作超时']);
        if (!$Audio && !$Voice && !$Anchor && $Video) {
            switch ($item['model_version'])
            {
                case  1:
                    $scene = 'human_video';
                    break;
                case  2:
                    $scene = 'human_video_pro';
                    break;
                case  4:
                    $scene = 'human_video_ym';
                    break;
                case  6:
                    $scene = 'human_video_ymt';
                    break;
                default:
                    $scene = 'human_video';
                    break;
            }
            self::refundTokens($item['user_id'], $item['result_id'], $item['task_id'], $scene);

        }

        // 超时失败也要同步 type5 桥接，否则列表永久「合成中」
        if ($Video) {
            self::syncType5BridgeAfterHumanUpdate($taskId);
        }

    }

    public static function voiceCron(){
        HumanVoice::where('status', 0)
        ->where('model_version', 7)
        ->where('create_time', '<=', strtotime('-60 minutes'))
        ->order('id', 'desc')
        ->limit(5)
        ->select()
        ->each(function ($item) {
            HumanVoice::where('id', $item['id'])->where('model_version', 7)->whereIn('status', 0)->update(['status' => 2, 'remark' => '创作超时']);
            self::refundTokens($item['user_id'], $item['voice_id'], $item['task_id'], 'human_voice_chanjing');
        });
    }

    /**
     * 请求上游接口与计费
     * @param array $request
     * @param string $scene
     * @param int $userId
     * @param string $taskId
     * @return array
     * @throws \Exception
     */
    private static function requestUrl(array $request, string $scene, int $userId, string $taskId): array
    {
        if ($scene === self::AVATAR_TRAINING_CHANJING) {
            $durationError = ChanjingAnchorVideoValidator::validate((string)($request['video_url'] ?? ''));
            if ($durationError !== null) {
                return ['message' => $durationError];
            }
        }

        $requestService = \app\common\service\ToolsService::Human();

        [$tokenScene, $tokenCode] = match ($scene) {
            self::AUDIO_TRAINING => ['human_audio', AccountLogEnum::TOKENS_DEC_HUMAN_AUDIO],
            self::AVATAR_TRAINING => ['human_avatar', AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR],
            self::VOICE_TRAINING => ['human_voice', AccountLogEnum::TOKENS_DEC_HUMAN_VOICE],
            self::VIDEO_TRAINING => ['human_video', AccountLogEnum::TOKENS_DEC_HUMAN_VIDEO],
            self::HUMAN_COPYWRITING => ['human_copywriting', AccountLogEnum::TOKENS_DEC_HUMAN_COPYWRITING],
            self::AUDIO_TRAINING_PRO => ['human_audio_pro', AccountLogEnum::TOKENS_DEC_HUMAN_AUDIO_PRO],
            self::AVATAR_TRAINING_PRO => ['human_avatar_pro', AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_PRO],
            self::VOICE_TRAINING_PRO => ['human_voice_pro', AccountLogEnum::TOKENS_DEC_HUMAN_VOICE_PRO],
            self::VIDEO_TRAINING_PRO => ['human_video_pro', AccountLogEnum::TOKENS_DEC_HUMAN_VIDEO_PRO],
            self::AUDIO_TRAINING_YM => ['human_audio_ym', AccountLogEnum::TOKENS_DEC_HUMAN_AUDIO_YM],
            self::AVATAR_TRAINING_YM => ['human_avatar_ym', AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_YM],
            self::VOICE_TRAINING_YM => ['human_voice_ym', AccountLogEnum::TOKENS_DEC_HUMAN_VOICE_YM],
            self::VIDEO_TRAINING_YM => ['human_video_ym', AccountLogEnum::TOKENS_DEC_HUMAN_VIDEO_YM],
            self::AUDIO_TRAINING_YMT => ['human_audio_ymt', AccountLogEnum::TOKENS_DEC_HUMAN_AUDIO_YMT],
            self::AVATAR_TRAINING_YMT => ['human_avatar_ymt', AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_YMT],
            self::VOICE_TRAINING_YMT => ['human_voice_ymt', AccountLogEnum::TOKENS_DEC_HUMAN_VOICE_YMT],
            self::VIDEO_TRAINING_YMT => ['human_video_ymt', AccountLogEnum::TOKENS_DEC_HUMAN_VIDEO_YMT],
            self::AVATAR_TRAINING_CHANJING => ['human_avatar_chanjing', AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_CHANJING],
            self::VOICE_TRAINING_CHANJING => ['human_voice_chanjing', AccountLogEnum::TOKENS_DEC_HUMAN_VOICE_CHANJING],
            self::AUDIO_TRAINING_CHANJING => ['human_audio_chanjing', AccountLogEnum::TOKENS_DEC_HUMAN_AUDIO_CHANJING],
            self::VIDEO_TRAINING_CHANJING => ['human_video_chanjing', AccountLogEnum::TOKENS_DEC_HUMAN_VIDEO_CHANJING],
        };

        //计费
        $unit = TokenLogService::checkToken($userId, $tokenScene);

        // 添加辅助参数
        $request['task_id'] = $taskId;
        $request['user_id'] = $userId;
        $request['now'] = time();
        switch ($scene) {

            case self::AVATAR_TRAINING:

                $response = $requestService->avatarTraining($request);
                break;

            case self::VOICE_TRAINING:

                $response = $requestService->voiceTraining($request);
                break;

            case self::AUDIO_TRAINING:

                $response = $requestService->audioTraining($request);
                break;

            case self::VIDEO_TRAINING:

                $response = $requestService->videoTraining($request);
                break;
            case self::HUMAN_COPYWRITING:

                $response = $requestService->copywritingCreate($request);
                break;
            case self::AVATAR_TRAINING_PRO:

                $response = $requestService->avatarTrainingPro($request);
                break;
            case self::VOICE_TRAINING_PRO:

                $response = $requestService->voiceTrainingPro($request);
                break;
            case self::AUDIO_TRAINING_PRO:

                $response = $requestService->audioTrainingPro($request);
                break;
            case self::VIDEO_TRAINING_PRO:

                $response = $requestService->videoTrainingPro($request);
                break;

            case self::AVATAR_TRAINING_YM:
                $response = $requestService->avatarTrainingYm($request);
                break;
            case self::VOICE_TRAINING_YM:
                $response = $requestService->voiceTrainingYm($request);
                break;
            case self::AUDIO_TRAINING_YM:

                $response = $requestService->audioTrainingYm($request);

                break;
            case self::VIDEO_TRAINING_YM:
                $response = $requestService->videoTrainingYm($request);
                break;
            case self::AVATAR_TRAINING_YMT:
                $response = $requestService->avatarTrainingYmt($request);
                break;
            case self::VOICE_TRAINING_YMT:
                $response = $requestService->voiceTrainingYmt($request);
                break;
            case self::AUDIO_TRAINING_YMT:
                $response = $requestService->audioTrainingYmt($request);
                break;
            case self::VIDEO_TRAINING_YMT:
                $response = $requestService->videoTrainingYmt($request);
                break;
            case self::AVATAR_TRAINING_CHANJING:
                $response = $requestService->avatarTrainingChanjing($request);
                break;
            case self::VOICE_TRAINING_CHANJING:
                $response = $requestService->voiceTrainingChanjing($request);
                break;
            case self::AUDIO_TRAINING_CHANJING:
                $response = $requestService->audioTrainingChanjing($request);
                break;
            case self::VIDEO_TRAINING_CHANJING:
                $response = $requestService->videoTrainingChanjing($request);
                break;

            default:
        }
        //成功响应，需要扣费
        if (isset($response['code']) && $response['code'] == 10000) {

            $points = $unit;

            if ($points > 0) {

                $extra = ['算力单价' => $unit, '实际消耗算力' => $points];

                //合成视频按时长扣费
                if (in_array($scene, [
                    self::AUDIO_TRAINING, self::VIDEO_TRAINING,
                    self::AUDIO_TRAINING_PRO, self::VIDEO_TRAINING_PRO,
                    self::AUDIO_TRAINING_YM, self::VIDEO_TRAINING_YM,
                    self::AUDIO_TRAINING_YMT, self::VIDEO_TRAINING_YMT,
                    self::AUDIO_TRAINING_CHANJING, self::VIDEO_TRAINING_CHANJING
                ])) {

                    $duration = $response['data']['duration'] ?? 1;

                    $points = round($duration * $unit,2);

                    $extra = ['音视频时长' => $duration, '算力单价' => $unit, '实际消耗算力' => $points];
                }

                //token扣除
                User::userTokensChange($userId, $points);

                //记录日志
                AccountLogLogic::recordUserTokensLog(true, $userId, $tokenCode, $points, $taskId, $extra);
            }
        }

        return $response['data'] ?? [];
    }

    /**
     * 请求上游接口与计费
     * @param array $request
     * @param string $scene
     * @param int $userId
     * @param string $taskId
     * @return array
     * @throws \Exception
     */

    private static function tokeOutToken(string $scene, int $userId, string $taskId, string $id ,  $type = 0, $response = []): bool
    {

        $requestService = \app\common\service\ToolsService::Human();

        [$tokenScene, $tokenCode] = match ($scene) {
            self::AUDIO_TRAINING_YM => ['human_audio_ym', AccountLogEnum::TOKENS_DEC_HUMAN_AUDIO_YM],
            self::VOICE_TRAINING_YM => ['human_voice_ym', AccountLogEnum::TOKENS_DEC_HUMAN_VOICE_YM],
            self::VIDEO_TRAINING_YM => ['human_video_ym', AccountLogEnum::TOKENS_DEC_HUMAN_VIDEO_YM],
        };

        //计费
        $unit = TokenLogService::checkToken($userId, $tokenScene);

        // 添加辅助参数
        $request['task_id'] = $taskId;
        $request['user_id'] = $userId;
        $request['id'] = $id;
        $request['type'] = $type;
        $request['now'] = time();

        if($response == []){
            switch ($scene) {

                case self::VOICE_TRAINING_YM:
                    $response = $requestService->detailYm($request);
                    break;
                case self::AUDIO_TRAINING_YM:
                    $response = $requestService->detailYm($request);
                    break;
                case self::VIDEO_TRAINING_YM:
                    $response = $requestService->detailYm($request);
                    break;
                default:
            }
        }

        //成功响应，需要扣费
        if (isset($response['code']) && $response['code'] == 10000) {
            if($scene == self::VIDEO_TRAINING_YM){
                $response['data']['status'] = $response['data']['task_status'] ?? 0;
            }

            $points = $unit;
            if ($points > 0 && $response['data']['status'] == 3) {
                $extra = [];
                //合成视频按时长扣费
                if (in_array($scene, [
                    self::AUDIO_TRAINING_YM, self::VIDEO_TRAINING_YM
                ])) {

                    $duration = $response['data']['duration'] ?? 1;
                    $points = round($duration * $unit,2);
                    $extra = ['音视频时长' => $duration, '算力单价' => $unit, '实际消耗算力' => $points];
                }

                //token扣除
                User::userTokensChange($userId, $points);
                //记录日志
                AccountLogLogic::recordUserTokensLog(true, $userId, $tokenCode, $points, $taskId, $extra);
            }
            return true;

        }

        return false;
    }

    /**
     * 保存base64文件
     */
    public static function saveBase64File(string $base64String, string $type)
    {

        $typePath = match ($type) {
            'avatar' => 'images',
            'audio' => 'audio',
            'video' => 'video',
        };

        $savePath = public_path('uploads/' . $typePath . '/' . date('Ymd'));

        // 检查保存路径是否存在，不存在则创建
        if (!is_dir($savePath)) {

            mkdir($savePath, 0777, true);
        }

        // 获取 MIME 类型和 Base64 数据
        if (preg_match('/^data:image\/(\w+);base64,/', $base64String, $matches)) {
            $mimeType = $matches[1]; // 获取 MIME 类型（如 png、jpeg、gif 等）
            $base64String = substr($base64String, strpos($base64String, ',') + 1); // 移除 Base64 前缀
        } else {
            return "";
        }

        // 检查支持的 MIME 类型并获取对应的文件后缀
        $extensionMap = [
            // 视频类型
            'mp4' => '.mp4',
            'avi' => '.avi',
            'mov' => '.mov',
            'wmv' => '.wmv',
            'flv' => '.flv',
            'mkv' => '.mkv',
            // 音频类型
            'mp3' => '.mp3',
            'wav' => '.wav',
            'aac' => '.aac',
            'ogg' => '.ogg',
            'flac' => '.flac',
            // 图片类型
            'png' => '.png',
            'jpeg' => '.jpg',
            'jpg' => '.jpg',
            'gif' => '.gif',
            'bmp' => '.bmp',
            'webp' => '.webp'
        ];

        $fileExtension = $extensionMap[$mimeType] ?? '.bin'; // 未知类型默认为 .bin

        // 解码 Base64 数据
        $imageData = base64_decode($base64String);

        // 检查解码是否成功
        if ($imageData === false) {

            return "";
        }

        $finalFileName = generate_unique_task_id() . $fileExtension;

        // 保存图片到文件
        $filePath = $savePath . $finalFileName;

        if (file_put_contents($filePath, $imageData)) {

            return FileService::getFileUrl(str_replace(public_path(), '', $filePath));
        } else {

            return "";
        }
    }

    public static function copywriting($data){

        $keywords = (string)($data['keywords'] ?? '');
        $number = $data['number'] ?? '';
        if (empty($keywords)  || empty($number)) {
            message('参数错误');
        }
        $keywords = CopyGuard::appendToKeywords($keywords);

        $taskId = generate_unique_task_id();
        $request = [
            'keywords' => $keywords,
            'number' => $number,
        ];
        $scene = self::HUMAN_COPYWRITING;

        $result = self::requestUrl($request, $scene, self::$uid, $taskId);
        if (!empty($result) && isset($result['content'])) {
            // ─── 文案质量校验：英文缺空格 / 外文乱码 ───
            // 仅对数组型 content 校验，字符串型原样透传：sanitizeArray 的 array 类型约束
            // 对字符串会抛 TypeError（\Error），catch(\Exception) 接不住会直接炸流程。
            if (is_array($result['content'])) {
                $sanitized = \app\common\service\TextQualityValidator::sanitizeArray($result['content']);
                $result['content'] = CopyGuard::sanitizeValue($sanitized['content']);
                if (!empty($sanitized['warnings'])) {
                    $result['warnings'] = $sanitized['warnings'];
                }
            } elseif (is_string($result['content'])) {
                $result['content'] = CopyGuard::sanitizeText($result['content']);
            }
            self::$returnData = $result;
        } else {
            self::setError('生成失败');
            return false;
        }
        return true;
    }


    public static function getVideoThumbnailFromUrl($videoUrl, $time = '00:00:01')
    {
        try {
            // 生成缩略图保存路径
            $dirPath = public_path() . 'uploads/images/' . date('Ymd') . '/';
            $thumbnailname = date('YmdHis') . substr(md5($videoUrl), 0, 5)
                . str_pad(rand(0, 9999), 4, '0', STR_PAD_LEFT) . '.jpg';
            $thumbnailPath = $dirPath . $thumbnailname;
            // 检查文件夹是否存在，不存在则创建
            if (!file_exists($dirPath)) {
                mkdir($dirPath, 0777, true); // 0777 是权限模式，true 表示递归创建
            }
// 构建 FFmpeg 命令，直接使用视频的 URL
            $command = "ffmpeg6 -i " . escapeshellarg($videoUrl) . " -ss " . escapeshellarg($time) . " -vframes 1 " . escapeshellarg($thumbnailPath) . " 2>&1";
// 执行命令
            $output = shell_exec($command);
// 检查是否成功生成缩略图
            if (file_exists($thumbnailPath)) {
                return 'uploads/images/' . date('Ymd') . '/' . $thumbnailname;
            } else {
                return false;
            }
        } catch (\Exception $e) {
            Log::write('获取图片任务失败11' . $e->getMessage());
            return false;
        }
    }


    public static function updateClipVideo(array $data): bool
    {

        //查询形象
        $model = HumanVideoTask::where('id', $data['id'])->where('task_id', $data['task_id'])->where('clip_status', 2)->find();
        if(empty($model)){
            self::setError('参数错误');
            return false;
        }

        if ($data['status'] == 4){
            AccountLogLogic::refundTaskOnce((int)$model['user_id'], (int)5101, (string)$data['task_id']);
        }
        $url = '';
        if($data['url'] != ''){
            $url = FileService::setFileUrl($data['url']);
        }
        HumanVideoTask::update([
            'id' => $data['id'],
            'clip_status' => $data['status'],
            'clip_result_url'=>$url
        ]);

        return true;
    }

    public static function updateTaskName($data){
        $model = HumanVideoTask::where('id', $data['id'])->where('user_id', self::$uid)->findOrEmpty();
        if ($model->isEmpty()) {

            self::setError('参数错误');
            return false;
        }
        $data['name'] = $data['name'] ?? '默认任务名称';
        HumanVideoTask::update([
            'id' => $data['id'],
            'name'=>$data['name']
        ]);
        return true;
    }

}
