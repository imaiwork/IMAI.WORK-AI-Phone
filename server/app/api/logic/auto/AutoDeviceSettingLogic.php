<?php

namespace app\api\logic\auto;

use app\api\logic\ApiLogic;
use app\api\logic\service\TokenLogService;
use app\api\logic\shanjian\ShanjianVideoSettingLogic;
use app\common\enum\DeviceEnum;
use app\common\enum\user\AccountLogEnum;
use app\common\logic\AccountLogLogic;
use app\common\model\aiPersona\AiPersonaSynthesisConfig;
use app\common\model\aiPersona\AiPersonaSynthesisCopywriting;
use app\common\model\auto\AutoDeviceConfig;
use app\common\model\auto\AutoDeviceSetting;
use app\common\model\auto\AutoNeedsAnalysis;
use app\common\model\hd\HdPuzzle;
use app\common\model\hd\HdPuzzleSetting;
use app\common\model\shanjian\ShanjianClipTemplate;
use app\common\model\shanjian\ShanjianVideoSetting;
use app\common\model\shanjian\ShanjianVideoTask;
use app\common\model\sv\SvDevice;
use app\common\model\sv\SvDeviceTask;
use app\common\model\sv\SvVideoSetting;
use app\common\model\sv\SvVideoTask;
use app\common\model\user\User;
use app\common\service\ai\OralCopySanitizer;
use app\common\service\CopyGuard;
use app\common\service\CopyToneGuard;
use app\common\service\UserDisplaySanitizer;
use Exception;
use think\facade\Db;

/**
 * 自动设备设置逻辑类
 * Class AutoDeviceSettingLogic
 * @package app\api\logic\auto
 */
class AutoDeviceSettingLogic extends ApiLogic
{
    const COPYWRITING_CREATE = 'copywritingCreate'; //文案创作
    const NEWS_MIXCUT_TITLE = 'newsMixcutTitle'; //新闻标题
    const COMBINED_PICTURE_TITLE = 'combinedPictureTitle'; //组合图片标题
    const COZE_COPYWRITING = 'cozeCopywriting'; //文案创作
    const COZE_COPYWRITING_SENIOR = 'cozeCopywritingSenior'; //文案创作-高级
    const TASK_STATUS_WAIT = 1; // 待执行
    const TASK_STATUS_RUNNING = 2; // 执行中
    const TASK_STATUS_FINISHED = 3; // 已完成

    /**
     * 新增自动设备设置
     * @param array $params 请求参数
     * @return bool
     */
    public static function addAutoDeviceSetting(array $params): bool
    {
        try {
            $params['user_id'] = self::$uid;
            $params['status'] = DeviceEnum::AUTO_CONFIG_STATUS_WAIT;

            $config = AutoDeviceConfig::field('device_code,video_theme,text_theme')->where('user_id', self::$uid)->where('device_code', $params['device_code'])->findOrEmpty();
            if ($config->isEmpty()) {
                throw new \Exception('当前设备未配置自动任务，请先配置自动任务');
            }
            if (empty($config->video_theme)) {
                throw new \Exception('当前设备自动任务视频主题不能为空');
            }
            if (empty($config->text_theme)) {
                throw new \Exception('当前设备自动任务文案主题不能为空');
            }
            $params['human_image'] = UserDisplaySanitizer::normalizeHumanImageForStorage($params['human_image'] ?? []);

            $find = AutoDeviceSetting::where('user_id', self::$uid)->where('device_code', $params['device_code'])->findOrEmpty();
            if (!$find->isEmpty()) {
                if ($find->status === DeviceEnum::AUTO_CONFIG_STATUS_RUNNING) {
                    throw new \Exception('当前设备自动任务正在执行中，请稍后再试');
                }
                $find->status = DeviceEnum::AUTO_CONFIG_STATUS_WAIT;
                $find->human_image = $params['human_image'];
                $find->clip_material = $params['clip_material'];
                $find->image_material = $params['image_material'];
                $find->video_theme = $config->video_theme;
                $find->text_theme = $config->text_theme;
                if (is_null($find->exec_date)) {
                    $find->exec_date = date('Y-m-d', strtotime('+1 day'));
                }
                $find->update_time = time();
                $find->save();

                $result = $find->toArray();
                $result['human_image'] = UserDisplaySanitizer::normalizeHumanImageForUser($result['human_image'] ?? []);
                self::$returnData = $result;
            } else {
                $params['video_theme'] = $config->video_theme;
                $params['text_theme'] = $config->text_theme;
                $params['create_time'] = time();
                $params['update_time'] = time();
                $params['execution_day'] = date('Y-m-d', time());
                $result = AutoDeviceSetting::create($params);
                $result = $result->toArray();
                $result['human_image'] = UserDisplaySanitizer::normalizeHumanImageForUser($result['human_image'] ?? []);
                self::$returnData = $result;
            }
            return true;
        } catch (\Throwable $th) {
            self::setError($th->getMessage());
            return false;
        }
    }

    /**
     * 更新自动设备设置
     * @param array $params 请求参数
     * @return bool
     */
    public static function updateAutoDeviceSetting(array $params): bool
    {
        try {
            if (!isset($params['id']) || empty($params['id'])) {
                self::setError('参数错误，缺少自动设备设置ID');
                return false;
            }

            $setting = AutoDeviceSetting::where('id', $params['id'])
                ->where('user_id', self::$uid)
                ->find();

            if (!$setting) {
                self::setError('自动设备设置不存在或无权限访问');
                return false;
            }

            $updateData = [];
            if (isset($params['type'])) {
                $updateData['type'] = $params['type'];
            }
            if (isset($params['device_config_id'])) {
                $updateData['device_config_id'] = $params['device_config_id'];
            }
            if (isset($params['device_code'])) {
                $updateData['device_code'] = $params['device_code'];
            }
            if (isset($params['human_image'])) {
                $updateData['human_image'] = UserDisplaySanitizer::normalizeHumanImageForStorage($params['human_image']);
            }
            if (isset($params['clip_material'])) {
                $updateData['clip_material'] = $params['clip_material'];
            }
            if (isset($params['image_material'])) {
                $updateData['image_material'] = $params['image_material'];
            }
            if (isset($params['video_theme'])) {
                $updateData['video_theme'] = $params['video_theme'];
            }
            if (isset($params['text_theme'])) {
                $updateData['text_theme'] = $params['text_theme'];
            }
            if (isset($params['status'])) {
                $updateData['status'] = $params['status'];
            }
            if (isset($params['execution_day'])) {
                $updateData['execution_day'] = $params['execution_day'];
            }
            if (isset($params['remark'])) {
                $updateData['remark'] = $params['remark'];
            }

            if (empty($updateData)) {
                self::setError('没有需要更新的数据');
                return false;
            }

            $setting->save($updateData);
            $result = $setting->refresh()->toArray();
            $result['human_image'] = UserDisplaySanitizer::normalizeHumanImageForUser($result['human_image'] ?? []);
            self::$returnData = $result;
            return true;
        } catch (Exception $e) {
            self::setError('更新自动设备设置异常：' . $e->getMessage());
            return false;
        }
    }

    /**
     * 删除自动设备设置
     * @param int $id 自动设备设置ID
     * @return bool
     */
    public static function deleteAutoDeviceSetting(int $id): bool
    {
        try {
            $setting = AutoDeviceSetting::where('id', $id)
                ->where('user_id', self::$uid)
                ->find();

            if (!$setting) {
                self::setError('自动设备设置不存在或无权限访问');
                return false;
            }

            if (!$setting->delete()) {
                self::setError('删除自动设备设置失败');
                return false;
            }

            return true;
        } catch (Exception $e) {
            self::setError('删除自动设备设置异常：' . $e->getMessage());
            return false;
        }
    }

