<?php


namespace app\common\enum;

/**
 * 设备枚举
 * Class DeviceEnum
 * @package app\common\enum
 */
class DeviceEnum
{
    const APP_VERSION = '2.9.03';
    const APP_WECHAT = "微信"; // 微信/视频号
    const APP_XHS = "小红书"; // 小红书
    const APP_DY = "抖音"; // 抖音
    const APP_KS = "快手"; // 快手

    const TASK_TYPE_PUBLISH = 1; // 发布图文/视频
    const TASK_TYPE_TAKEOVER = 2; // 私信接管
    const TASK_TYPE_ACTIVE = 3; // 自动养号
    const TASK_TYPE_CLUES = 4; // 视频号获客
    const TASK_TYPE_FRIENDS = 5; // 自动加好友
    const TASK_TYPE_TOUCH = 6; // 截流获客
    const TASK_TYPE_WECHAT_CIRCLE = 7; // 朋友圈发布
    const TASK_TYPE_WECHAT_CIRCLE_THUMB_COMMENT = 8; // 朋友圈点赞评论
    const TASK_TYPE_CLUES_WECHAT = 9; // 视频号获客加微任务
    const TASK_TYPE_WECHAT_RPA = 10; // 个微rpa任务
    const TASK_TYPE_SAME_CITY_EXPOSURE = 12; //同城曝光任务
    const TASK_TYPE_SAME_CITY_CUTOFF = 13; //同城截流任务
    const TASK_TYPE_GROUP_BUY = 14; // 团购任务
    const TASK_TYPE_SPH_THUMB = 15; // 视频号点赞
    const TASK_TYPE_VIRAL_REWRITER = 16; // 爆款仿写任务
    const TASK_TYPE_PRECISE_CLUES = 17; // 精准获客任务
    const TASK_TYPE_DY_SEARCH = 18; // 抖音获客
    const TASK_TYPE_DY_SEARCH_WECHAT = 19; // 抖音获客加微
    const TASK_TYPE_DY_COMMENT_LEADS = 20; // 抖音评论区获客
    const TASK_TYPE_DY_COMMENT_LEADS_WECHAT = 29; // 抖音评论区获客加微

    # 自动化任务类型
    const AUTO_TYPE_CLUES = 21; // 获客
    const AUTO_TYPE_PUBLISH = 22; // 发布
    const AUTO_TYPE_WECHAT_CIRCLE = 23; // 客户互动
    const AUTO_TYPE_COMMENT_CLUE = 24; // 评论区获客
    const AUTO_TYPE_WECHAT_FRIEND = 25; // 微信加v
    const AUTO_TYPE_ACTIVE = 26; // 养号
    const AUTO_TYPE_CLEAN_PHONE = 27; // 清理手机
    const AUTO_TYPE_TAKE_OVER = 28; // 私信接管



    const ACCOUNT_TYPE_SPH = 1; // 视频号
    const ACCOUNT_TYPE_XHS = 3; // 小红书
    const ACCOUNT_TYPE_DY = 4; // 抖音
    const ACCOUNT_TYPE_KS = 5; // 快手

    const PUBLISH_PLATFORM_SPH = 1; // 视频号
    const PUBLISH_PLATFORM_WX = 2; // 微信
    const PUBLISH_PLATFORM_XHS = 3; // 小红书
    const PUBLISH_PLATFORM_DY = 4; // 抖音
    const PUBLISH_PLATFORM_KS = 5; // 快手



    const TASK_STATUS_WAIT = 0; // 待执行
    const TASK_STATUS_RUNNING = 1; // 执行中
    const TASK_STATUS_FINISHED = 2; // 已完成
    const TASK_STATUS_FAILED = 3; // 失败
    const TASK_STATUS_INTERRUPTED = 4; //中断

    const DEVICE_STATUS_ONLINE = 1; // 在线
    const DEVICE_STATUS_OFFLINE = 0; // 离线
    const DEVICE_STATUS_WORKING = 2; // 运行中

