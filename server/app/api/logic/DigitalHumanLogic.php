<?php

namespace app\api\logic;

use app\api\logic\material\FfmpegFileLogic;
use app\api\logic\service\TokenLogService;
use app\api\logic\shanjian\ShanjianAnchorLogic;
use app\common\enum\user\AccountLogEnum;
use app\common\logic\AccountLogLogic;
use app\common\model\aiPersona\AiPersonaDigitalAvatar;
use app\common\model\aiPersona\AiPersonaDigitalVoice;
use app\common\model\digitalHuman\DigitalHumanAnchor;
use app\common\model\file\File;
use app\common\model\human\HumanAnchor;
use app\common\model\material\FfmpegFile;
use app\common\model\shanjian\ShanjianAnchor;
use app\common\model\user\User;
use app\common\service\digitalHuman\ChanjingAnchorVideoValidator;
use app\common\service\digitalHuman\PendingAnchorTaskService;
use app\common\service\digitalHuman\PublicAnchorBindService;
use app\common\service\FileService;
use app\common\service\UserDisplaySanitizer;
use think\db\exception\DbException;
use think\facade\Db;
use think\facade\Log;

/**
 * 数字人形象合并查询逻辑（公共表+渠道表+闪剪表）
 */
class DigitalHumanLogic extends ApiLogic
{
    /**
     * 获取数字人形象列表（合并新旧数据）
     * @param array $params
     * @return array 包含总条数、分页数据的结果集
     * @throws DbException
     */
    public static function getDigitalHumanAnchorList(array $params): array
    {
        // is_pro：0=全部 1=普通数字人形象（含一克三中的标准形象） 2=专业数字人形象（一克三）
        $isPro = (int)($params['is_pro'] ?? 0);
        if ($isPro === 2) {
            return self::getDigitalHumanAnchorProList($params);
        }
        $userId        = self::$uid;
        $pageNo        = isset($params['page_no']) && $params['page_no'] > 0 ? (int)$params['page_no'] : 1;
        $pageSize      = isset($params['page_size']) && $params['page_size'] > 0 ? (int)$params['page_size'] : 10;
        $offset        = ($pageNo - 1) * $pageSize;
        $status        = $params['status'] ?? 0; //1 展示成功+生成中 2 只展示成功
        $filter        = $params['filter'] ?? 0; //1 过滤数字人 2 过滤闪剪
        $publicWhere   = [];
        $humanWhere    = [];
        $shanjianWhere = [];

        $commonWhere = [
            ['user_id', '=', $userId],
            ['delete_time', '=', null]
        ];

        // 展示生成中+成功（4=AI视频合成中）
        if ($status == 1) {
            $publicWhere   = [
                ['status', 'in', [0, 1, 2, 4]]
            ];
            $humanWhere    = [
                ['status', 'in', [0, 1]]
            ];
            $shanjianWhere = [
                ['status', 'in', [1, 3, 4, 5, 6]]
            ];
        }

        // 展示成功
        if ($status == 2) {
            $publicWhere   = [
                ['status', '=', 2]
            ];
            $humanWhere    = [
                ['status', '=', 1]
            ];
            $shanjianWhere = [
                ['status', '=', 6]
            ];
        }

        // 不同版本建表时的排序规则可能不同，合并前统一备注和以字符串保存的尺寸。
        $anchorRemark = Db::raw('CONVERT(remark USING utf8mb4) COLLATE utf8mb4_unicode_ci AS remark');
        $anchorWidth = Db::raw('CONVERT(width USING utf8mb4) COLLATE utf8mb4_unicode_ci AS width');
        $anchorHeight = Db::raw('CONVERT(height USING utf8mb4) COLLATE utf8mb4_unicode_ci AS height');

        //公共数字人表（新数据，主表）
        $queryPublic = Db::name('digital_human_anchor') // 对应 iw_digital_human_anchor
                         ->field([
                                     'id',
                                     'user_id',
                                     Db::raw("'' as anchor_id"),
                                     'name',
                                     'image as pic',  // 数字人封面
                                     'status', // 原生状态：0生成中 1部分完成 2已完成 3生成失败 4 AI视频合成中
                                     $anchorRemark, // 失败原因
                                     'result_url', // 视频链接
                                     'create_time',
                                     'update_time',
                                     $anchorWidth,
                                     $anchorHeight,
                                     'clone_mode',
                                     Db::raw("'public_anchor' as source_type"), // 标记数据来源：公共表
                                     Db::raw("0 as dh_id"), // 公共表无外键，默认0
                                     Db::raw("0 as model_version"), // 公共表无模型版本，默认0
                                     Db::raw("'' as extra_info") // 扩展字段（存储各表特有信息）
                                 ])
                         ->where($commonWhere)
                         ->where($publicWhere)
                         ->buildSql(); // 生成带括号的子查询字符串

        //数字人形象
        $queryHuman = Db::name('human_anchor') // 对应 iw_human_anchor
                        ->field([
                                    'id',
                                    'user_id',
                                    'anchor_id',
                                    'name',
                                    'pic',
                                    'status',
                                    $anchorRemark,
                                    'url as result_url',
                                    'create_time',
                                    'update_time',
                                    $anchorWidth,
                                    $anchorHeight,
                                    Db::raw("0 as clone_mode"),
                                    Db::raw("'human_anchor' as source_type"),
                                    'dh_id',
                                    'model_version',
                                    // 存储渠道表特有字段（按需扩展）
                                    Db::raw("JSON_OBJECT('type',type, 'width',width, 'height',height) as extra_info")
                                ])
                        ->where($commonWhere)
                        ->where($humanWhere)
                        //隐藏微聚
//                        ->where('model_version', 'in', [1, 7])
                        ->where('model_version', '=', 7)
                        ->where('dh_id', '=', 0)
                        ->where('create_time', '<', 1767249134) //只兼容2026年1月1日前的旧数据
                        ->buildSql();
        //闪剪形象
        $queryShanjian = Db::name('shanjian_anchor')
                           ->field([
                                       'id',
                                       'user_id',
                                       'anchor_id',
                                       'name',
                                       'pic',
                                       'status',
                                       $anchorRemark,
                                       'anchor_url as result_url',
                                       'create_time',
                                       'update_time',
                                       Db::raw("0 as width"),
                                       Db::raw("0 as height"),
                                       Db::raw("0 as clone_mode"),
                                       Db::raw("'shanjian_anchor' as source_type"), // 标记数据来源：闪剪表
                                       'dh_id',
                                       Db::raw("8 as model_version"), // 公共表无模型版本，默认0
                                       // 存储闪剪表特有字段（按需扩展）
                                       Db::raw("JSON_OBJECT('voice_id', voice_id, 'voice_model', voice_model) as extra_info")
                                   ])
                           ->where($commonWhere)
                           ->where($shanjianWhere)
                           ->where('dh_id', '=', 0)
                           ->where('create_time', '<', 1767249134) //只兼容2026年1月1日前的旧数据
                           ->buildSql();

        // 4. 合并三个子查询（UNION ALL）+ 分页 + 排序
        if ($filter == 1) {
            $unionSql = "{$queryPublic} UNION ALL {$queryShanjian}";
        } else if ($filter == 2) {
            $unionSql = "{$queryPublic} UNION ALL {$queryHuman}";
        } else {
            $unionSql = "{$queryPublic} UNION ALL {$queryHuman} UNION ALL {$queryShanjian}";
        }

        // 派生表别名 `t`，按创建时间倒序（最新数据在前）
        $lists = Db::table("({$unionSql}) AS t")
                   ->order('create_time', 'desc')
                   ->limit($offset, $pageSize)
                   ->select()
                   ->toArray();

        // 5. 计算总条数（三张表符合条件的记录数之和，效率高于UNION后count）
        $total = self::calcTotalCount($userId, $status, $filter, $isPro);

        // 6. 格式化数据：is_pro=1 取一克三中的标准（极速）形象
        $lists = self::formatListData(
            $lists,
            $isPro === 1 ? ShanjianAnchorLogic::CLONE_TYPE_FAST : 0
        );

        // 7. 返回统一格式结果
        return [
            'count'      => $total,
            'lists'      => $lists,
            'page_no'    => $pageNo,
            'page_size'  => $pageSize,
            'total_page' => (int)ceil($total / $pageSize)
        ];
    }