    /**
     * 获取自动设备设置详情
     * @param array $params 请求参数
     * @return bool
     */
    public static function getAutoDeviceSettingDetail(array $params): bool
    {
        try {
            $find = AutoDeviceSetting::where('user_id', self::$uid)->where('device_code', $params['device_code'])->findOrEmpty();
            if (!$find->isEmpty()) {
                $result                       = $find->toArray();
                $result['human_image']        = UserDisplaySanitizer::normalizeHumanImageForUser($result['human_image'] ?? []);
                $imageMaterial = $find->image_material;
                if (!empty($imageMaterial)) {
                    if (!is_array($imageMaterial)) {
                        $imageMaterialArray = json_decode($imageMaterial, true) ?: [];
                    } else {
                        $imageMaterialArray = $imageMaterial;
                    }
                    $isOldFormat = false;
                    foreach ($imageMaterialArray as $item) {
                        if (is_string($item)) {
                            $isOldFormat = true;
                            break;
                        }
                    }
                    if ($isOldFormat) {
                        $newImageMaterial = [];
                        foreach ($imageMaterialArray as $url) {
                            $newImageMaterial[] = [
                                'type' => 'image',
                                'status' => '0',
                                'useNumber' => '0',
                                'cover' => $url,
                                'fileUrl' => $url,
                                'duration' => '2'
                            ];
                        }
                        $result['image_material'] = $newImageMaterial;
                    }
                }
                $clipMaterial =  $result['clip_material'] ?? '';
                if (!empty($clipMaterial)) {
                    if (!is_array($clipMaterial)) {
                        $clipMaterialArray = json_decode($clipMaterial, true) ?: [];
                    } else {
                        $clipMaterialArray = $clipMaterial;
                    }
                    $imageMaterials = [];
                    $newClipMaterials = [];
                    foreach ($clipMaterialArray as $item) {
                        if (isset($item['type']) && $item['type'] === 'image') {
                            $imageMaterials[] = [
                                'type' => 'image',
                                'status' =>  $item['status'] ?? '0',
                                'useNumber' => $item['useNumber'] ?? '0',
                                'cover' => $item['cover'],
                                'fileUrl' => $item['fileUrl'],
                                'duration' => '2'
                            ];
                        } else {
                            $newClipMaterials[] = [
                                'type' => $item['type'],
                                'status' =>  $item['status'] ?? '0',
                                'useNumber' => $item['useNumber'] ?? '0',
                                'cover' => $item['cover'],
                                'fileUrl' => $item['fileUrl'],
                                'duration' => $item['duration'] ?? '2',
                            ];
                        }
                    }
                    if (!empty($imageMaterials)) {
                        $existingImageMaterial = $result['image_material'] ?? [];
                        if (is_string($existingImageMaterial)) {
                            $existingImageMaterial = json_decode($existingImageMaterial, true) ?: [];
                        }
                        $mergedImageMaterials = array_merge($existingImageMaterial, $imageMaterials);
                        $result['image_material'] = array_values($mergedImageMaterials);
                    }
                    if (!empty($newClipMaterials)) {
                        $result['clip_material'] = array_values($newClipMaterials);
                    }
                }
                self::$returnData             = $result;
            } else {
                self::$returnData = [
                    'device_code' => $params['device_code'],
                    'human_image' => [],
                    'clip_material' => [],
                    'image_material' => [],
                    'clue_theme' => '',
                    'video_theme' => '',
                    'text_theme' => '',
                    'status' => DeviceEnum::AUTO_CONFIG_STATUS_WAIT,
                    'device_config_id' => AutoDeviceConfig::where('user_id', self::$uid)->where('device_code', $params['device_code'])->value('id') ?? 0,
                ];
            }
            return true;
        } catch (Exception $e) {
            self::setError('获取社媒发布平台详情异常：' . $e->getMessage());
            return false;
        }
    }

    /**
     * 获取自动设备设置列表
     * @return bool
     */
    public static function autoDeviceSetting(): bool
    {
        try {
            $settings = AutoDeviceSetting::where('user_id', self::$uid)
                ->select();

            if ($settings->isEmpty()) {
                self::setError('没有找到自动设备设置记录');
                return false;
            }

            self::$returnData = $settings->toArray();
            foreach (self::$returnData as &$setting) {
                if (isset($setting['human_image']) && is_array($setting['human_image'])) {
                    $setting['human_image'] = UserDisplaySanitizer::normalizeHumanImageForUser($setting['human_image']);
                }
            }
            unset($setting);
            return true;
        } catch (Exception $e) {
            self::setError('获取自动设备设置列表异常：' . $e->getMessage());
            return false;
        }
    }