    const TASK_SOURCE_PUBLISH = 1; // 发布
    const TASK_SOURCE_TAKEOVER = 2; // 接管
    const TASK_SOURCE_ACTIVE = 3; // 养号
    const TASK_SOURCE_CLUES = 4; // 获客
    const TASK_SOURCE_FRIENDS = 5; // 加好友
    const TASK_SOURCE_TOUCH = 6; // 截流获客
    const TASK_SOURCE_WECHAT_CIRCLE_PUBLISH = 7; // 朋友圈发布
    const TASK_SOURCE_WECHAT_CIRCLE_THUMB_COMMENT = 8; // 朋友圈点赞评论
    const TASK_SOURCE_CLUES_WECHAT = 9; // 视频号获客加微任务
    const TASK_SOURCE_WECHAT_RPA = 10; // 个微rpa任务
    const TASK_SOURCE_SAME_CITY_EXPOSURE = 12; //同城曝光任务
    const TASK_SOURCE_SAME_CITY_CUTOFF = 13; //同城截流任务
    const TASK_SOURCE_GROUP_BUY = 14; // 团购截流任务
    const TASK_SOURCE_SPH_THUMB = 15; // 视频号点赞
    const TASK_SOURCE_VIRAL_REWRITER = 16; // 爆款仿写任务
    const TASK_SOURCE_PRECISE_CLUES = 17; // 精准获客任务
    const TASK_SOURCE_DY_SEARCH = 18; // 抖音获客
    const TASK_SOURCE_DY_SEARCH_WECHAT = 19; // 抖音获客加微
    const TASK_SOURCE_DY_COMMENT_LEADS = 20; // 抖音评论区获客
    const TASK_SOURCE_DY_COMMENT_LEADS_WECHAT = 29; // 抖音评论区获客加微



    const XHS_TAKE_OVER = 30; // 小红书接管
    const DY_TAKE_OVER = 31; // 抖音接管
    const KS_TAKE_OVER = 32; // 快手接管
    const WX_TAKE_OVER = 33; // 微信接管
    const SPH_TAKE_THUMB = 34; // 视频号点赞

    const XHS_MAINTENANCE_ACCOUNT = 40; // 小红书维护账号
    const DY_MAINTENANCE_ACCOUNT = 41; // 抖音维护账号
    const KS_MAINTENANCE_ACCOUNT = 42; // 快手维护账号

    const RPA_ADD_WECHAT = 50; // 自动加微任务启动
    const WECHAT_CIRCLE_LIKE_COMMENT = 51; // 微信圈点赞评论
    const WECHAT_RPA_TASK = 53; // 个微rpa任务

    const TASK_COMMENT_TO_COMMENT = 101; // 评论区评论
    const TASK_COMMENT_TO_MSG = 102; // 评论区私信
    const TASK_COMMENT_TO_MARK_CLUE = 103; // 评论区留痕获客
    const TASK_DY_COMMENT_LEADS = 1013; // 抖音评论区获客

    const TASK_SAME_CITY_EXPOSURE = 1001; //同城曝光任务
    const TASK_SAME_CITY_CUTOFF = 1002; //同城截流任务
    const TASK_GROUP_BUY = 1003; // 团购任务
    const TASK_VIRAL_REWRITER = 1004; // 爆款仿写任务
    const TASK_PRECISE_CLUES = 1006; // 精准获客任务



    const TASK_TOKEN_NOTIFY = 1000; // 算力不足通知
    const TASK_TOKEN_ERROR = 4059; // 用户算力不足

    const TASK_PERSONA_RESET = 999; // 重置人设
    const TASK_PERSONA_ERROR = 4060; // 人设错误



    //自动模式
    const AUTO_CONFIG_STATUS_WAIT = 0; // 待执行
    const AUTO_CONFIG_STATUS_RUNNING = 1; // 执行中
    const AUTO_CONFIG_STATUS_FINISHED = 2; // 已完成
    const AUTO_CONFIG_STATUS_FAILED = 3; // 失败







    # 自动化任务场景
    const AUTO_TASK_SCENE_COMMENT_COMMENT = 1; // 评论区评论
    const AUTO_TASK_SCENE_COMMENT_MSG = 2; // 评论区私信
    const AUTO_TASK_SCENE_MARK_CLUE = 3; // 留痕获客
    const AUTO_TASK_SCENE_SPH_CLUE = 4; // 视频号获客
    const AUTO_TASK_SCENE_CONTENT_PUBLISH = 5; // 内容发布
    const AUTO_TASK_SCENE_TAKE_OVER = 6; // 私信接管
    const AUTO_TASK_SCENE_WECHAT_CIRCLE_PUBLISH = 7; // 朋友圈发布
    const AUTO_TASK_SCENE_WECHAT_CIRCLE_THUMB_COMMENT = 8; // 朋友圈点赞评论
    const AUTO_TASK_SCENE_FRIENDS = 9; // 自动加好友
    const AUTO_TASK_SCENE_ACTIVE = 10; // 自动养号
    const AUTO_TASK_SCENE_COMMENT_TAKE_OVER = 11; // 评论接管
    const AUTO_TASK_SCENE_SAME_CITY_EXPOSURE = 12; //同城曝光任务
    const AUTO_TASK_SCENE_SAME_CITY_CUTOFF = 13; //同城截流任务
    const AUTO_TASK_SCENE_GROUP_BUY = 14; // 团购任务
    const AUTO_TASK_SCENE_COMMENT_LIKE = 15; // 评论点赞
    const AUTO_TASK_SCENE_VIRAL_REWRITER = 16; // 爆款仿写任务  
    const AUTO_TASK_SCENE_PRECISE_CLUES = 17; // 精准获客任务
    const AUTO_TASK_SCENE_DY_SEARCH = 18; // 抖音获客
    const AUTO_TASK_SCENE_DY_SEARCH_WECHAT = 19; // 抖音获客加微
    const AUTO_TASK_SCENE_DY_COMMENT_LEADS = 20; // 抖音评论区获客
    const AUTO_TASK_SCENE_DY_COMMENT_LEADS_WECHAT = 29; // 抖音评论区获客加微