    /**
     * 获取专业数字人形象列表（一克三公共形象，仅闪剪专业克隆）
     * @param array $params
     * @return array 包含总条数、分页数据的结果集
     * @throws DbException
     */
    public static function getDigitalHumanAnchorProList(array $params): array
    {
        $userId   = self::$uid;
        $pageNo   = isset($params['page_no']) && $params['page_no'] > 0 ? (int)$params['page_no'] : 1;
        $pageSize = isset($params['page_size']) && $params['page_size'] > 0 ? (int)$params['page_size'] : 10;
        $offset   = ($pageNo - 1) * $pageSize;
        $status   = $params['status'] ?? 0; //1 展示成功+生成中 2 只展示成功

        // 专业克隆仅一克三公共形象才有，无旧渠道数据合并
        $publicWhere = [
            ['user_id', '=', $userId],
            ['delete_time', '=', null],
            ['clone_mode', '=', 3],
        ];

        // 展示生成中+成功（4=AI视频合成中）
        if ($status == 1) {
            $publicWhere[] = ['status', 'in', [0, 1, 2, 4]];
        }

        // 展示成功
        if ($status == 2) {
            $publicWhere[] = ['status', '=', 2];
        }

        // 字段投影与 anchorLists 公共表保持一致，另补 clone_mode 供格式化取专业形象
        $field = [
            'id',
            'user_id',
            Db::raw("'' as anchor_id"),
            'name',
            'image as pic',
            'status',
            'remark',
            'result_url',
            'create_time',
            'update_time',
            'width',
            'height',
            'clone_mode',
            Db::raw("'public_anchor' as source_type"),
            Db::raw("0 as dh_id"),
            Db::raw("0 as model_version"),
            Db::raw("'' as extra_info")
        ];

        $lists = Db::name('digital_human_anchor')
                   ->field($field)
                   ->where($publicWhere)
                   ->order('create_time', 'desc')
                   ->limit($offset, $pageSize)
                   ->select()
                   ->toArray();

        $total = Db::name('digital_human_anchor')->where($publicWhere)->count();

        // 强制取专业克隆形象 anchor_id；音色仍取极速记录
        $lists = self::formatListData($lists, ShanjianAnchorLogic::CLONE_TYPE_PRO);

        return [
            'count'      => $total,
            'lists'      => $lists,
            'page_no'    => $pageNo,
            'page_size'  => $pageSize,
            'total_page' => (int)ceil($total / $pageSize)
        ];
    }