    /**
     * 获取自动化内容任务状态
     * @return bool
     */
    public static function taskStatus(array $params): bool
    {
        try {
            $date = self::normalizeTaskStatusDate($params['date'] ?? '');
            $deviceCode = trim((string)($params['device_code'] ?? ''));

            self::$returnData = [
                'viral_topic_task_status' => self::getViralTopicTaskStatus($date, $deviceCode),
                'shanjian_task_generate_status' => self::getShanjianTaskGenerateStatus($date, $deviceCode),
            ];
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    private static function getViralTopicTaskStatus(string $date, string $deviceCode): int
    {
        $query = SvDeviceTask::where('user_id', self::$uid)
            ->where('auto_type', 1)
            ->where('task_scene', DeviceEnum::AUTO_TASK_SCENE_VIRAL_REWRITER)
            ->where('day', $date);
        if ($deviceCode !== '') {
            $query->where('device_code', $deviceCode);
        }

        $statuses = array_map('intval', $query->column('status'));
        if (empty($statuses)) {
            return self::getScheduledTaskStatus($date, '01:00:00');
        }

        return self::aggregateDeviceTaskStatuses($statuses, $date, '01:00:00');
    }

    private static function getShanjianTaskGenerateStatus(string $date, string $deviceCode): int
    {
        [$start, $end] = self::getTaskStatusDayRange($date);
        $devices = self::getAutoPublishDevices($deviceCode);
        if (empty($devices)) {
            return self::hasGeneratedShanjianTask($date, $deviceCode)
                ? self::TASK_STATUS_FINISHED
                : self::getScheduledTaskStatus($date, '03:00:00');
        }

        $statuses = [];
        foreach ($devices as $device) {
            $statuses[] = self::getDeviceShanjianTaskGenerateStatus($device, $date, $start, $end);
        }

        return self::aggregateContentTaskStatuses($statuses, $date, '03:00:00');
    }

    private static function getDeviceShanjianTaskGenerateStatus(array $device, string $date, int $start, int $end): int
    {
        $deviceCode = (string)($device['device_code'] ?? '');
        $personaId = (int)($device['persona_id'] ?? 0);
        if ($deviceCode === '' || $personaId <= 0) {
            return self::TASK_STATUS_WAIT;
        }

        $config = AiPersonaSynthesisConfig::where('user_id', self::$uid)
            ->where('persona_id', $personaId)
            ->findOrEmpty();
        $copywritingSource = $config->isEmpty() ? 0 : (int)$config->copywriting_source;

        if ($copywritingSource === AiPersonaSynthesisConfig::COPYWRITING_SOURCE_IMITATE) {
            return self::getImitationShanjianTaskGenerateStatus($deviceCode, $personaId, $date);
        }

        $generated = ShanjianVideoTask::where('user_id', self::$uid)
            ->where('device_code', $deviceCode)
            ->where('persona_id', $personaId)
            ->where('auto_type', 1)
            ->where('wechat_type', 0)
            ->whereBetween('create_time', [$start, $end])
            ->count();
        // synthesis_m 布尔锁白天会被 reset_video_synthesis 清 0，完成日期=今天可兜底判定已完成
        if ((int)$generated > 0
            || (int)($device['synthesis_m'] ?? 0) === 1
            || ($device['synthesis_m_date'] ?? '') === date('Y-m-d')) {
            return self::TASK_STATUS_FINISHED;
        }

        return self::getScheduledTaskStatus($date, '03:00:00');
    }

    private static function getImitationShanjianTaskGenerateStatus(string $deviceCode, int $personaId, string $date): int
    {
        $query = AiPersonaSynthesisCopywriting::where('user_id', self::$uid)
            ->where('device_code', $deviceCode)
            ->where('persona_id', $personaId)
            ->where('day', $date);

        $total = (int)(clone $query)->count();
        if ($total === 0) {
            return self::getScheduledTaskStatus($date, '03:00:00');
        }

        $unused = (int)(clone $query)
            ->where('use_state', '<>', AiPersonaSynthesisCopywriting::USE_STATE_USED)
            ->count();
        return $unused === 0 ? self::TASK_STATUS_FINISHED : self::TASK_STATUS_RUNNING;
    }

    private static function getAutoPublishDevices(string $deviceCode): array
    {
        $query = SvDevice::alias('d')
            ->field('d.device_code,d.persona_id,d.synthesis_m,d.synthesis_m_date')
            ->join('ai_persona p', 'p.id = d.persona_id')
            ->where('d.user_id', self::$uid)
            ->where('d.auto_type', 1)
            ->where('d.is_first', 0)
            ->where('d.persona_id', '>', 0)
            ->where('p.status', 1)
            ->where('p.publish_mode', 1);
        if ($deviceCode !== '') {
            $query->where('d.device_code', $deviceCode);
        }

        return $query->select()->toArray();
    }

    private static function hasGeneratedShanjianTask(string $date, string $deviceCode): bool
    {
        [$start, $end] = self::getTaskStatusDayRange($date);
        $query = ShanjianVideoTask::where('user_id', self::$uid)
            ->where('auto_type', 1)
            ->where('wechat_type', 0)
            ->whereBetween('create_time', [$start, $end]);
        if ($deviceCode !== '') {
            $query->where('device_code', $deviceCode);
        }

        return (int)$query->count() > 0;
    }

    private static function aggregateDeviceTaskStatuses(array $statuses, string $date, string $startTime): int
    {
        $statuses = array_values($statuses);
        if (empty($statuses)) {
            return self::getScheduledTaskStatus($date, $startTime);
        }

        if (count(array_filter($statuses, fn($status) => $status === DeviceEnum::TASK_STATUS_FINISHED)) === count($statuses)) {
            return self::TASK_STATUS_FINISHED;
        }

        if (count(array_filter($statuses, fn($status) => $status === DeviceEnum::TASK_STATUS_WAIT)) === count($statuses)) {
            return self::getScheduledTaskStatus($date, $startTime);
        }

        return self::TASK_STATUS_RUNNING;
    }

    private static function aggregateContentTaskStatuses(array $statuses, string $date, string $startTime): int
    {
        $statuses = array_values(array_map('intval', $statuses));
        if (empty($statuses)) {
            return self::getScheduledTaskStatus($date, $startTime);
        }

        if (count(array_filter($statuses, fn($status) => $status === self::TASK_STATUS_FINISHED)) === count($statuses)) {
            return self::TASK_STATUS_FINISHED;
        }

        if (count(array_filter($statuses, fn($status) => $status === self::TASK_STATUS_WAIT)) === count($statuses)) {
            return self::getScheduledTaskStatus($date, $startTime);
        }

        return self::TASK_STATUS_RUNNING;
    }

    private static function getScheduledTaskStatus(string $date, string $startTime): int
    {
        $today = date('Y-m-d');
        if ($date > $today) {
            return self::TASK_STATUS_WAIT;
        }
        if ($date < $today) {
            return self::TASK_STATUS_RUNNING;
        }

        $startTimestamp = strtotime($date . ' ' . $startTime);
        if ($startTimestamp !== false && time() < $startTimestamp) {
            return self::TASK_STATUS_WAIT;
        }

        return self::TASK_STATUS_RUNNING;
    }

    private static function getTaskStatusDayRange(string $date): array
    {
        return [
            strtotime($date . ' 00:00:00'),
            strtotime($date . ' 23:59:59'),
        ];
    }

    private static function normalizeTaskStatusDate(mixed $date): string
    {
        $date = trim((string)$date);
        if ($date === '') {
            return date('Y-m-d');
        }

        $timestamp = strtotime($date);
        if ($timestamp === false) {
            throw new \Exception('日期格式错误');
        }

        return date('Y-m-d', $timestamp);
    }

    /**
     * 处理human_image数据并插入到相关表
     * @return bool
     */
    public static function processHumanImageData(string $deviceCode)
    {
        try {
            ini_set('max_execution_time', 0);
            $day = date('Y-m-d');
            // 获取自动设备设置记录
            $tasks = AutoDeviceSetting::whereIn('status', [0, 2, 3])
                ->where('device_code', $deviceCode)
                ->where('execution_day', '<=', $day)
                ->limit(5)
                ->select();
            if ($tasks->isEmpty()) {
                return true;
            }
            $allResults = [];
            $currentTime = time();
            $execution_day = date('Y-m-d', strtotime('+2 days'));
            
            // 遍历处理每个任务
            foreach ($tasks as $task) {
                $videoTheme = $task->video_theme;
                $textTheme = $task->text_theme;
                $task->execution_day = $execution_day;
                $task->save();
                if (trim($videoTheme) == '') {
                    $task->remark = '视频主题为空';
                    $task->status = 3;
                    $task->save();
                    continue;
                }
                if (trim($textTheme) == '') {
                    $task->remark = '文案主题为空';
                    $task->status = 3;
                    $task->save();
                    continue;
                }
                // $task->status = 1;

                // $task->save();
                $report = AutoNeedsAnalysis::where('device_code', $task->device_code)->where('user_id', $task->user_id)->where('step', 2)
                    ->order('id', 'desc')->limit(1)->findOrEmpty()->toArray();
                if (empty($report)) {

                    $task->remark = '任务运营分析数据为空';
                    $task->status = 3;
                    $task->save();
                    continue;
                }
                $analysis = $report['contents'] ?? [];
                $analysisAnalysisForm = [];
                if (empty($analysis)) {
                    $task->remark = '任务运营分析对话数据为空';
                    $task->status = 3;
                    $task->save();
                    continue;
                } else {
                    $analysisAnalysisForm = json_decode($analysis, true);
                    $analysisAnalysisForm = $analysisAnalysisForm['Analysis_Form'];
                }
                $analysisFormResult = false;
                foreach ($analysisAnalysisForm as $key => $item) {
                    if ($key == 'contents') {
                        continue;
                    }
                    if (empty($item)) {
                        $task->remark = '未分析到设备需求,字段' . $key . '为空';
                        $task->status = 3;
                        $task->save();
                        $analysisFormResult = true;
                        break;
                    }
                }
                if ($analysisFormResult) {
                    continue;
                }
                $ipStyle = $analysisAnalysisForm['ipStyle'] ?? '';
                $ipTalent = $analysisAnalysisForm['ipTalent'] ?? '';
                $brandStory = $analysisAnalysisForm['brandStory'] ?? '';
                $accountStage = $analysisAnalysisForm['accountStage'] ?? '';
                $targetCustomers = $analysisAnalysisForm['targetCustomers'] ?? '';
                $basicInformation = $analysisAnalysisForm['basicInformation'] ?? '';
                $contentPreferences = $analysisAnalysisForm['contentPreferences'] ?? '';
                $productServiceFeatures = $analysisAnalysisForm['productServiceFeatures'] ?? '';
                $brandAchievementsPositioning = $analysisAnalysisForm['brandAchievementsPositioning'] ?? '';

                $titlecoze['sn'] = 8;
                $titlecoze['number'] = 1;
                $titlecoze['length'] = 10;
                $titlecoze['keywords'] = CopyToneGuard::ipLead($ipTalent, (string)$ipStyle) . "
                            品牌信息：" . $basicInformation . "
                            目标客户：" . $targetCustomers . "
                            产品特点：" . $productServiceFeatures . "
                            品牌故事：" . $brandStory . "
                            内容偏好：" . $contentPreferences . "
                            品牌成就与定位：" . $brandAchievementsPositioning . "
                            账号阶段：" . $accountStage . "
                            视频主题：" . $videoTheme . "
                            文案主题：" . $textTheme . "";
                $titlecozemsg = '';
                $maxRetries = 5;
                $retryCount = 0;
                while (empty($titlecozemsg) && $retryCount < $maxRetries) {
                    $titleCopywritingResult = self::copywriting($titlecoze, $task->user_id, 4);
                    $titlecozemsg = $titleCopywritingResult['content']['0'] ?? '';
                    $retryCount++;
                }


                $clipMaterialRaw = $task->clip_material;
                $imageMaterialRaw = $task->image_material;
                $newImageMaterial = [];
                if (!empty($imageMaterialRaw)) {
                    if (!is_array($imageMaterialRaw)) {
                        $nowImageMaterialArray = json_decode($imageMaterialRaw, true) ?: [];
                    } else {
                        $nowImageMaterialArray = $imageMaterialRaw;
                    }
                    $isOldFormat = false;
                    foreach ($nowImageMaterialArray as $item) {
                        if (is_string($item)) {
                            $isOldFormat = true;
                            break;
                        }
                    }
                    if ($isOldFormat) {
                        foreach ($nowImageMaterialArray as $url) {
                            $newImageMaterial[] = [
                                'type' => 'image',
                                'cover' => $url,
                                'fileUrl' => $url,
                                'duration' => '2',
                                'status' => '0',
                                'useNumber' => '0',
                            ];
                        }
                    } else {
                        $newImageMaterial = $nowImageMaterialArray;
                    }
                }
                if (!empty($clipMaterialRaw)) {
                    if (!is_array($clipMaterialRaw)) {
                        $nowClipMaterialArray = json_decode($clipMaterialRaw, true) ?: [];
                    } else {
                        $nowClipMaterialArray = $clipMaterialRaw;
                    }
                } else {
                    $nowClipMaterialArray = [];
                }

                $newClipMaterials = [];
                if (!empty($clipMaterialRaw)) {
                    if (!is_array($clipMaterialRaw)) {
                        $nowClipMaterialArray = json_decode($clipMaterialRaw, true) ?: [];
                    } else {
                        $nowClipMaterialArray = $clipMaterialRaw;
                    }
                    $imageMaterials = [];
                    foreach ($nowClipMaterialArray as $item) {
                        if (isset($item['type']) && $item['type'] === 'image') {
                            $imageMaterials[] = [
                                'type' => 'image',
                                'cover' => $item['cover'],
                                'fileUrl' => $item['fileUrl'],
                                'duration' => '2',
                                'status' => $item['status'] ?? '0',
                                'useNumber' => $item['useNumber'] ?? '0',
                            ];
                        } else {
                            $newClipMaterials[] = [
                                'type' => $item['type'],
                                'cover' => $item['cover'],
                                'fileUrl' => $item['fileUrl'],
                                'duration' => $item['duration'] ?? '2',
                                'status' => $item['status'] ?? '0',
                                'useNumber' => $item['useNumber'] ?? '0',
                            ];
                        }
                    }
                    if (!empty($imageMaterials)) {
                        $existingImageMaterial = $newImageMaterial ?? [];
                        if (is_string($existingImageMaterial)) {
                            $existingImageMaterial = json_decode($existingImageMaterial, true) ?: [];
                        }
                        $mergedImageMaterials = array_merge($existingImageMaterial, $imageMaterials);
                        $newImageMaterial = array_values($mergedImageMaterials);
                    }
                    if (!empty($newClipMaterials)) {
                        $newClipMaterials = array_values($newClipMaterials);
                    }
                }
                $task->clip_material = $newClipMaterials;
                $task->image_material = $newImageMaterial;
                Db::startTrans();
                try {

                    // 获取并验证human_image数据
                    $newhumanImage = $humanImage = $task->human_image;

                    array_splice($newhumanImage, 0, 1);
                    $task->human_image = $newhumanImage;
                    // 定义4种shanjiang_type类型
                    // $shanjiangTypes = [1, 2, 3, 5, 4, 6];
                    // $shanjiangTypes = [1,2,3,4];
                    $shanjiangTypes = [1,  3, 3, 5, 4, 4];
                    $currentResults = [];
                    $copywritingBreak = false;
                    // 为每种类型创建对应的记录
                    foreach ($shanjiangTypes as $key => $type) {
                        $uniqueId = generate_unique_task_id();

                        if (in_array($type, [1, 2, 5])) {
                            $firstHumanImage = $humanImage[0] ?? null;
                            if (empty($firstHumanImage)) {
                                continue; // 跳过没有元素的任务
                            }
                        }
                        // 根据类型获取对应的文案结果
                        if (in_array($type, [1, 2, 3, 5]) && !$copywritingBreak) {
                            $firstVideoTheme = $videoTheme;
                            if (empty($firstVideoTheme)) {
                                continue; // 跳过没有元素的任务
                            }
                            $shanjian = [
                                'keywords' => $firstVideoTheme
                            ];
                            $copywritingResult[0] = self::copywriting($shanjian, $task->user_id, 1);
                            if (!$copywritingResult[0]) {
                                throw new \Exception("视频文案生成失败");
                                continue;
                            }
                            $copywritingBreak = true;
                        } elseif ($type == 4) {
                            $firstVideoTheme = $videoTheme ?? null;
                            if (empty($firstVideoTheme)) {
                                continue; // 跳过没有元素的任务
                            }
                            $shanjian = [
                                'keywords' => $firstVideoTheme
                            ];
                            $copywriting = self::copywriting($shanjian, $task->user_id, 2);
                            if (!$copywriting) {
                                throw new \Exception("新闻体文案生成失败");
                                continue;
                            }
                        } elseif ($type == 6) {
                            $firstTextTheme = $textTheme;
                            if (empty($firstTextTheme)) {
                                continue; // 跳过没有元素的任务
                            }
                        }

                        $coze = [];
                        switch ($key) {
                            case 0:
                                $coze['sn'] = 5;
                                $coze['number'] = 1;
                                $coze['length'] = 100;
                                $coze['keywords'] = CopyToneGuard::ipLead($ipTalent, (string)$ipStyle) . "品牌信息如下：" . $basicInformation . 
                                "目标客户是" . $targetCustomers . "，产品特点：" . $productServiceFeatures . 
                                "。品牌故事：" . $brandStory . "，内容偏好：" . $contentPreferences . 
                                "。品牌成就与定位：" . $brandAchievementsPositioning . "，账号阶段：" . $accountStage . "。";
                                break;
                            case 1:
                                $coze['sn'] = 3;
                                $coze['number'] = 1;
                                $coze['length'] = 80;
                                $coze['keywords'] = CopyToneGuard::ipLead($ipTalent, (string)$ipStyle) . "品牌信息：" . $basicInformation . 
                                "，目标客户：" . $targetCustomers . "。产品特点：" . $productServiceFeatures . "，品牌故事：" . $brandStory .
                                "。内容偏好：" . $contentPreferences . "，品牌成就与定位：" . $brandAchievementsPositioning . 
                                "。账号阶段：" . $accountStage . "。";
                                break;
                            case 2:
                                $coze['sn'] = 4;
                                $coze['number'] = 1;
                                $coze['length'] = 80;
                                $coze['keywords'] = CopyToneGuard::ipLead($ipTalent, (string)$ipStyle) . "品牌信息：" . $basicInformation . 
                                "，目标客户：" . $targetCustomers . "。产品特点：" . $productServiceFeatures . "，品牌故事：" . $brandStory . 
                                "。内容偏好：" . $contentPreferences . "，品牌成就与定位：" . $brandAchievementsPositioning . 
                                "。账号阶段：" . $accountStage . "。";
                                break;
                            case 3:
                                $coze['sn'] = 0;
                                $coze['number'] = 1;
                                $coze['length'] = 100;
                                $coze['keywords'] = CopyToneGuard::ipLead($ipTalent, (string)$ipStyle) . "品牌信息：" . $basicInformation . 
                                "，目标客户：" . $targetCustomers . "。产品特点：" . $productServiceFeatures . "，品牌故事：" . $brandStory . 
                                "。内容偏好：" . $contentPreferences . "，品牌成就与定位：" . $brandAchievementsPositioning . 
                                "。账号阶段：" . $accountStage . "。";
                                break;
                            case 4:
                                $coze['sn'] = 2;
                                $coze['number'] = 1;
                                $coze['length'] = 80;
                                $coze['keywords'] = CopyToneGuard::ipLead($ipTalent, (string)$ipStyle) . "品牌信息：" . $basicInformation . 
                                "，目标客户：" . $targetCustomers . "。产品特点：" . $productServiceFeatures . "，品牌故事：" . $brandStory . 
                                "。内容偏好：" . $contentPreferences . "，品牌成就与定位：" . $brandAchievementsPositioning . 
                                "。账号阶段：" . $accountStage . "。";
                                break;
                            case 5:
                                $coze['sn'] = 2;
                                $coze['number'] = 1;
                                $coze['length'] = 80;
                                $coze['keywords'] = CopyToneGuard::ipLead($ipTalent, (string)$ipStyle) . "品牌信息：" . $basicInformation . 
                                "，目标客户：" . $targetCustomers . "。产品特点：" . $productServiceFeatures . "，品牌故事：" . $brandStory . 
                                "。内容偏好：" . $contentPreferences . "，品牌成就与定位：" . $brandAchievementsPositioning . 
                                "。账号阶段：" . $accountStage . "。";
                                break;
                            default:
                                $typeName = '未知类型';
                                break;
                        }
                        $copywritingResult = self::copywriting($coze, $task->user_id, 4);

                        // 根据类型设置名称前缀
                        $typeName = '';
                        switch ($type) {
                            case 1:
                                $typeName = '数字人口播混剪';
                                break;
                            case 2:
                                $typeName = '真人口播';
                                break;
                            case 3:
                                $typeName = '素材';
                                break;
                            case 4:
                                $typeName = '新闻体';
                                break;
                            case 5:
                                $typeName = '数字人口播';
                                break;
                            case 6:
                                $typeName = '拼图';
                                break;
                            default:
                                $typeName = '未知类型';
                        }

                        if (in_array($type, [1, 2, 3, 4])) {
                            $shanjianVideoSettingData = [
                                'auto_type' => 1,
                                'device_code' => $task->device_code,
                                'user_id' => $task->user_id,
                                'name' => '自动生成任务-' . $typeName . '-' . date('YmdHi'),
                                'pic' => $firstHumanImage['pic'] ?? '',
                                'task_id' => $uniqueId,
                                'status' => 1, // 1待处理
                                'video_count' => 1,
                                'anchor' => json_encode([$firstHumanImage], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                                'shanjian_type' => $type, // 设置类型
                                'create_time' => $currentTime,
                                'update_time' => $currentTime
                            ];
                            $extradata = [
                                'setting_index' => 1,
                                'create_type' => 'batch'
                            ];
                            $auto_type = 0;
                            // 预初始化，消除静态分析告警；isvideo 保留跨次循环已有值（与原逻辑一致）
                            $isvideo = $isvideo ?? false;
                            $scene = $scene ?? '';
                            $material = $material ?? '';
                            $pic = $pic ?? '';
                            $copywritingResult4 = $copywritingResult4 ?? [];
                            switch ($type) {
                                case 1:
                                case 2:
                                    $auto_type = 1;
                                    $clipMaterialArray = $task->clip_material ?: [];
                                    shuffle($clipMaterialArray);
                                    $randomLength = rand(1, 2);
                                    $selectedMaterials = array_slice($clipMaterialArray, 0, $randomLength);

                                    $imageMaterialArray = $task->image_material ?: [];
                                    shuffle($imageMaterialArray);
                                    $randomLength = rand(2, 3);
                                    $selectedImageMaterials = array_slice($imageMaterialArray, 0, $randomLength);

                                    $mergedMaterials = array_merge($selectedMaterials, $selectedImageMaterials);
                                    $mergedMaterials = ShanjianVideoSettingLogic::trimMaterialsByDuration(array_values($mergedMaterials));

                                    $material = json_encode($mergedMaterials, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                                    $anchor_id =  [
                                        [
                                            "anchor_id" => $firstHumanImage['shanjian_anchor_id'] ?? '',
                                            "pic" =>  $firstHumanImage['pic'] ?? '',
                                            "anchor_url" =>  $firstHumanImage['anchor_url'] ?? '',
                                            "name" => $firstHumanImage['name'] ?? '',
                                        ]
                                    ];
                                    $pic = $firstHumanImage['pic'] ?? '';
                                    $shanjianVideoSettingData['anchor'] = json_encode($anchor_id, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                                    $shanjianVideoSettingData['material'] = $material;
                                    $copywritingResult2 = $copywritingResult['content']['0'] ?? '';
                                    $shanjianVideoSettingData['copywriting'] = json_encode($copywritingResult2, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                                    $voice =  [
                                        [
                                            "voice_id" => $firstHumanImage['shanjian_voice_id'] ?? '',
                                        ]
                                    ];
                                    $shanjianVideoSettingData['voice'] = json_encode($voice, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                                    $scene = $type == 1 ? 'virtualman' : 'realMan';

                                    $isvideo = true;
                                    // 数字人口播和真人口播共享相同的处理逻辑
                                    //   $material = json_encode([$firstHumanImage], JSON_UNESCAPED_UNICODE);
                                    break;
                                case 3:
                                    $auto_type = 1;
                                    $clipMaterialArray = $task->clip_material ?: [];
                                    shuffle($clipMaterialArray);
                                    $randomLength = rand(2, 3);
                                    $selectedMaterials = array_slice($clipMaterialArray, 0, $randomLength);

                                    $imageMaterialArray = $task->image_material ?: [];
                                    shuffle($imageMaterialArray);
                                    $randomLength = rand(3, 4);
                                    $selectedImageMaterials = array_slice($imageMaterialArray, 0, $randomLength);

                                    $mergedMaterials = array_merge($selectedMaterials, $selectedImageMaterials);
                                    $isvideo = false;
                                    foreach ($mergedMaterials as $materialKey => &$value) {
                                        if (isset($value['cover'])) {
                                            $pic = $value['cover'];
                                            unset($mergedMaterials[$materialKey]['cover']);
                                        }
                                        if (isset($value['type']) && $value['type'] == 'video') {
                                            $value['soundSwitch'] = false;
                                            $isvideo = true;
                                        }
                                    }
                                    unset($value);
                                    $mergedMaterials = ShanjianVideoSettingLogic::trimMaterialsByDuration(array_values($mergedMaterials));
                                    if (!$isvideo) {
                                        break; // 跳过没有视频的任务
                                    }

                                    $material = json_encode($mergedMaterials, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                                    // 素材类型需要特殊处理
                                    $scene = 'oralMixCutting';
                                    $shanjianVideoSettingData['material'] = $material;
                                    $shanjianVideoSettingData['voice'] =  $firstHumanImage['shanjian_voice_id'] ?? '';

                                    break;
                                case 4:
                                    $auto_type = 1;

                                    $clipMaterialArray = $task->clip_material ?: [];
                                    shuffle($clipMaterialArray);
                                    $selectedMaterials = array_slice($clipMaterialArray, 0, 1);

                                    $imageMaterialArray = $task->image_material ?: [];
                                    shuffle($imageMaterialArray);
                                    $randomLength = rand(2, 3);
                                    $selectedImageMaterials = array_slice($imageMaterialArray, 0, $randomLength);
                                    $mergedMaterials = array_merge($selectedMaterials, $selectedImageMaterials);
                                    foreach ($mergedMaterials as $materialKey => &$value) {
                                        if (isset($value['cover'])) {
                                            $pic = $value['cover'];
                                            unset($mergedMaterials[$materialKey]['cover']);
                                        }
                                        if (isset($value['type']) && $value['type'] == 'video') {
                                            $value['soundSwitch'] = false;
                                            $isvideo = true;
                                        }
                                    }
                                    unset($value);
                                    $mergedMaterials = ShanjianVideoSettingLogic::trimMaterialsByDuration(array_values($mergedMaterials));

                                    // 使用预先生成的文案
                                    $material = json_encode($mergedMaterials, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                                    $copywritingResult4['0']['title'] = $copywritingResult['content']['0'] ?? '';
                                    $shanjianVideoSettingData['copywriting'] = json_encode($copywritingResult4, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                                    $shanjianVideoSettingData['voice'] =  $firstHumanImage['shanjian_voice_id'] ?? '';
                                    $shanjianVideoSettingData['material'] = $material;
                                    $extradata['videoDuration'] = self::getNewsMixcutDurationByTask($task);
                                    // 新闻体类型需要特殊处理
                                    $scene = 'newsMixCutting';

                                    break;
                                default:
                                    $material = ''; // 默认空字符串
                                    break;
                            }
                            if (!$isvideo) {
                                continue; // 跳过没有视频的任务
                            }

                            $shanjian_voice_id = $firstHumanImage['shanjian_voice_id'] ?? '';
                            if (!$shanjian_voice_id  && in_array($type, [1, 3])) {
                                continue;
                            }
                            $clip_template_id = ShanjianClipTemplate::visibleIdsByScene((string)$scene, (int)$auto_type);
                            if (empty($clip_template_id)) {
                                \think\facade\Log::channel('automedia')->info('自动创作 场景' . $scene . ' 无可用剪辑模板(全部被后台隐藏)，跳过本条');
                                continue;
                            }
                            $clip_template_total = count($clip_template_id) - 1;
                            $clip = random_int(0, $clip_template_total);
                            $clip_id =  $clip_template_id[$clip];
                            $shanjianVideoSettingData['pic'] = $pic;
                            // 1. 插入到山涧视频设置表
                            $shanjianVideoSetting = ShanjianVideoSetting::create($shanjianVideoSettingData);
                            $music_url = \app\common\service\SystemMusicService::resolveForDevice((string)($task->device_code ?? ''), (int)($task->persona_id ?? 0));
                            $taskTitle = $titlecozemsg;
                            $taskMsg = $copywritingResult['content']['0'] ?? '';
                            if ($type == 4) {
                                $taskTitle = $copywritingResult4['0']['title'];
                                $taskMsg = '';
                            }

                            $shanjianVideoTaskData = [
                                'shanjian_type' => $type, // 设置类型
                                'device_code' => $task->device_code,
                                'name' => '自动生成任务-' . $typeName . '-' . date('YmdHi'),
                                'pic' =>  $pic,
                                'task_id' => generate_unique_task_id(),
                                'status' => 0, // 待处理
                                'audio_type' => 1, // 文案驱动
                                'auto_type' => 1,
                                'user_id' => $task->user_id,
                                'video_setting_id' => $shanjianVideoSetting->id,
                                'anchor_id' => $firstHumanImage['shanjian_anchor_id'] ?? '',
                                'voice_id' => $firstHumanImage['shanjian_voice_id'] ?? '',
                                'card_name' => '',
                                'card_introduced' =>  '',
                                'title' =>  $taskTitle,
                                'msg' =>  $taskMsg,
                                'material' => $material,
                                'music_url' => $music_url,
                                'clip_id' => $clip_id,
                                'extra' => json_encode($extradata, JSON_UNESCAPED_UNICODE),
                                'create_time' => time(),
                                'update_time' => time()
                            ];

                            if ($type == 2) {
                                $shanjianVideoTaskData['anchor_id'] = $firstHumanImage['anchor_url'];
                            }
                            $shanjianVideoTask = ShanjianVideoTask::create($shanjianVideoTaskData);

                            // 保存当前类型的结果
                            $currentResults[] = [
                                'type' => $type,
                                'type_name' => $typeName,
                                'shanjian_video_setting_id' => $shanjianVideoSetting->id,
                                'shanjian_video_task_id' => $shanjianVideoTask->id
                            ];
                        } elseif ($type == 5) {
                            $svCopywriting[0] = [
                                'title' => $titlecozemsg,
                                'content' => $copywritingResult['content']['0'],
                            ];
                            // 3. 插入到SV视频设置表
                            $svVideoSettingData = [
                                'user_id' => $task->user_id,
                                'name' => '自动生成-' . $typeName . '-' . date('YmdHi'),
                                'pic' => $firstHumanImage['pic'] ?? '',
                                'task_id' => $uniqueId,
                                'automatic_clip' => 0,
                                'model_version' => $firstHumanImage['model_version'] ?? 7,
                                'status' => 1, // 1待处理
                                'ai_type' => 0,
                                'video_count' => 1,
                                'device_code' => $task->device_code,
                                'auto_type' => 1,
                                'anchor' => json_encode($firstHumanImage, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                                'copywriting' => json_encode($svCopywriting, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                                'create_time' => time(),
                                'update_time' => time()
                            ];
                            $svVideoSetting = SvVideoSetting::create($svVideoSettingData);
                            $anchor_id = $firstHumanImage['chanjing_anchor_id'] ?? '';
                            if (empty($anchor_id)) {
                                $status = 0;
                            } else {
                                $status = 10;
                            }
                            // 4. 插入到SV视频任务表
                            $svVideoTaskData = [
                                'user_id' => $task->user_id,
                                'video_setting_id' => $svVideoSetting->id,
                                'name' =>  '自动生成任务-' . $typeName . '-' . date('YmdHi'),
                                'task_id' => generate_unique_task_id(),
                                'type' => 3, // 3小红书
                                'device_code' => $task->device_code,
                                'speed' => 1,
                                'auto_type' => 1,
                                'width' => $firstHumanImage['width'] ?? 720,
                                'height' => $firstHumanImage['height'] ?? 1280,
                                'pic' => $firstHumanImage['pic'] ?? '',
                                'automatic_clip' => 1,
                                'status' => $status, // 0待处理
                                'gender' => $firstHumanImage['gender'] ?? 'male',
                                'model_version' => $firstHumanImage['model_version'] ?? 7,
                                'upload_video_url' => $firstHumanImage['anchor_url'] ?? '',
                                'anchor_name' => $firstHumanImage['name'] ?? '',
                                'anchor_id' => $firstHumanImage['chanjing_anchor_id'] ?? '',
                                // 'voice_id' => $firstHumanImage['voice_id'] ?? '',
                                'msg' => $svCopywriting[0]['content'] ?? '',
                                'audio_type' => 1, // 1文案驱动
                                'extra' => json_encode([
                                    'combination' => '0_0_0',
                                    'anchor' => $firstHumanImage
                                ], JSON_UNESCAPED_UNICODE),
                                'create_time' => $currentTime,
                                'update_time' => $currentTime
                            ];
                            SvVideoTask::create($svVideoTaskData);
                        } elseif ($type == 6) {
                            $puzzleDate['keywords'] =  $firstTextTheme;
                            // 根据素材数量智能选择合适的数量
                            $materialCount = count($task->image_material);
                            $imagedMaterial = $task->image_material;
                            if ($materialCount < 4) {
                                $hdparams = [
                                    'user_id' => $task->user_id,
                                    'name' => '自动生成任务-' . $typeName . '-' . date('YmdHi'),
                                    'task_id' => $uniqueId,
                                    'copywriting' => json_encode([], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                                    'result_count' => 0,
                                    'task_count' => 1,
                                    'device_code' => $task->device_code,
                                    'error_num' => 1,
                                    'auto_type' => 1,
                                    'material' => json_encode([], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                                    'status' => 5, // 1待处理
                                    'create_time' => $currentTime,
                                    'update_time' => $currentTime
                                ];
                                $puzzleSetting = HdPuzzleSetting::create($hdparams);

                                $puzzletask[] = [
                                    'user_id' => $task->user_id,
                                    'puzzle_setting_id' => $puzzleSetting->id,
                                    'name' =>  '自动生成任务-' . $typeName  . '生成失败-' .  1,
                                    'task_id' => generate_unique_task_id(),
                                    'auto_type' => 1,
                                    'device_code' => $task->device_code,
                                    'status' => 2,
                                    'remark' => '图片素材只有' . $materialCount . '张，不足4张',
                                    'type' => 2,
                                    'title' => json_encode([], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                                    'material' => json_encode([], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                                    'create_time' => time(),
                                    'update_time' => time()
                                ];
                                (new HdPuzzle())->saveAll($puzzletask);
                                continue;
                            }

                            $sliceNum = $task_count = $result_count = $xhnum = $puzzleDate['number'] = 0;
                            if ($materialCount > 13) {
                                $xhnum = floor($materialCount / 9);
                                $materialCount = $materialCount - $xhnum * 9;
                                $puzzleDate['number'] = $xhnum * 5;
                                $result_count = 20 * $xhnum;
                                $task_count = 5 * $xhnum;
                                $sliceNum = $xhnum * 9;
                            }
                            if ($materialCount > 8) {
                                $puzzleDate['number'] += 5;
                                $result_count +=  20;
                                $task_count += 5;
                                $sliceNum += 9;
                            } elseif ($materialCount > 5) {
                                $puzzleDate['number'] += 4;
                                $result_count += 16;
                                $task_count += 4;
                                $sliceNum += 6;
                            } elseif ($materialCount > 3) {
                                // 使用全部素材，并从原始数组中清空
                                $puzzleDate['number'] += $materialCount == 5 ? 3 : 2;
                                $result_count += $materialCount == 5 ? 12 : 8;
                                $task_count += $materialCount == 5 ? 3 : 2;
                                $sliceNum += $materialCount == 5 ? 5 : 4;
                            }
                            $hdpuzzleResults = self::copywriting($puzzleDate, $task->user_id, 3);
                            if (!$hdpuzzleResults) {
                                continue;
                            }
                            $hdCopywriting = [];
                            foreach ($hdpuzzleResults['content'] as  $hd) {
                                $hdCopywriting[]['title'] = $hd;
                            }
                            // 获取总素材数组（所有可用素材）
                            $selectedMaterial = $task->image_material;
                            array_splice($imagedMaterial, 0, $sliceNum);
                            // dd($imagedMaterial);
                            $task->image_material = $imagedMaterial;
                            // typeMap定义：type对应的素材数量
                            $typeMap = [
                                5 => 9,
                                4 => 6,
                                3 => 5,
                                2 => 4,
                                1 => 3
                            ];

                            // 创建主任务设置
                            $hdparams = [
                                'user_id' => $task->user_id,
                                'name' => '自动生成任务-' . $typeName . '-' . date('YmdHi'),
                                'task_id' => $uniqueId,
                                'copywriting' => json_encode($hdCopywriting, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                                'result_count' => $result_count,
                                'task_count' => $task_count,
                                'device_code' => $task->device_code,
                                'auto_type' => 1,
                                'material' => json_encode(array_slice($selectedMaterial, 0, $sliceNum), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                                'status' => 1, // 1待处理
                                'create_time' => $currentTime,
                                'update_time' => $currentTime
                            ];
                            $puzzleSetting = HdPuzzleSetting::create($hdparams);

                            $puzzletask = [];
                            $currentType = self::getTemplateType(count($selectedMaterial));
                            $cycleMaterial =  array_slice($selectedMaterial, 0, $typeMap[$currentType]);
                            // 外层循环：处理每个文案
                            foreach ($hdCopywriting as $copywritingIndex => $hd) {
                                // 获取初始currentType（基于剩余素材数量）
                                if ($currentType < 1) {
                                    array_splice($selectedMaterial, 0, 9);
                                    $currentType = self::getTemplateType(count($selectedMaterial));
                                    $cycleMaterial = array_slice($selectedMaterial, 0, $typeMap[$currentType]);
                                }
                                $currentMaterial = array_slice($cycleMaterial, 0, $typeMap[$currentType]);
                                // 创建子任务
                                $puzzletask[] = [
                                    'user_id' => $task->user_id,
                                    'puzzle_setting_id' => $puzzleSetting->id,
                                    'name' =>  '自动生成任务-' . $typeName . '-' . (count($puzzletask) + 1),
                                    'task_id' => generate_unique_task_id(),
                                    'auto_type' => 1,
                                    'device_code' => $task->device_code,
                                    'status' => 0,
                                    'type' => $currentType,
                                    'title' => json_encode($hd['title'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                                    'material' => json_encode($currentMaterial, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                                    'create_time' => time(),
                                    'update_time' => time()
                                ];

                                // type递减
                                $currentType--;
                            }
                            if (!empty($puzzletask)) {
                                (new HdPuzzle())->saveAll($puzzletask);
                            }
                        }
                    }
                    // 更新字段
                    $task->status = 2;
                    // 保存修改后的素材数组到任务对象
                    $task->save();
                    // // 收集当前任务的处理结果

                    // 提交事务
                    Db::commit();
                } catch (Exception $e) {
                    //  var_dump($e->__tostring());
                    \think\facade\Log::channel('automedia')->info('自动化失败' . $e->__toString());
                    // 回滚事务
                    Db::rollback();
                    $task->status = 3;
                    $task->save();
                    continue;
                }
            }

            // 设置返回数据
            self::$returnData = [];

            return true;
        } catch (Exception $e) {
            \think\facade\Log::channel('automedia')->info('自动化失败' . $e->__toString());
            self::setError('处理human_image数据异常：' . $e->getMessage());
            return false;
        }
    }

    private static function getTemplateType(int $materialCount): int
    {
        // 优先选择9张图，然后是6张图，5张图，4张图，3张图，2张图
        if ($materialCount >= 9) {
            return 5; // 9张图
        } elseif ($materialCount >= 6) {
            return 4; // 6张图
        } elseif ($materialCount >= 5) {
            return 3; // 5张图
        } elseif ($materialCount >= 4) {
            return 2; // 4张图
        } else {
            return 1; // 2-3张图
        }
    }

    public static function copywriting(array $data, int $userId, int $type, bool $withBillingMeta = false)
    {
        try {

            switch ($type) {
                case 1:
                    $scene = self::COPYWRITING_CREATE;
                    $channelVersion = 5;
                    $number = $data['number'] ?? 500;

                    break;
                case 2:
                    $scene = self::NEWS_MIXCUT_TITLE;
                    $channelVersion = 7;
                    $number = $data['number'] ?? 1;
                    break;
                case 3:
                    $scene = self::COMBINED_PICTURE_TITLE;
                    $channelVersion = 8;
                    $number = $data['number'] ?? 1;
                    break;
                case 4:
                    $scene = self::COZE_COPYWRITING;
                    $channelVersion = 9;
                    $number = $data['number'] ?? 1;
                    $sn = $data['sn'] ?? 0;
                    $length = $data['length'] ?? 60;
                    break;
                case 5:
                    $scene = self::COZE_COPYWRITING;
                    $channelVersion = 19;
                    $number = $data['number'] ?? 1;
                    $sn = $data['sn'] ?? 0;
                    $length = $data['length'] ?? 60;
                    break;
                case 6:
                    $scene = self::COZE_COPYWRITING_SENIOR;
                    $channelVersion = 9;
                    $number = $data['number'] ?? 1;
                    $sn = $data['sn'] ?? 0;
                    $length = $data['length'] ?? 60;
                    break;
                case 7:
                    $scene = self::COZE_COPYWRITING;
                    $channelVersion = 24;
                    $number = $data['number'] ?? 1;
                    $sn = $data['sn'] ?? 0;
                    $length = $data['length'] ?? 60;
                    break;
                default:
                    throw new \Exception('参数错误');
            }
            $keywords = (string)($data['keywords'] ?? '');
            if (empty($keywords) || empty($number)) {
                throw new \Exception('参数错误');
            }
            $keywords = CopyGuard::appendToKeywords($keywords);

            $taskId = generate_unique_task_id();
            if ($type == 4) {
                $request = [
                    'keywords' => $keywords,
                    'number' => $number,
                    'sn' => $sn,
                    'length' => $length
                ];
            } elseif ($type == 6) {
                $request = [
                    'keywords' => $keywords,
                    'number' => $number,
                    'sn' => $sn,
                    'length' => $length,
                    'persona' => $data['persona'] ?? '',
                    'original' => $data['original'] ?? '',
                    'voice' => $data['voice'] ?? '',
                    'hook' => $data['hook'] ?? '',
                    'model' => $data['model'] ?? 0,
                    'channelVersion' => 18,
                ];
            } else {
                $request = [
                    'keywords' => $keywords,
                    'number' => $number,
                    'channelVersion' => $channelVersion,
                    'persona' => $data['persona'] ?? '',
                    'original' => $data['original'] ?? '',
                    'voice' => $data['voice'] ?? '',
                    'hook' => $data['hook'] ?? '',
                    'model' => $data['model'] ?? 0,
                ];
                // 只透传调用方显式传的目标字数，不要用上面那个 60 的兜底——
                // 走这个分支的还有多处没有长度概念的老调用，塞 60 会把它们的文案压到 20 秒。
                // 不传时由中台按 endpoint 的 DefaultLength 补默认值。
                if (isset($data['length']) && (int)$data['length'] > 0) {
                    $request['length'] = (int)$data['length'];
                }
            }

            $result = self::requestUrl($request, $scene, $userId, $taskId, $withBillingMeta);
            if (!empty($result) && isset($result['content'])) {
                // ─── 文案质量校验：英文缺空格 / 外文乱码 ───
                // 仅对数组型 content 做校验：字符串型 content（如 AI 封面提示词 sn=9 返回的
                // JSON 串）传给 sanitizeArray 会因 array 类型约束抛 TypeError，而 TypeError
                // 属于 \Error，下方 catch(\Exception) 接不住，曾致 AI 封面 100% 失败回退首帧
                // （算力已在校验前扣除）。字符串也不宜包进数组清洗：空格修复会改写 JSON 键名。
                if (is_array($result['content'])) {
                    $sanitized = \app\common\service\TextQualityValidator::sanitizeArray($result['content']);
                    $result['content'] = CopyGuard::sanitizeValue($sanitized['content']);
                    if (!empty($sanitized['warnings'])) {
                        $result['warnings'] = $sanitized['warnings'];
                        \think\facade\Log::channel('automedia')->warning('文案质量校验发现问题: ' . json_encode([
                            'scene'    => $scene,
                            'task_id'  => $taskId,
                            'warnings' => $sanitized['warnings'],
                        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                    }
                } elseif (is_string($result['content'])) {
                    $trimmed = trim($result['content']);
                    if ($trimmed !== '' && $trimmed[0] !== '{' && $trimmed[0] !== '[') {
                        // 高级文案/标题常回整段字符串；包成数组后 content[0] 才是全文，不会变成第一个字节
                        $result['content'] = [CopyGuard::sanitizeText($result['content'])];
                    }
                }
                // 口播空行会把闪剪醒目模板挤成一坨；sn=7 分镜 / sn=9 JSON 封面要保留换行
                if (in_array($type, [4, 5, 6], true) && !in_array((int)($sn ?? -1), [7, 9], true)) {
                    $result['content'] = OralCopySanitizer::flattenOralContent($result['content']);
                }
                return $result;
            } else {
                throw new \Exception('生成失败：' . $result['message'] ?? '未知coze错误');
            }
        } catch (\Exception $e) {
            \think\facade\Log::channel('automedia')->info('copywriting失败' . $e->__toString());
            // 保留原始 code（如算力不足 4059），供上游按 TASK_TOKEN_ERROR 中断重试
            throw new \Exception($e->getMessage(), (int)$e->getCode(), $e);
        }
    }


    private static function requestUrl(array $request, string $scene, int $userId, string $taskId, bool $withBillingMeta = false)
    {
        try {

            [$tokenScene, $tokenCode] = match ($scene) {
                self::COPYWRITING_CREATE => ['shanjian_copywriting_create', AccountLogEnum::TOKENS_DEC_COZE_TEXT],
                self::NEWS_MIXCUT_TITLE => ['news_mixcut_title', AccountLogEnum::TOKENS_DEC_NEWS_MIXCUT_TITLE],
                self::COMBINED_PICTURE_TITLE => ['combined_picture_title', AccountLogEnum::TOKENS_DEC_COMBINED_PICTURE_TITLE],
                self::COZE_COPYWRITING => ['coze_copywriting',  AccountLogEnum::TOKENS_DEC_COZE_COPYWRITING],
                self::COZE_COPYWRITING_SENIOR => ['coze_copywriting_senior',  AccountLogEnum::TOKENS_DEC_COZE_COPYWRITING_SENIOR],
            }; //计费
            $unit = TokenLogService::checkToken($userId, $tokenScene); // 添加辅助参数
            $request['task_id'] = $taskId;
            $request['user_id'] = $userId;
            $request['now'] = time();
            switch ($scene) {
                case self::COPYWRITING_CREATE:
                    $response = \app\common\service\ToolsService::Shanjian()->text($request);
                    break;
                case self::NEWS_MIXCUT_TITLE:
                    $response = \app\common\service\ToolsService::Coze()->newsmixcuttitle($request);
                    break;
                case self::COMBINED_PICTURE_TITLE:
                    $response = \app\common\service\ToolsService::Coze()->title($request);
                    break;
                case self::COZE_COPYWRITING:
                    if (isset($request['channelVersion']) && $request['channelVersion'] == 19) {
                        $response = \app\common\service\ToolsService::Coze()->text($request);
                    } else {
                        $response = \app\common\service\ToolsService::Coze()->settext($request);
                    }
                    break;
                case self::COZE_COPYWRITING_SENIOR:
                        $response = \app\common\service\ToolsService::Coze()->setseniortext($request);
                    break;
                default:
            } //成功响应，需要扣费
            \think\facade\Log::channel('automedia')->info('获取文案返回参数2' . json_encode([
                'scene' => $scene,
                'token_scene' => $tokenScene,
                'task_id' => $taskId,
                'user_id' => $userId,
                'request' => $request,
                'response' => $response ?? null,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            if (isset($response['code']) && $response['code'] == 10000) {
                $points = $unit;
                if ($points > 0) {
                    $extra = [];
                    switch ($scene) {
                        case self::COPYWRITING_CREATE:
                            $extra = ['扣费项目' => '口播混剪视频文案生成', '算力单价' => $unit, '实际消耗算力' => $points];
                            break;
                        case self::NEWS_MIXCUT_TITLE:
                            $extra = ['生成文案条数' => 1, '算力单价' => $unit, '实际消耗算力' => $points];
                            break;
                        case self::COMBINED_PICTURE_TITLE:
                            $extra = ['生成标题条数' => 1, '算力单价' => $unit, '实际消耗算力' => $points];
                            break;
                        case self::COZE_COPYWRITING:
                            $extra = ['生成文案条数' => 1, '算力单价' => $unit, '实际消耗算力' => $points];
                            break;
                        case self::COZE_COPYWRITING_SENIOR:
                            $extra = ['生成文案条数' => 1, '算力单价' => $unit, '实际消耗算力' => $points];
                            break;
                        default:
                    }

                    //token扣除
                    User::userTokensChange($userId, $points);
                    //记录日志
                    AccountLogLogic::recordUserTokensLog(true, $userId, $tokenCode, $points, $taskId, $extra);
                }
                $data = $response['data'] ?? [];
                if ($withBillingMeta && is_array($data)) {
                    $data['_billing'] = [
                        'task_id'    => $taskId,
                        'token_code' => $tokenCode,
                        'points'     => $points,
                        'charged'    => $points > 0,
                    ];
                }
                return $data;
            }
            return $response;
        } catch (\Exception $e) {
            \think\facade\Log::channel('automedia')->info('获取文案异常' . json_encode([
                'scene' => $scene ?? '',
                'task_id' => $taskId,
                'user_id' => $userId,
                'request' => $request,
                'error' => $e->getMessage(),
                'code' => (int)$e->getCode(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            // 保留原始 code（如算力不足 4059），供上游按 TASK_TOKEN_ERROR 中断重试
            throw new \Exception($e->getMessage(), (int)$e->getCode(), $e);
        }
    }

    private static function getNewsMixcutDurationByTask(AutoDeviceSetting $task): int
    {
        $personaId = (int)($task->persona_id ?? 0);
        $userId = (int)($task->user_id ?? 0);
        if ($personaId <= 0 && !empty($task->device_code)) {
            $personaId = (int)SvDevice::where('device_code', $task->device_code)->value('persona_id');
        }
        if ($personaId <= 0 || $userId <= 0) {
            return AiPersonaSynthesisConfig::NEWS_MIXCUT_DURATION_DEFAULT;
        }

        $duration = AiPersonaSynthesisConfig::where('persona_id', $personaId)
            ->where('user_id', $userId)
            ->value('news_mixcut_duration');

        return AiPersonaSynthesisConfig::normalizeNewsMixcutDuration($duration);
    }
}