    const AUTO_DEMO_PUBLISH_IMAGE = 1; // 发布图文
    const AUTO_DEMO_PUBLISH_VIDEO = 2; // 发布视频
    const AUTO_DEMO_CLUES = 3; // 视频号获客
    const AUTO_DEMO_TAKE_OVER = 4; // 自动私信
    const AUTO_DEMO_TOUCH_COMMENT = 5; // 评论获客
    const AUTO_DEMO_TOUCH_MSG = 6; // 评论私信
    const AUTO_DEMO_FRIENDS = 7; // 自动加好友
    const AUTO_DEMO_ACTIVE = 8; // 自动养号
    const AUTO_DEMO_PUBLISH_CIRCLE = 9; // 朋友圈发布
    const AUTO_DEMO_WECHAT_CIRCLE_THUMB_COMMENT = 10; // 朋友圈点赞评论
    const AUTO_DEMO_COMMENT_TAKE_OVER = 11; // 评论接管
    const AUTO_DEMO_SAME_CITY_EXPOSURE = 12; //同城曝光任务
    const AUTO_DEMO_SAME_CITY_CUTOFF = 13; //同城截流任务
    const AUTO_DEMO_GROUP_BUY = 14; // 团购任务
    const AUTO_DEMO_SPH_THUMB = 15; // 视频号点赞
    const AUTO_DEMO_VIRAL_REWRITER = 16; // 爆款仿写任务  
    const AUTO_DEMO_PRECISE_CLUES = 17; // 精准获客任务



    public static function getTakeOverType($type)
    {
        $desc = [
            self::ACCOUNT_TYPE_XHS => self::XHS_TAKE_OVER,
            self::ACCOUNT_TYPE_DY => self::DY_TAKE_OVER,
            self::ACCOUNT_TYPE_KS => self::KS_TAKE_OVER,
            self::ACCOUNT_TYPE_SPH => self::WX_TAKE_OVER,
        ];
        return $desc[$type] ?? self::XHS_TAKE_OVER;
    }

    public static function getMaintainAccountType($type)
    {
        $desc = [
            self::ACCOUNT_TYPE_XHS => self::XHS_MAINTENANCE_ACCOUNT,
            self::ACCOUNT_TYPE_DY => self::DY_MAINTENANCE_ACCOUNT,
            self::ACCOUNT_TYPE_KS => self::KS_MAINTENANCE_ACCOUNT,
        ];
        return $desc[$type] ?? self::XHS_MAINTENANCE_ACCOUNT;
    }


    public static function getTaskStatusDesc($type)
    {
        $desc = [
            self::TASK_STATUS_WAIT => '待执行',
            self::TASK_STATUS_RUNNING => '执行中',
            self::TASK_STATUS_FINISHED => '已完成',
            self::TASK_STATUS_FAILED => '失败',
            self::TASK_STATUS_INTERRUPTED => '中断',
        ];
        return $desc[$type] ?? '';
    }


    public static function getTaskTypeDesc($type, $flag = false)
    {
        $desc = [
            0 => '未知',
            1 => '发布',
            2 => '接管',
            3 => '养号',
            4 => '获客',
            5 => '加好友',
            6 => '截流获客',
            7 => '朋友圈发布',
            8 => '朋友圈点赞评论',
            9 => '获客加微任务',
            12 => '同城曝光任务',
            13 => '同城截流任务',
            14 => '团购任务',
            15 => '评论点赞',
            16 => '爆款仿写任务',
            17 => '精准获客',
            18 => '抖音获客',
            19 => '抖音获客加微',
            20 => '抖音评论区获客',
            29 => '抖音评论区获客加微',

            21 => '获客',
            22 => '发布',
            23 => '客户互动',
            24 => '评论区获客',
            25 => '微信加v',
            26 => '养号',
            27 => '清理手机',
            28 => '私信接管',


        ];
        if ($flag) {
            return $desc;
        }
        return $desc[$type] ?? '';
    }