    public static function createPublicAnchor(array $params)
    {
        try {
            $ai_type = $params['ai_type'] ?? 0;
            if (empty($params['name']) || empty($params['anchor_url'])|| empty($params['pic']) ) {
                throw new \Exception('缺少形象视频或者图片');
            }
            if ($ai_type == 0 && (empty($params['authorized_url']) || empty($params['authorized_pic']))) {
                throw new \Exception('缺少授权形象视频或者授权图片');
            }
            $durationError = ChanjingAnchorVideoValidator::validate((string)$params['anchor_url']);
            if ($durationError !== null) {
                throw new \Exception($durationError);
            }
            Log::channel('digital')->write('公共形象创建参数'.json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $unit = 0;
            if ($ai_type == 1){
                $unit = TokenLogService::checkToken(self::$uid, 'ai_shanjian_authorized_video');
            }
            //无需名称验证
//            $res = DigitalHumanAnchor::where('name', $params['name'])->findOrEmpty();
//            if (!$res->isEmpty()) {
//                throw new \Exception('名称已存在');
//            }
            $task_id = generate_unique_task_id();
            $cloneMode = (int)($params['clone_mode'] ?? 2);
            if (!in_array($cloneMode, [2, 3], true)) {
                $cloneMode = 2;
            }
            $dhInsert         = [
                'user_id'        => self::$uid,
                'name'           => $params['name'],
                'image'          => $params['pic'] ?? '',
                'task_ids'       => json_encode([
                                                    'shanjian'     => ['task_id' => '', 'status' => 0],
                                                    'shanjian_pro' => ['task_id' => '', 'status' => 0],
                                                    'weiju'        => ['task_id' => '', 'status' => 0],
                                                    'chanjing'     => ['task_id' => '', 'status' => 0]
                                                ]),
                'status'         => 0,
                'task_id'        => '',
                'ai_type'        => $ai_type,
                'clone_mode'     => $cloneMode,
                'result_url'     => FileService::setFileUrl($params['anchor_url']),
                'width'          => $params['width'] ?? 0,
                'height'         => $params['height'] ?? 0,
            ];

            if ($ai_type == 0) {
                $dhInsert['authorized_url'] = FileService::setFileUrl($params['authorized_url']);
                $dhInsert['authorized_pic'] = FileService::setFileUrl($params['authorized_pic']);
                $authData         = [
                    'user_id' => self::$uid,
                    'file_id' => File::where('uri', $dhInsert['authorized_url'])->value('id'),
                    'type'    => 20,
                    'uri'     => $params['authorized_url']
                ];
                FfmpegFileLogic::addFfmpegFile($authData);
            }else{
                $response = \app\common\service\ToolsService::Shanjian()->aiAuthoried($dhInsert);
                if (isset($response['code']) && $response['code'] == 10000) {
                    $points = $unit;
                    if ($points > 0) {
                        $extra = [];
                        //token扣除
                        User::userTokensChange(self::$uid, $points);
                        //记录日志
                        AccountLogLogic::recordUserTokensLog(true, self::$uid, AccountLogEnum::TOKENS_DEC_AI_SHANJIAN_AUTHORIZED_VIDEO, $points,  $task_id, $extra);
                    }
                }
            }
            $dh               = DigitalHumanAnchor::create($dhInsert);
            Log::channel('digital')->write('公共形象创建id'.$dh->id);
            $anchorData       = [
                'user_id' => self::$uid,
                'file_id' => File::where('uri', $dhInsert['result_url'])->value('id'),
                'type'    => 20,
                'uri'     => $params['anchor_url']
            ];
            Log::channel('ffmpeg')->write('ffmpeg转码1'.json_encode($anchorData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            FfmpegFileLogic::addFfmpegFile($anchorData);
            PendingAnchorTaskService::materialize('human');
            PendingAnchorTaskService::materialize('shanjian');
            self::$returnData = $dh->refresh()->toArray();
            return true;
        } catch (\Exception $exception) {
            self::setError($exception->getMessage());
            return false;
        }
    }

    public static function deletePublicAnchor(array $data)
    {
        Db::startTrans();
        try {
            $ids = self::normalizeDeleteIds($data);
            if (empty($ids)) {
                throw new \Exception('请选择要删除的形象');
            }
            $now = time();

            $thirdVoiceIds = ShanjianAnchor::whereIn('dh_id', $ids)
                ->whereNull('delete_time')
                ->where('voice_id', '<>', '')
                ->column('voice_id');
            $deleted = DigitalHumanAnchor::whereIn('id', $ids)->whereNull('delete_time')->update([
                'delete_time' => $now,
                'update_time' => $now,
            ]);
            $deleted += HumanAnchor::whereIn('dh_id', $ids)->whereNull('delete_time')->update([
                'delete_time' => $now,
                'update_time' => $now,
            ]);
            $deleted += ShanjianAnchor::whereIn('dh_id', $ids)->whereNull('delete_time')->update([
                'delete_time' => $now,
                'update_time' => $now,
            ]);
            $deleted += AiPersonaDigitalAvatar::whereIn('dh_id', $ids)->whereNull('delete_time')->update([
                'delete_time' => $now,
                'update_time' => $now,
            ]);
            if (!empty($thirdVoiceIds)) {
                $deleted += AiPersonaDigitalVoice::whereIn('third_voice_id', $thirdVoiceIds)
                    ->where('voice_id', 0)
                    ->whereNull('delete_time')
                    ->update([
                        'delete_time' => $now,
                        'update_time' => $now,
                    ]);
            }
            if (!$deleted) {
                throw new \Exception('形象不存在或已删除');
            }
            Db::commit();
            return true;
        } catch (\Exception $exception) {
            Db::rollback();
            self::setError($exception->getMessage());
            return false;
        }
    }

    private static function normalizeDeleteIds(array $data): array
    {
        $value = $data['id'] ?? ($data['ids'] ?? ($data['dh_id'] ?? []));
        if (is_string($value)) {
            $value = explode(',', $value);
        } elseif (!is_array($value)) {
            $value = [$value];
        }
        return array_values(array_unique(array_filter(array_map('intval', $value))));
    }

    public static function createDigitalHumanAnchorCron()
    {
        try {
            $lists = DigitalHumanAnchor::where('status', 0)->where('ai_type',0)->select();
            if ($lists->isEmpty()) {
                return true;
            }
            $lists = $lists->toArray();
            Log::channel('digital')->write('定时任务开启：' . json_encode($lists, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            foreach ($lists as $item) {
                $anchorFile = FfmpegFile::where('uri', '=', FileService::setFileUrl($item['result_url']))->findOrEmpty();
                $authFile   = FfmpegFile::where('uri', '=', $item['authorized_url'])->findOrEmpty();
                if ($anchorFile->isEmpty() || $authFile->isEmpty()) {
                    continue;
                }
                if (in_array($authFile->status, [0, 1, "0", "1"]) || in_array($anchorFile->status, [0, 1, "0", "1"])) {
//                    if ($file->status == 3) {
//                        $update['status'] = 3;
//                        $update['remark'] = '授权文件转码失败，请重试';
//                        DigitalHumanAnchor::update($update, ['id' => $item['id']]);
//                    }
                    continue;
                }
                $width = $item['width'] ?? 0;
                $height = $item['height'] ?? 0;
                // 使用形象素材的转码尺寸，授权视频的尺寸仅用于其自身。
                if ((int)$anchorFile->status === FfmpegFile::STATUS_SUCCESS
                    && (int)$anchorFile->width > 0 && (int)$anchorFile->height > 0) {
                    $width = $anchorFile->width;
                    $height = $anchorFile->height;
                    if ((int)$width !== (int)$item['width'] || (int)$height !== (int)$item['height']) {
                        DigitalHumanAnchor::where('id', $item['id'])->where('status', 0)->update([
                            'width' => $width,
                            'height' => $height,
                        ]);
                    }
                }

                Log::channel('digital')->write('定时任务执行：' . $item['id']);
                $shanjianData = [
                    'user_id'        => $item['user_id'],
                    'dh_id'          => $item['id'],
                    'name'           => $item['name'],
                    'anchor_url'     => FileService::getFileUrl($item['result_url']),
                    'pic'            => FileService::getFileUrl($item['image']),
                    'authorized_url' => FileService::getFileUrl($item['authorized_url']),
                    'authorized_pic' => empty($item['authorized_pic']) ? '' : FileService::getFileUrl($item['authorized_pic']),
                ];

                $chanjingData = [
                    'user_id'       => $item['user_id'],
                    'dh_id'         => $item['id'],
                    'name'          => $item['name'],
                    'url'           => FileService::getFileUrl($item['result_url']),
                    'pic'           => FileService::getFileUrl($item['image']),
                    'width'         => $width,
                    'height'        => $height,
                    'model_version' => 7
                ];
                $bool = HumanLogic::createAnchor($chanjingData);
                if ($bool){
                    ShanjianAnchorLogic::add($shanjianData);
                    if ((int)($item['clone_mode'] ?? 2) === 3) {
                        $shanjianData['resolution'] = self::resolveShanjianResolution($item['width'] ?? 0, $item['height'] ?? 0);
                        ShanjianAnchorLogic::addPro($shanjianData);
                    }
                }
            }
            return true;
        } catch (\Exception $exception) {
            echo $exception->getMessage();
            return false;
        }
    }

    /**
     * 按公共形象宽高短边判定闪剪专业克隆 resolution
     */
    public static function resolveShanjianResolution($width, $height): int
    {
        $w = (int)$width;
        $h = (int)$height;
        if ($w <= 0) {
            $w = 1080;
        }
        if ($h <= 0) {
            $h = 1080;
        }
        return min($w, $h) >= 2160 ? 2160 : 1080;
    }

    /**
     * 汇总公共形象的子克隆任务状态。
     * 蝉镜、闪剪极速以及一克三的专业闪剪全部成功后才算完成；
     * 任一子任务仍在生成时保持生成中，任一子任务失败才转失败。
     */
    public static function aggregatePublicAnchorStatus(
        int $currentStatus,
        int $cloneMode,
        int $fastStatus,
        int $proStatus,
        int $chanjingStatus
    ): int {
        $failed = in_array($fastStatus, [2, 5], true)
            || $chanjingStatus === 2
            || ($cloneMode === 3 && $proStatus === 2);
        if ($failed) {
            return 3;
        }

        // status=9 为会员到期冻结标记，语义等同于"曾成功"，收口时一并视为完成条件
        $allReady = in_array($fastStatus, [6, 9], true)
            && in_array($chanjingStatus, [1, 9], true)
            && ($cloneMode !== 3 || in_array($proStatus, [3, 9], true));
        if ($allReady) {
            return 2;
        }

        // 历史父状态可能已被提前写成完成；子任务未齐时不能继续展示完成。
        return $currentStatus === 2 ? 1 : $currentStatus;
    }

    public static function getDigitalHumanAnchorStatusCron()
    {
        // 1/4 本身就需要持续收敛；2 只复查 task_ids 尚未齐的异常旧数据，避免每分钟扫描全部已完成形象
        $lists = DigitalHumanAnchor::where(function ($query) {
            $query->whereIn('status', [1, 4])
                ->whereOr(function ($query2) {
                    $query2->where('status', 2)
                        ->where(function ($query3) {
                            // 已冻结(9)同样视为子任务已成功，避免修好收口后被每分钟重复扫出来重写
                            $query3
                                ->whereRaw("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(task_ids, '$.shanjian.status')), '') NOT IN ('6', '9')")
                                ->whereOrRaw("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(task_ids, '$.chanjing.status')), '') NOT IN ('1', '9')")
                                ->whereOr(function ($query4) {
                                    $query4->where('clone_mode', 3)
                                        ->whereRaw("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(task_ids, '$.shanjian_pro.status')), '') NOT IN ('3', '9')");
                                });
                        });
                });
        })->select();
        if ($lists->isEmpty()) {
            return true;
        }
        $lists = $lists->toArray();
        foreach ($lists as $item) {
            $task_ids = json_decode($item['task_ids'], true) ?? [];
            if (empty($task_ids)) {
                continue;
            }
            $ownerId   = (int)$item['user_id'];
            $cloneMode = (int)($item['clone_mode'] ?? 2);
            $shanjian  = PublicAnchorBindService::ownShanjian((int)$item['id'], $ownerId, ShanjianAnchorLogic::CLONE_TYPE_FAST);
            $shanjianPro = null;
            if ($cloneMode === 3) {
                $shanjianPro = PublicAnchorBindService::ownShanjian((int)$item['id'], $ownerId, ShanjianAnchorLogic::CLONE_TYPE_PRO);
            }
            //隐藏微聚
//            $weiju                           = HumanAnchor::where('model_version', 1)->where('dh_id', $item['id'])->find();
            $chanjing                        = PublicAnchorBindService::ownChanjing((int)$item['id'], $ownerId);
            $task_ids['shanjian']['task_id'] = $shanjian['task_id'] ?? '';
            $task_ids['shanjian']['status']  = $shanjian['status'] ?? 0;
            $task_ids['weiju']['task_id']    = $weiju['task_id'] ?? '';
            $task_ids['weiju']['status']     = $weiju['status'] ?? 0;
            $task_ids['chanjing']['task_id'] = $chanjing['task_id'] ?? '';
            $task_ids['chanjing']['status']  = $chanjing['status'] ?? 0;
            if ($cloneMode === 3) {
                $task_ids['shanjian_pro'] = $task_ids['shanjian_pro'] ?? ['task_id' => '', 'status' => 0];
                $task_ids['shanjian_pro']['task_id'] = $shanjianPro['task_id'] ?? '';
                $task_ids['shanjian_pro']['status']  = $shanjianPro['status'] ?? 0;
            }

            $update['task_ids'] = json_encode($task_ids);
            //隐藏微聚
//            if ($task_ids['shanjian']['status'] == 6 && $task_ids['weiju']['status'] == 1 && $task_ids['chanjing']['status'] == 1) {
            $update['status'] = self::aggregatePublicAnchorStatus(
                (int)$item['status'],
                $cloneMode,
                (int)($task_ids['shanjian']['status'] ?? 0),
                (int)($task_ids['shanjian_pro']['status'] ?? 0),
                (int)($task_ids['chanjing']['status'] ?? 0)
            );
            DigitalHumanAnchor::where('id', $item['id'])->update($update);
        }
        return true;
    }

    // status=0/1 超1小时缺子任务收口；status=4 超2小时写清卡点后失败
    public static function getDigitalHumanAnchorFailedStatusCron()
    {
        $lists = DigitalHumanAnchor::where('status', 'in', [0,1])->where('create_time', '<', time() - 3600)->select();
        if (!$lists->isEmpty()) {
            $lists = $lists->toArray();
            foreach ($lists as $item) {
                $task_ids = json_decode($item['task_ids'], true) ?? [];
                if (empty($task_ids)) {
                    continue;
                }
                $ownerId   = (int)$item['user_id'];
                $cloneMode = (int)($item['clone_mode'] ?? 2);
                $shanjian = PublicAnchorBindService::ownShanjian((int)$item['id'], $ownerId, ShanjianAnchorLogic::CLONE_TYPE_FAST);
                $shanjianPro = PublicAnchorBindService::ownShanjian((int)$item['id'], $ownerId, ShanjianAnchorLogic::CLONE_TYPE_PRO);
                //隐藏微聚
//            $weiju    = HumanAnchor::where('model_version', 1)->where('dh_id', $item['id'])->findOrEmpty();
                $chanjing = PublicAnchorBindService::ownChanjing((int)$item['id'], $ownerId);
                // ai_type=1 只走蝉镜；ai_type=0 需蝉镜+闪剪都有子任务；一克三还需专业子任务
                $aiType = (int)($item['ai_type'] ?? 0);
                // 分发前占位行还没有上游任务，不能当成渠道已提交
                $chanjingReady = !empty($chanjing) && trim((string)$chanjing->anchor_id) !== '';
                $shanjianReady = !empty($shanjian) && trim((string)$shanjian->task_id) !== '';
                $shanjianProReady = !empty($shanjianPro) && trim((string)$shanjianPro->task_id) !== '';
                $failed = $aiType === 1
                    ? !$chanjingReady
                    : (!$chanjingReady || !$shanjianReady || ($cloneMode === 3 && !$shanjianProReady));
                if ($failed) {
                    $update['status'] = 3;
                    $update['remark'] = '形象生成失败';
                    DigitalHumanAnchor::where('id', $item['id'])->update($update);
                    HumanAnchor::where('dh_id', $item['id'])
                        ->where('user_id', $ownerId)
                        ->where('model_version', 7)
                        ->where('anchor_id', '')
                        ->update(['status' => 2, 'remark' => '形象生成失败']);
                    ShanjianAnchor::where('dh_id', $item['id'])
                        ->where('user_id', $ownerId)
                        ->where('task_id', '')
                        ->update(['status' => 2, 'remark' => '形象生成失败']);
                }
            }
        }

        self::closeStuckStatus4();
        return true;
    }

    /** status=4 且超过两小时无进展 → 失败，remark 写清卡在哪一步 */
    private static function closeStuckStatus4(): void
    {
        $deadline = time() - 7200;
        // 在 SQL 层按 unix 时间筛，避免 toArray 把时间格式化成日期串后 (int)'2026-…' = 2026 被当成已超时
        $lists = DigitalHumanAnchor::where('status', 4)
            ->where(function ($q) use ($deadline) {
                $q->where(function ($q1) use ($deadline) {
                    $q1->where('update_time', '>', 0)->where('update_time', '<', $deadline);
                })->whereOr(function ($q2) use ($deadline) {
                    $q2->where(function ($q3) {
                        $q3->whereNull('update_time')->whereOr('update_time', '=', 0);
                    })->where('create_time', '<', $deadline);
                });
            })
            ->select();
        if ($lists->isEmpty()) {
            return;
        }
        foreach ($lists as $item) {
            $row = is_array($item) ? $item : $item->toArray();
            $ts  = self::parseUnixTime($row['update_time'] ?? 0);
            if ($ts <= 0) {
                $ts = self::parseUnixTime($row['create_time'] ?? 0);
            }
            if ($ts <= 0 || $ts >= $deadline) {
                continue;
            }
            $remark = PublicAnchorBindService::diagnoseStatus4Stuck($row);
            DigitalHumanAnchor::where('id', $row['id'])->where('status', 4)->update([
                'status' => 3,
                'remark' => $remark,
            ]);
            Log::channel('digital')->write(
                '公共形象status=4超时收口：id=' . $row['id'] . ' user_id=' . $row['user_id'] . ' remark=' . $remark
            );
        }
    }

    /** 兼容 unix 秒、日期串；禁止 (int)'2026-09-08 12:00:00' 变成 2026 */
    private static function parseUnixTime($value): int
    {
        if ($value === null || $value === '' || $value === false) {
            return 0;
        }
        if (is_numeric($value)) {
            $n = (int)$value;
            return $n > 1_000_000_000 ? $n : 0;
        }
        $ts = strtotime((string)$value);
        return $ts !== false ? $ts : 0;
    }

    /**
     * 公共数字人失败退费
     */
    public static function digitalHumanAnchorReturnCron()
    {
        $lists = DigitalHumanAnchor::where('status', '=', 3)->select();
        if ($lists->isEmpty()) {
            return true;
        }
        Log::channel('digital')->write('退费查询：' . json_encode($lists, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $lists = $lists->toArray();
        foreach ($lists as $item) {
            $order    = false;
            $task_ids = json_decode($item['task_ids'], true) ?? [];
            if (empty($task_ids)) {
                continue;
            }
            $ownerId   = (int)$item['user_id'];
            $cloneMode = (int)($item['clone_mode'] ?? 2);
            $shanjian = PublicAnchorBindService::ownShanjian((int)$item['id'], $ownerId, ShanjianAnchorLogic::CLONE_TYPE_FAST);
            $shanjianPro = PublicAnchorBindService::ownShanjian((int)$item['id'], $ownerId, ShanjianAnchorLogic::CLONE_TYPE_PRO);
//            $weiju    = HumanAnchor::where('model_version', 1)->where('dh_id', $item['id'])->findOrEmpty();
            $chanjing = PublicAnchorBindService::ownChanjing((int)$item['id'], $ownerId);
//            if ($shanjian->isEmpty() || $weiju->isEmpty() || $chanjing->isEmpty()) {
            $aiType = (int)($item['ai_type'] ?? 0);
            // AI 授权视频合成后才提交闪剪，此前可能没有闪剪子任务。
            if (empty($chanjing) || ($aiType !== 1 && empty($shanjian))) {
                continue;
            }
            if ($cloneMode === 3 && empty($shanjianPro)) {
                continue;
            }
            Log::channel('digital')->write('退费处理开始：' . $item['id']);

            $task_ids['shanjian']['task_id'] = $shanjian['task_id'] ?? '';
            $task_ids['shanjian']['status']  = $shanjian['status'] ?? 0;
            $task_ids['weiju']['task_id']    = $weiju['task_id'] ?? '';
            $task_ids['weiju']['status']     = $weiju['status'] ?? 0;
            $task_ids['chanjing']['task_id'] = $chanjing['task_id'] ?? '';
            $task_ids['chanjing']['status']  = $chanjing['status'] ?? 0;
            if ($cloneMode === 3) {
                $task_ids['shanjian_pro'] = $task_ids['shanjian_pro'] ?? ['task_id' => '', 'status' => 0];
                $task_ids['shanjian_pro']['task_id'] = $shanjianPro['task_id'] ?? '';
                $task_ids['shanjian_pro']['status']  = $shanjianPro['status'] ?? 0;
            }
            $update['task_ids']              = json_encode($task_ids);

            $publicAnchor = DigitalHumanAnchor::where('id', $item['id'])->find();
            // task_ids 未变化时不再重复写库，避免无法退费的失败单每轮空转写放大
            if ($publicAnchor['task_ids'] !== $update['task_ids']) {
                DigitalHumanAnchor::where('id', $item['id'])->update($update);
            }
            $task_ids = json_decode($update['task_ids'], true);

            if ($aiType === 1) {
                // 补退已失败的闪剪极速形象费用。
                if ($cloneMode === 2 && (int)($shanjian->status ?? 0) === 2) {
                    try {
                        self::refundTokens($ownerId, (string)$shanjian->task_id, AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_SHANJIAN);
                    } catch (\Throwable $e) {
                        Log::channel('digital')->error('闪剪形象失败退费异常：' . $shanjian->task_id . '，' . $e->getMessage());
                    }
                }
                if ((int)$chanjing->status === 2) {
                    self::refundTokens($chanjing->user_id, (string)$chanjing->task_id, AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_CHANJING);
                    $chanjing->remark = '公共数字人合成失败';
                    $chanjing->save();
                    $task_ids['chanjing']['task_id'] = $chanjing->task_id ?? '';
                    $task_ids['chanjing']['status']  = (int)$chanjing->status;
                    DigitalHumanAnchor::where('id', $item['id'])->update(['task_ids' => json_encode($task_ids)]);
                }
                Log::channel('digital')->write('退费处理结束：' . $item['id']);
                continue;
            }

//            if (($task_ids['shanjian']['status'] == 2 || $task_ids['shanjian']['status'] == 5) && $task_ids['weiju']['status'] == 1 && $task_ids['chanjing']['status'] == 1) {
            if (($task_ids['shanjian']['status'] == 2 || $task_ids['shanjian']['status'] == 5) && in_array($task_ids['chanjing']['status'], [1, 9], true)) {
                if ($cloneMode === 3 && !empty($shanjianPro)
                    && !self::refundMiddleCloneModeThree((int)$item['id'], $shanjian, $shanjianPro, $chanjing)) {
                    Log::channel('digital')->write('中台一克三整单退款失败，等待重试：' . $item['id']);
                    continue;
                }
                // weiju失败退费
//                self::refundTokens($weiju->user_id, $weiju->task_id, AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR);
//                $weiju->status = 2;
//                $weiju->remark = '公共数字人合成失败';
//                $weiju->save();
                // shanjian失败退费
                self::refundTokens($shanjian->user_id, $shanjian->task_id, AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_SHANJIAN);
                $shanjian->status = 2;
                if ($item['ai_type'] == 0){
                    $chanjing->remark = '公共数字人合成失败';
                    $shanjian->remark = '公共数字人合成失败';
                }
                $shanjian->save();
                // chanjing失败退费
                self::refundTokens($chanjing->user_id, $chanjing->task_id, AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_CHANJING);
                $chanjing->status = 2;
                $chanjing->save();
                if ($cloneMode === 3 && !empty($shanjianPro)) {
                    self::refundTokens($shanjianPro->user_id, $shanjianPro->task_id, AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_SHANJIAN_PRO);
                    $shanjianPro->status = 2;
                    if ($item['ai_type'] == 0) {
                        $shanjianPro->remark = '公共数字人合成失败';
                    }
                    $shanjianPro->save();
                }
                $order = true;
            } else
//                if ($task_ids['shanjian']['status'] == 6 && $task_ids['weiju']['status'] == 2 && $task_ids['chanjing']['status'] == 1) {
                if (in_array($task_ids['shanjian']['status'], [6, 9], true) && in_array($task_ids['chanjing']['status'], [1, 9], true)) {
                    if ($cloneMode === 3 && !empty($shanjianPro)
                        && !self::refundMiddleCloneModeThree((int)$item['id'], $shanjian, $shanjianPro, $chanjing)) {
                        Log::channel('digital')->write('中台一克三整单退款失败，等待重试：' . $item['id']);
                        continue;
                    }
                    // shanjian失败退费
                    self::refundTokens($shanjian->user_id, $shanjian->task_id, AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_SHANJIAN);
                    $shanjian->status = 2;
                    if ($item['ai_type'] == 0){
                        $chanjing->remark = '公共数字人合成失败';
                        $shanjian->remark = '公共数字人合成失败';
                    }

                    $shanjian->save();
                    // chanjing失败退费
                    self::refundTokens($chanjing->user_id, $chanjing->task_id, AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_CHANJING);
                    $chanjing->status = 2;
                    $chanjing->save();
                    if ($cloneMode === 3 && !empty($shanjianPro)) {
                        self::refundTokens($shanjianPro->user_id, $shanjianPro->task_id, AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_SHANJIAN_PRO);
                        $shanjianPro->status = 2;
                        if ($item['ai_type'] == 0) {
                            $shanjianPro->remark = '公共数字人合成失败';
                        }
                        $shanjianPro->save();
                    }
                    $order = true;
                } else if ($cloneMode === 3 && (($task_ids['shanjian_pro']['status'] ?? 0) == 2) && in_array($task_ids['chanjing']['status'], [1, 9], true)) {
                    if (!self::refundMiddleCloneModeThree((int)$item['id'], $shanjian, $shanjianPro, $chanjing)) {
                        Log::channel('digital')->write('中台一克三整单退款失败，等待重试：' . $item['id']);
                        continue;
                    }
                    // 专业克隆失败时退专业费，并连带退极速/禅镜（对齐现有公共失败退费策略）
                    self::refundTokens($shanjianPro->user_id, $shanjianPro->task_id, AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_SHANJIAN_PRO);
                    $shanjianPro->status = 2;
                    if ($item['ai_type'] == 0) {
                        $chanjing->remark = '公共数字人合成失败';
                        $shanjian->remark = '公共数字人合成失败';
                        $shanjianPro->remark = '公共数字人合成失败';
                    }
                    $shanjianPro->save();
                    self::refundTokens($shanjian->user_id, $shanjian->task_id, AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_SHANJIAN);
                    $shanjian->status = 2;
                    $shanjian->save();
                    self::refundTokens($chanjing->user_id, $chanjing->task_id, AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_CHANJING);
                    $chanjing->status = 2;
                    $chanjing->save();
                    $order = true;
                }
//                else if ($task_ids['shanjian']['status'] == 6 && $task_ids['weiju']['status'] == 1 && $task_ids['chanjing']['status'] == 2) {
//                        // shanjian失败退费
//                        self::refundTokens($shanjian->user_id, $shanjian->task_id, AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR_SHANJIAN);
//                        $shanjian->status = 2;
//                        $shanjian->remark = '公共数字人合成失败';
//                        $shanjian->save();
//                        // chanjing失败退费
//                        self::refundTokens($weiju->user_id, $weiju->task_id, AccountLogEnum::TOKENS_DEC_HUMAN_AVATAR);
//                        $chanjing->status = 2;
//                        $chanjing->remark = '公共数字人合成失败';
//                        $chanjing->save();
//                        $order = true;
//                    }

            if ($order) {
                $task_ids['shanjian']['task_id'] = $shanjian['task_id'] ?? '';
                $task_ids['shanjian']['status']  = $shanjian->status ?? 0;
                $task_ids['weiju']['task_id']    = $weiju['task_id'] ?? '';
                $task_ids['weiju']['status']     = $weiju->status ?? 0;
                $task_ids['chanjing']['task_id'] = $chanjing['task_id'] ?? '';
                $task_ids['chanjing']['status']  = $chanjing->status ?? 0;
                if ($cloneMode === 3 && !empty($shanjianPro)) {
                    $task_ids['shanjian_pro'] = $task_ids['shanjian_pro'] ?? ['task_id' => '', 'status' => 0];
                    $task_ids['shanjian_pro']['task_id'] = $shanjianPro->task_id ?? '';
                    $task_ids['shanjian_pro']['status']  = $shanjianPro->status ?? 0;
                }
                $update['task_ids']              = json_encode($task_ids);
                DigitalHumanAnchor::where('id', $item['id'])->update($update);
            }
            Log::channel('digital')->write('退费处理结束：' . $item['id']);

        }
        return true;
    }

    /**
     * 将站长端已判定的一克三整单退款同步到中台。
     * 中台接口按任务幂等，网络超时后可以安全重试。
     */
    private static function refundMiddleCloneModeThree(
        int $digitalHumanId,
        $shanjian,
        $shanjianPro,
        $chanjing
    ): bool {
        try {
            $response = \app\common\service\ToolsService::Shanjian()->batchRefund([
                'request_id' => 'digital-human-refund:' . $digitalHumanId,
                'reason' => '一克三任一克隆失败，整单退款',
                'tasks' => [
                    [
                        'station_task_id' => (string)$shanjian->task_id,
                        'platform' => 'shanjian',
                        'action' => 'shanjian_fast_train',
                    ],
                    [
                        'station_task_id' => (string)$shanjianPro->task_id,
                        'platform' => 'shanjian',
                        'action' => 'shanjian_train_pro',
                    ],
                    [
                        'station_task_id' => (string)$chanjing->task_id,
                        'platform' => 'chanjing_human',
                        'action' => 'chanjing_avatar',
                    ],
                ],
            ]);
            return isset($response['code']) && (int)$response['code'] === 10000;
        } catch (\Throwable $e) {
            Log::channel('digital')->write(
                '中台一克三整单退款请求异常：' . $digitalHumanId . '，' . $e->getMessage()
            );
            return false;
        }
    }

    /**
     * @desc 退费
     * @param int $userId
     * @param int $id
     * @param string $taskId
     * @return bool
     */
    public static function refundTokens(int $userId, string $taskId, int $typeID): bool
    {
        AccountLogLogic::refundTaskOnce((int)$userId, (int)$typeID, (string)$taskId);
        return true;
    }

    /**
     * 计算三张表的总记录数（避免UNION后count效率低）
     * @param int $userId 用户ID
     * @return int 总条数
     */
    private static function calcTotalCount(int $userId, int $status, int $filter, int $isPro = 0): int
    {
        $publicWhere   = [];
        $humanWhere    = [];
        $shanjianWhere = [];
        $where         = [
            ['user_id', '=', $userId],
            ['delete_time', '=', null]
        ];
        if ($status == 1) {
            $publicWhere   = [
                ['status', 'in', [0, 1, 2, 4]]
            ];
            $humanWhere    = [
                ['status', 'in', [0, 1]]
            ];
            $shanjianWhere = [
                ['status', 'in', [1, 3, 4, 5, 6]]
            ];
        }

        // 展示成功
        if ($status == 2) {
            $publicWhere   = [
                ['status', '=', 2]
            ];
            $humanWhere    = [
                ['status', '=', 1]
            ];
            $shanjianWhere = [
                ['status', '=', 6]
            ];
        }

        $countPublic   = Db::name('digital_human_anchor')->where($where)->where($publicWhere)->count();
        //隐藏微聚
//        $countHuman    = Db::name('human_anchor')->where($where)->where($humanWhere)->where('dh_id', '=', 0)->where('create_time', '<', 1767249134)->where('model_version', 'in', [1, 7])->count();
        $countHuman    = Db::name('human_anchor')->where($where)->where($humanWhere)->where('dh_id', '=', 0)->where('create_time', '<', 1767249134)->where('model_version', '=', 7)->count();
        $countShanjian = Db::name('shanjian_anchor')->where($where)->where($shanjianWhere)->where('dh_id', '=', 0)->where('create_time', '<', 1767249134)->count();

        if ($filter == 1) {
            $total = $countPublic + $countShanjian;
        } else if ($filter == 2) {
            $total = $countPublic + $countHuman;
        } else {
            $total = $countPublic + $countHuman + $countShanjian;
        }
        return $total;
    }

    /**
     * 格式化列表数据（时间戳转日期、空值处理）
     * @param array $lists 原始查询数据
     * @return array 格式化后的数据
     */
    private static function formatListData(array $lists, int $cloneType = 0): array
    {
        foreach ($lists as &$item) {
            $item['create_time'] = $item['create_time'] ? date('Y-m-d H:i:s', $item['create_time']) : '';
            $item['update_time'] = $item['update_time'] ? date('Y-m-d H:i:s', $item['update_time']) : '';
            $item['pic']         = !empty($item['pic']) ? FileService::getFileUrl($item['pic']) : '';
            $item['result_url']  = !empty($item['result_url']) ? FileService::getFileUrl($item['result_url']) : '';
            $item['remark']      = $item['remark'] ?? '';
            $item['extra_info']  = !empty($item['extra_info']) ? json_decode($item['extra_info'], true) : '';
            if ((int)($item['model_version'] ?? -1) === 0) {
                $ownerId            = (int)($item['user_id'] ?? 0);
                $weiju              = PublicAnchorBindService::ownWeiju((int)$item['id'], $ownerId);
                $chanjing           = PublicAnchorBindService::ownChanjing((int)$item['id'], $ownerId);
                $cloneMode          = (int)($item['clone_mode'] ?? 2);
                $shanjianFast       = PublicAnchorBindService::ownShanjian((int)$item['id'], $ownerId, ShanjianAnchorLogic::CLONE_TYPE_FAST);
                $shanjianPro        = $cloneMode === 3
                    ? PublicAnchorBindService::ownShanjian((int)$item['id'], $ownerId, ShanjianAnchorLogic::CLONE_TYPE_PRO)
                    : null;
                // 指定 cloneType 时强制取对应渠道形象（1极速/2专业）；默认一克三优先专业 anchor_id
                // 音色始终取极速记录（专业不串联音色）
                $shanjianDisplay = match (true) {
                    $cloneType === ShanjianAnchorLogic::CLONE_TYPE_PRO  => $shanjianPro,
                    $cloneType === ShanjianAnchorLogic::CLONE_TYPE_FAST => $shanjianFast,
                    default => ($cloneMode === 3 && !empty($shanjianPro) && !empty($shanjianPro->anchor_id))
                        ? $shanjianPro
                        : $shanjianFast,
                };
                $item['anchor_ids'] = [
                    'weiju_anchor_id'    => $weiju->anchor_id ?? '',
                    'chanjing_anchor_id' => $chanjing->anchor_id ?? '',
                    'shanjian_anchor_id' => !empty($shanjianDisplay) ? ($shanjianDisplay->anchor_id ?? '') : '',
                ];
                $item['extra_info'] = [
                    'width'             => $weiju->width ?? ($chanjing->width ?? ''),
                    'height'            => $weiju->height ?? ($chanjing->height ?? ''),
                    'shanjian_voice_id' => !empty($shanjianFast) ? ($shanjianFast->voice_id ?? '') : '',
                ];
                // 普通列表：标准渠道就绪可提前展示已完成；一克三还要等专业克隆到终态
                if ($cloneType === ShanjianAnchorLogic::CLONE_TYPE_FAST) {
                    $fastOk     = !empty($shanjianFast) && (int)($shanjianFast->status ?? 0) === 6;
                    $chanjingOk = !empty($chanjing) && (int)($chanjing->status ?? 0) === 1;
                    $proOk      = $cloneMode !== 3 || (!empty($shanjianPro) && (int)($shanjianPro->status ?? 0) === 3);
                    if ($fastOk && $chanjingOk && $proOk) {
                        $item['status'] = 2;
                    }
                }else if ($cloneType === ShanjianAnchorLogic::CLONE_TYPE_PRO){
                    $fastOk     = !empty($shanjianFast) && (int)($shanjianFast->status ?? 0) === 6;
                    $chanjingOk = !empty($chanjing) && (int)($chanjing->status ?? 0) === 1;
                    $proOk      = $cloneMode === 3
                                  && (!empty($shanjianPro) && (int)($shanjianPro->status ?? 0) === 3);
                    if (!empty($shanjianPro) && $shanjianPro->status === 2){
                        $item['status'] = 3;
                    }else if ($fastOk && $chanjingOk && $proOk) {
                        $item['status'] = 2;
                    }else if ($fastOk && $chanjingOk && !$proOk){
                        $item['status'] = 1;
                    }
                }
                $item['status'] = self::aggregatePublicAnchorStatus(
                    (int)$item['status'],
                    $cloneMode,
                    (int)($shanjianFast->status ?? 0),
                    (int)($shanjianPro->status ?? 0),
                    (int)($chanjing->status ?? 0)
                );
                $item['status_text'] = PublicAnchorBindService::publicStatusText((int)$item['status']);
            } else {
                $item['anchor_ids'] = [];
            }
            $item = UserDisplaySanitizer::digitalHumanAnchorItem($item);
        }
        unset($item);

        return $lists;
    }

    public static function createDigitalHumanAnchorAiCron()
    {
        try {
            $lists = DigitalHumanAnchor::where('status', 0)->where('ai_type',1)->limit(6)->select();
            if ($lists->isEmpty()) {
                return true;
            }
            $lists = $lists->toArray();
            Log::channel('digital')->write('ai授权视频生成定时任务开启：' . json_encode($lists, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            foreach ($lists as $item) {
                $anchorFile = FfmpegFile::where('uri', '=', FileService::setFileUrl($item['result_url']))->findOrEmpty();
                if ($anchorFile->isEmpty()) {
                    continue;
                }

                if ( in_array($anchorFile->status, [0, 1, "0", "1"])) {
                    continue;
                }
                if ($anchorFile->status == 3){
                    $anchorFile->width = $item['width'];
                    $anchorFile->height = $item['height'];
                }

                Log::channel('digital')->write('ai授权视频定时任务执行：' . $item['id']);

                $chanjingData = [
                    'user_id'       => $item['user_id'],
                    'dh_id'         => $item['id'],
                    'name'          => $item['name'],
                    'url'           => FileService::getFileUrl($item['result_url']),
                    'pic'           => FileService::getFileUrl($item['image']),
                    'width'         => $anchorFile->width,
                    'height'        => $anchorFile->height,
                    'model_version' => 7
                ];

                // 仅成功提交蝉镜后置 status=4；失败时 createAnchor 已写 status=3，不可再覆盖成生成中
                $ok = HumanLogic::createAnchor($chanjingData);
                $update = [
                    'width'  => $anchorFile->width,
                    'height' => $anchorFile->height,
                ];
                if ($ok) {
                    $update['status']      = 4;
                    $update['update_time'] = time();
                } else {
                    Log::channel('digital')->write(
                        'ai授权视频蝉镜形象创建失败: id=' . $item['id'] . ' err=' . (HumanLogic::getError() ?: '')
                    );
                    $current = DigitalHumanAnchor::where('id', $item['id'])->find();
                    if ($current && (int)$current->status === 0) {
                        $update['status'] = 3;
                        $update['remark'] = HumanLogic::getError() ?: '形象合成失败';
                    }
                }
                DigitalHumanAnchor::where('id', $item['id'])->update($update);
            }
            return true;
        } catch (\Exception $exception) {
            Log::channel('digital')->write('ai授权视频定时失败：' . $exception->getMessage());
            echo $exception->getMessage();
            return false;
        }
    }

    public static function supplement()
    {
        try {
            $lists = DigitalHumanAnchor::where('status', 2)->where('width', '=', '')->select();
            if ($lists->isEmpty()){
                return true;
            }
            $lists = $lists->toArray();

            foreach ($lists as $item){
                $item['task_ids'] = json_decode($item['task_ids'], true);
                $weiju_task_id = $item['task_ids']['weiju']['task_id'];
                $chanjing_task_id = $item['task_ids']['chanjing']['task_id'];
                if (!empty($weiju_task_id)){
                    $weiju = HumanAnchor::where('task_id', $weiju_task_id)->findOrEmpty();
                    if (!$weiju->isEmpty()){
                        $weiju_width = $weiju->width;
                        $weiju_height = $weiju->height;
                    }
                }
                if (!empty($chanjing_task_id)){
                    $chanjing = HumanAnchor::where('task_id', $chanjing_task_id)->findOrEmpty();
                    if (!$chanjing->isEmpty()){
                        $chanjing_width = $chanjing->width;
                        $chanjing_height = $chanjing->height;
                    }
                }
                $update = [
                    'width' => $chanjing_width ?? $weiju_width ?? '',
                    'height' => $chanjing_height ?? $weiju_height ?? '',
                ];
                DigitalHumanAnchor::where('id', $item['id'])->update($update);
            }
            return true;
        } catch (\Exception $exception) {
            Log::channel('digital')->write('补充视频宽高失败：' . $exception->getMessage());
            echo $exception->getMessage();
            return false;
        }
    }
}