    /**
     * 日历/详情里按微信展示的来源：个微 RPA、抖音获客加微。
     */
    public static function isWechatAccountDisplay($source): bool
    {
        return in_array((int)$source, [
            self::TASK_SOURCE_WECHAT_RPA,
            self::TASK_SOURCE_DY_SEARCH_WECHAT,
            self::TASK_SOURCE_DY_COMMENT_LEADS_WECHAT,
        ], true);
    }

    public static function getAccountTypeDesc($type, $flag = false)
    {
        $desc = [
            0 => '未知',
            1 => '视频号',
            2 => '微信',
            3 => '小红书',
            4 => '抖音',
            5 => '快手',
        ];
        if ($flag) {
            return $desc;
        }
        return $desc[$type] ?? '';
    }

    public static function getTaskSceneDesc($type, $flag = false)
    {
        $desc = [
            1 => '截流评论',
            2 => '截流私信',
            3 => '留痕获客',
            4 => '视频号获客',
            5 => '视频发布',
            6 => '私信接管',
            7 => '朋友圈发布',
            8 => '朋友圈互动',
            9 => '自动加好友',
            10 => '自动养号',
            11 => '评论接管',
            12 => '同城曝光',
            13 => '同城截流',
            14 => '团购任务',
            15 => '评论点赞',
            16 => '爆款仿写',
            17 => '精准获客',
            18 => '抖音获客',
            19 => '抖音获客加微',
            20 => '抖音评论区获客',
            29 => '抖音评论区获客加微',
            25 => '微信加v',
        ];
        if ($flag) {
            return $desc;
        }
        return $desc[$type] ?? '';
    }

    public static function getTaskTypeByAuto(int $type)
    {
        $maps = [
            self::AUTO_TYPE_CLUES => self::TASK_SOURCE_CLUES, //获客
            self::AUTO_TYPE_PUBLISH => self::TASK_TYPE_PUBLISH, //发布
            self::AUTO_TYPE_WECHAT_CIRCLE => self::TASK_TYPE_WECHAT_CIRCLE, //客户互动
            self::AUTO_TYPE_COMMENT_CLUE => self::TASK_TYPE_TOUCH, //评论区获客
            self::AUTO_TYPE_WECHAT_FRIEND => self::TASK_TYPE_FRIENDS, //微信加v
            self::AUTO_TYPE_ACTIVE => self::TASK_TYPE_ACTIVE, //养号
            self::AUTO_TYPE_TAKE_OVER => self::TASK_TYPE_TAKEOVER, //私信接管
        ];
        return $maps[$type] ?? $type;
    }

    public static function getDefaultScheduleScene(int $personaId = 0): array
    {
        $maps = [
            [
                'id' => 0,
                'persona_id' => $personaId,
                'platform' => [
                    [
                        'order' => 1,
                        'account_type' => self::ACCOUNT_TYPE_DY,
                    ],
                    [
                        'order' => 2,
                        'account_type' => self::ACCOUNT_TYPE_XHS,
                    ],
                ],
                'template_id' => 0,
                'scene' => self::AUTO_TASK_SCENE_VIRAL_REWRITER,
                'task_category' => '爆款仿写',
                'start_time' => '00:00',
                'end_time' => '03:00',
                'status' => 1,
                'is_default' => 1,
                'remark' => '默认计划任务',
            ],
            [
                'id' => 0,
                'persona_id' => $personaId,
                'platform' => [
                    [
                        'order' => 1,
                        'account_type' => self::ACCOUNT_TYPE_DY,
                        'clue_field' => 'account',
                    ],
                    [
                        'order' => 2,
                        'account_type' => self::ACCOUNT_TYPE_XHS,
                        'clue_field' => 'account_name',
                    ]
                ],
                'template_id' => 0,
                'scene' => self::AUTO_TASK_SCENE_PRECISE_CLUES,
                'task_category' => '精准获客',
                'start_time' => '03:00',
                'end_time' => '06:00',
                'status' => 1,
                'is_default' => 1,
                'remark' => '默认计划任务',
            ]
        ];
        return $maps;
    }
}
