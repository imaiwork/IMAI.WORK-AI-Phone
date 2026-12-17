<?php

namespace app\api\logic\videoSynthesis;

use app\api\lists\aiPersona\MaterialUseLogLists;
use app\api\logic\aiPersona\BasePersonaLogic;
use app\api\logic\aiPersona\MaterialGroupLogic;
use app\api\logic\auto\AutoDeviceSettingLogic;
use app\api\logic\service\TokenLogService;
use app\api\logic\shanjian\ShanjianVideoSettingLogic;
use app\common\enum\user\AccountLogEnum;
use app\common\exception\MaterialNotReadyException;
use app\common\logic\AccountLogLogic;
use app\common\model\aiPersona\AiPersona;
use app\common\model\aiPersona\AiPersonaDigitalAvatar;
use app\common\model\aiPersona\AiPersonaDigitalVoice;
use app\common\model\aiPersona\AiPersonaEnterprise;
use app\common\model\aiPersona\AiPersonaIndividual;
use app\common\model\aiPersona\AiPersonaLocal;
use app\common\model\aiPersona\AiPersonaSynthesisCopywriting;
use app\common\model\aiPersona\Material as MaterialModel;
use app\common\model\aiPersona\MaterialUseLog;
use app\common\model\aiPersona\SynthesisConfig as AiPersonaSynthesisConfig;
use app\common\model\file\File;
use app\common\model\shanjian\ShanjianAnchor;
use app\common\model\shanjian\ShanjianVideoSetting;
use app\common\model\shanjian\ShanjianVideoTask;
use app\common\model\sv\CloudSvDevice;
use app\common\model\sv\SvDeviceViralRecord;
use app\common\model\sv\SvMediaMaterial;
use app\common\model\user\User;
use app\common\model\user\UserTokensLog;
use app\common\service\aiPersona\LeastUsedPicker;
use app\common\service\aiPersona\MaterialUsageService;
use app\common\service\aiPersona\SynthesisTemplateConfigService;
use app\common\service\AiMaterialRelevanceService;
use app\common\service\ai\OralCopySanitizer;
use app\common\service\ai\VideoTitleSanitizer;
use app\common\service\FileService;
use app\common\service\hotspot\HotspotLog;
use app\common\service\hotspot\VideoService;
use app\common\service\KeywordLedger;
use app\common\service\MaterialKeywordPlanner;
use app\common\service\OriginalMaterialSpec;
use app\common\service\square\SquareAssetService;
use app\common\service\UploadService;
use think\exception\HttpResponseException;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\facade\Log;

/**
 * 视频合成逻辑
 * 支持：1-仿写，2-纯AI生成，3-无文案
 */
class CopywritingImitationLogic extends BasePersonaLogic
{
    const EXTRACT_KEYWORDS = 'extractKeywords'; //提取关键词
    const GRAB_IMAGE = 'grabImage'; //抓取图片
    const GRAB_VIDEO = 'grabVideo'; //抓取视频
    const SHANJIAN_AI_COVER = 'shanjianAiCover'; //使用Shanjian的AI封面图
    public const KEYWORD_SLACK = 2;
    public const API_SLACK_SEC = 3;
    public const VIDEO_FETCH_RESERVE_SEC = 18;
    public const IMAGE_OVERTIME_SEC = 25;
    public const TRANSCODE_VIDEO_SEC = 15;
    public const TRANSCODE_IMAGE_SEC = 10;
    public const GRAB_SOURCE_COVER_FILL = 'cover_fill';
    // AI 找素材抓取预算（爆炸视频、设备/微信数字口播、热点三条链路共用一份口径）
    public const AI_MATERIAL_MAX_CANDIDATES_PER_KEYWORD = 2;
    public const AI_MATERIAL_MAX_TRANSCODE_FAIL = 3;
    public const AI_MATERIAL_KEYWORD_BUDGET_SEC = 25;
    public const AI_MATERIAL_FETCH_BUDGET_MIN = 60;
    public const AI_MATERIAL_FETCH_BUDGET_MAX = 90;
    public const AI_MATERIAL_LARGE_GAP_VIDEO = 6; //视频缺口达到该值按大缺口给 90 秒

    /** 「指定素材分组」下没有可用素材：云手机抛异常、有手机链路落失败任务，措辞统一 */
    public const MATERIAL_GROUP_EMPTY_REMARK = '所选素材分组下没有可用素材，请补充素材或关闭指定素材分组';

    /**
     * 测试钩子：仅 tests/ 注入，生产勿用。
     * @var array<string, mixed>
     */
    private static array $testHooks = [];

    /** @var array{paid_video?:int,paid_image?:int,need_video?:int,need_image?:int,kept_video?:int,kept_image?:int,cover_image?:int} */
    private static array $lastGrabStats = [];

    public static function setTestHooks(array $hooks): void
    {
        self::$testHooks = $hooks;
        self::$testHooks['requestUrlCalls'] = self::$testHooks['requestUrlCalls'] ?? [];
        self::$testHooks['refundCalls'] = self::$testHooks['refundCalls'] ?? [];
        self::$testHooks['persistCalls'] = self::$testHooks['persistCalls'] ?? [];
    }

    public static function clearTestHooks(): void
    {
        self::$testHooks = [];
        self::$lastGrabStats = [];
    }

    public static function testHookState(): array
    {
        return self::$testHooks;
    }

    public static function lastGrabStats(): array
    {
        return self::$lastGrabStats;
    }

    /** @var array{trace_id: string, task_id: string} 当前一次 AI 找素材的日志上下文，logStage 与退款事件共用 */
    private static array $logContext = ['trace_id' => '', 'task_id' => ''];

    /**
     * @return array{trace_id: string, task_id: string}
     */
    public static function logContext(): array
    {
        return self::$logContext;
    }

    /**
     * 统一日志出口：所有事件自动带 trace_id/task_id/ts_ms，测试可用 logStage 钩子按序回放。
     */
    public static function emitLogEvent(string $stage, array $payload = []): void
    {
        // trace_id/task_id 统一以当前抓取上下文为准，避免账本自带 trace 让同一次抓取分裂成多条链路；
        // 上下文为空时才回落到 payload 自带值（账本独立调用场景）。
        $payload['trace_id'] = self::$logContext['trace_id'] !== ''
            ? self::$logContext['trace_id']
            : (string)($payload['trace_id'] ?? '');
        $payload['task_id'] = self::$logContext['task_id'] !== ''
            ? self::$logContext['task_id']
            : (string)($payload['task_id'] ?? '');
        $payload['ts_ms'] = (int)(microtime(true) * 1000);
        // 阶段名只在 payload 未自带时补齐：账本事件自带 stage（如 video_fetch）需要保留，便于还原取词阶段
        if (empty($payload['stage'])) {
            $payload['stage'] = $stage;
        }
        Log::channel('explosionVideoSynthesis')->write(
            'getAiMaterials监控: ' . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
        if (isset(self::$testHooks['logStage']) && is_callable(self::$testHooks['logStage'])) {
            (self::$testHooks['logStage'])($stage, $payload);
        }
    }

    /** @var array{video: array<int, string>, image: array<int, string>} 最近一次抓取被全候选拒绝的词（按类型） */
    private static array $lastFailedKeywords = ['video' => [], 'image' => []];

    /**
     * 最近一次 AI 找素材失败词，供重试链路落库并在下一轮 loadBlocked 阻断。
     *
     * @return array{video: array<int, string>, image: array<int, string>}
     */
    public static function lastGrabFailedKeywords(): array
    {
        return self::$lastFailedKeywords;
    }

    /**
     * 归一化外部传入的历史失败词（任务表/热点选项里可能混入空值或超长词）。
     *
     * @return array{video: array<int, string>, image: array<int, string>}
     */
    public static function normalizeBlockedKeywords($blocked): array
    {
        $normalized = ['video' => [], 'image' => []];
        if (!is_array($blocked)) {
            return $normalized;
        }
        foreach (['video', 'image'] as $type) {
            $list = [];
            foreach ((array)($blocked[$type] ?? []) as $word) {
                $word = trim((string)$word);
                if ($word === '' || mb_strlen($word, 'UTF-8') > KeywordLedger::MAX_WORD_LENGTH) {
                    continue;
                }
                $list[] = $word;
            }
            $normalized[$type] = array_values(array_unique($list));
        }
        return $normalized;
    }

    private static function captureFailedKeywords(?KeywordLedger $ledger): void
    {
        self::$lastFailedKeywords = ['video' => [], 'image' => []];
        if ($ledger === null) {
            return;
        }
        self::$lastFailedKeywords = self::normalizeBlockedKeywords($ledger->snapshot()['failed'] ?? []);
    }

    public static function setTestElapsedSec(?float $seconds): void
    {
        if ($seconds === null) {
            unset(self::$testHooks['elapsedSec']);
            return;
        }
        self::$testHooks['elapsedSec'] = $seconds;
    }

    public static function setTestImagePhaseElapsedSec(?float $seconds): void
    {
        if ($seconds === null) {
            unset(self::$testHooks['imagePhaseElapsedSec']);
            return;
        }
        self::$testHooks['imagePhaseElapsedSec'] = $seconds;
    }

    public static function canStartPaidGrab(int $kept, int $paid, int $need): bool
    {
        return $need > 0 && $kept < $need && $paid < $need;
    }

    /**
     * 墙钟模式下：已超时或剩余时间不足一次 grab 往返时，禁止再发付费请求。
     * 非墙钟（max_elapsed_sec=0）一律放行。
     */
    public static function shouldSkipPaidGrabForBudget(
        bool $useWallBudget,
        bool $timeoutTriggered,
        float $elapsedSec,
        int $maxElapsedSec,
        int $apiSlackSec = self::API_SLACK_SEC
    ): bool {
        if (!$useWallBudget) {
            return false;
        }
        if ($timeoutTriggered) {
            return true;
        }
        return ($maxElapsedSec - $elapsedSec) < $apiSlackSec;
    }

    /**
     * 墙钟模式下：图片仍缺且剩余时间不够再开一条视频+转存时，停视频改抓图。
     * 不得因此置 timeoutTriggered。
     */
    public static function shouldStopVideoForImageReserve(
        bool $useWallBudget,
        int $keptVideo,
        int $needVideo,
        int $keptImage,
        int $needImage,
        float $elapsedSec,
        int $maxElapsedSec,
        int $videoReserveSec = self::VIDEO_FETCH_RESERVE_SEC
    ): bool {
        if (!$useWallBudget) {
            return false;
        }
        if ($keptVideo >= $needVideo || $needVideo <= 0) {
            return false;
        }
        if ($keptImage >= $needImage || $needImage <= 0) {
            return false;
        }
        return ($maxElapsedSec - $elapsedSec) < $videoReserveSec;
    }

    /**
     * 视频阶段已超时后，图片加班时窗内仍允许付费搜图。
     */
    public static function shouldAllowPaidImageAfterVideoTimeout(
        bool $timeoutTriggered,
        float $imagePhaseElapsed,
        int $overtimeSec = self::IMAGE_OVERTIME_SEC
    ): bool {
        if (!$timeoutTriggered) {
            return true;
        }
        return $overtimeSec > 0 && $imagePhaseElapsed < $overtimeSec;
    }

    public static function transcodeTimeoutSec(string $type, int $maxTranscodeSec = 0): int
    {
        $max = $maxTranscodeSec > 0 ? $maxTranscodeSec : self::TRANSCODE_VIDEO_SEC;
        if ($type === 'image') {
            return min(self::TRANSCODE_IMAGE_SEC, $max);
        }
        return $max;
    }

    /**
     * AI 找素材总开关（config/project.php 的 ai_material_grab.enabled）。
     * 关闭时所有链路保持旧行为：不启用抓取预算、不记账本、不新增事件日志。
     */
    public static function aiMaterialGrabEnabled(): bool
    {
        $config = Config::get('project.ai_material_grab');
        return is_array($config) && (bool)($config['enabled'] ?? false) === true;
    }

    /**
     * 抓取阶段墙钟（不含抽词）：视频缺口 ≥6 条给 90 秒，其余 60 秒。
     * 口径与 config/project.php 的 ai_material_grab.max_elapsed_sec 注释一致。
     */
    public static function aiMaterialFetchBudgetSec(int $needVideo, int $needImage): int
    {
        $needVideo = max(0, $needVideo);
        $needImage = max(0, $needImage);
        if ($needVideo + $needImage <= 0) {
            return self::AI_MATERIAL_FETCH_BUDGET_MIN;
        }
        $budget = $needVideo >= self::AI_MATERIAL_LARGE_GAP_VIDEO
            ? self::AI_MATERIAL_FETCH_BUDGET_MAX
            : self::AI_MATERIAL_FETCH_BUDGET_MIN;
        return max(self::AI_MATERIAL_FETCH_BUDGET_MIN, min(self::AI_MATERIAL_FETCH_BUDGET_MAX, $budget));
    }

    /**
     * AI 找素材预算参数（三条调用链路唯一来源）：优先读 ai_material_grab 配置，未配置回落到常量，
     * 避免设备/微信、爆炸视频、热点各自维护一份常量导致漂移。
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public static function aiMaterialBudgetOpts(int $needVideo, int $needImage, array $overrides = []): array
    {
        $config = Config::get('project.ai_material_grab');
        $config = is_array($config) ? $config : [];
        return array_merge([
            'max_elapsed_sec' => self::aiMaterialFetchBudgetSec($needVideo, $needImage),
            'max_candidates_per_keyword' => max(0, (int)($config['max_candidates_per_keyword'] ?? self::AI_MATERIAL_MAX_CANDIDATES_PER_KEYWORD)),
            'max_transcode_fail' => max(0, (int)($config['max_transcode_fail'] ?? self::AI_MATERIAL_MAX_TRANSCODE_FAIL)),
            'max_transcode_sec' => max(0, (int)($config['max_transcode_sec'] ?? self::TRANSCODE_VIDEO_SEC)),
            'max_keyword_elapsed_sec' => max(0, (int)($config['max_keyword_elapsed_sec'] ?? self::AI_MATERIAL_KEYWORD_BUDGET_SEC)),
        ], $overrides);
    }

    /**
     * 按总开关返回抓取预算参数：关闭时返回空数组，调用方按旧行为执行（无墙钟、无熔断）。
     *
     * @return array<string, mixed>
     */
    public static function aiMaterialOptsForNeed(int $needVideo, int $needImage): array
    {
        return self::aiMaterialGrabEnabled()
            ? self::aiMaterialBudgetOpts($needVideo, $needImage)
            : [];
    }

    public static function countCoverFillImages(array $images): int
    {
        $n = 0;
        foreach ($images as $img) {
            if (is_array($img) && (string)($img['grab_source'] ?? '') === self::GRAB_SOURCE_COVER_FILL) {
                $n++;
            }
        }
        return $n;
    }

    public static function keywordProcessLimit(int $totalNeed): int
    {
        return max(0, $totalNeed) + self::KEYWORD_SLACK;
    }

    public static function fallbackKeywordLimit(int $shortage): int
    {
        return max(0, $shortage);
    }

    /**
     * AI 找素材供给池（v4 方案阶段二）：长尾词 + 行业泛词打底 → 词级账本。
     * 开关关闭时返回 ledger=null（旧逻辑由调用方走原分支）。
     * 硬约束：失败词的替代词只能来自本池未使用词，泛词仅在供给侧生成，不用于失败词改写。
     *
     * @param string[] $keywordList 长尾词（文案抽取结果，保持原序）
     * @param string $industry 人设行业名（泛词来源）
     * @param int $totalNeed 素材总需求（视频+图片）
     * @param array|null $config 传 null 时读 config/project.php 的 ai_material_grab
     * @return array{ledger: KeywordLedger|null, supply: array}
     */
    public static function buildAiKeywordPoolForTest(
        array $keywordList,
        string $industry,
        int $totalNeed,
        ?array $config = null
    ): array {
        return self::buildAiKeywordPoolStructured($keywordList, $industry, $totalNeed, $config);
    }

    /**
     * @return array{ledger: KeywordLedger|null, supply: array}
     */
    private static function buildAiKeywordPoolStructured(
        array $keywordList,
        string $industry,
        int $totalNeed,
        ?array $config
    ): array {
        if ($config === null) {
            $config = Config::get('project.ai_material_grab');
        }
        if (!is_array($config) || (bool)($config['enabled'] ?? false) !== true) {
            return ['ledger' => null, 'supply' => []];
        }
        $genericRatio = max(0.0, min(1.0, (float)($config['generic_ratio'] ?? 0.3)));
        $needTotal = max(1, $totalNeed);

        $pool = [];
        $seen = [];
        $longtailCount = 0;
        foreach ($keywordList as $word) {
            $word = trim((string)$word);
            if ($word === '') {
                continue;
            }
            $key = mb_strtolower($word, 'UTF-8');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $pool[] = ['word' => mb_substr($word, 0, KeywordLedger::MAX_WORD_LENGTH, 'UTF-8'), 'pool_type' => KeywordLedger::POOL_LONGTAIL];
            $longtailCount++;
        }

        // 泛词：仅由行业名规则拆分生成，过滤与长尾重复的词，垫底供给
        // 行业名含分隔符时先拆段（rewriteByRules 会把分隔符规整成连接词，直接整串改写会产出拼接伪词）
        $industry = trim($industry);
        if ($industry !== '') {
            $segments = preg_split('#[\s,，、/]+#u', $industry) ?: [];
            $genericParts = [];
            foreach ($segments as $segment) {
                $segment = trim($segment);
                if (mb_strlen($segment, 'UTF-8') < 2) {
                    continue;
                }
                $rewritten = MaterialKeywordPlanner::rewriteByRules($segment);
                $genericParts = array_merge(
                    $genericParts,
                    [(string)($rewritten['primary'] ?? '')],
                    array_map('strval', (array)($rewritten['alternates'] ?? []))
                );
            }
            foreach ($genericParts as $genericPart) {
                $genericPart = trim($genericPart);
                if (mb_strlen($genericPart, 'UTF-8') < 2) {
                    continue;
                }
                $key = mb_strtolower($genericPart, 'UTF-8');
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $pool[] = ['word' => mb_substr($genericPart, 0, KeywordLedger::MAX_WORD_LENGTH, 'UTF-8'), 'pool_type' => KeywordLedger::POOL_GENERIC];
            }
        }
        $genericCount = count($pool) - $longtailCount;
        $totalCount = count($pool);
        $ratioOk = $genericRatio <= 0.0 || $totalCount > 0 && $genericCount / $totalCount >= $genericRatio;
        $countOk = $totalCount >= $needTotal;
        $supply = [
            'supply_ok' => $totalCount > 0 && $countOk && $ratioOk,
            'total' => $totalCount,
            'longtail_count' => $longtailCount,
            'generic_count' => $genericCount,
            'generic_ratio_target' => $genericRatio,
            'need_total' => $needTotal,
            'industry' => $industry,
        ];
        if ($totalCount === 0) {
            return ['ledger' => null, 'supply' => $supply];
        }
        $traceId = function_exists('generate_unique_task_id') ? (string)generate_unique_task_id() : ('kw_' . uniqid());
        return ['ledger' => new KeywordLedger($pool, $traceId), 'supply' => $supply];
    }

    /**
     * 查询人设行业名（抽词泛词来源与行业兜底共用，保持同一口径）。
     */
    private static function queryPersonaIndustry(int $userId, int $personaId): string
    {
        $industry = (string)Db::name('ai_persona')
            ->where('id', $personaId)
            ->where('user_id', $userId)
            ->whereNull('delete_time')
            ->value('industry');
        return trim($industry);
    }

    /**
     * 行业兜底取词（账本模式专用）：缺口视频优先取视频类型的未使用词；
     * 视频缺口收满后取图片类型的未使用词。同一词跨类型由调用方 reserveType 附加占用。
     *
     * @return array{word: string, type: string}|null
     */
    private static function pickFallbackKeyword(
        KeywordLedger $ledger,
        int $haveV,
        int $needV,
        int $haveI,
        int $needI
    ): ?array {
        if ($haveV < $needV) {
            $word = $ledger->pickKeyword(KeywordLedger::TYPE_VIDEO, 'fallback_fetch');
            if ($word !== null) {
                return ['word' => $word, 'type' => KeywordLedger::TYPE_VIDEO];
            }
        }
        if ($haveI < $needI) {
            $word = $ledger->pickKeyword(KeywordLedger::TYPE_IMAGE, 'fallback_fetch');
            if ($word !== null) {
                return ['word' => $word, 'type' => KeywordLedger::TYPE_IMAGE];
            }
        }
        return null;
    }

    /**
     * 图片不够时用已有视频封面补齐，不发起新的视频抓取。
     */
    public static function fillImagesFromVideoCovers(array $videos, array $images, int $needI): array
    {
        if ($needI <= 0 || count($images) >= $needI) {
            return array_values($images);
        }
        $usedRemotes = [];
        foreach ($images as $img) {
            if (!is_array($img)) {
                continue;
            }
            $remote = (string)($img['remote_url'] ?? $img['file_url'] ?? '');
            if ($remote !== '') {
                $usedRemotes[$remote] = true;
            }
        }
        foreach ($videos as $sourceVideo) {
            if (count($images) >= $needI) {
                break;
            }
            if (!is_array($sourceVideo)) {
                continue;
            }
            $imageFileUrl = (string)($sourceVideo['thumbnail_url'] ?? '');
            if ($imageFileUrl === '') {
                $imageFileUrl = (string)($sourceVideo['file_url'] ?? '');
            }
            if ($imageFileUrl === '') {
                continue;
            }
            $remote = (string)($sourceVideo['remote_url'] ?? $imageFileUrl);
            if (isset($usedRemotes[$remote])) {
                continue;
            }
            $images[] = [
                'id' => 0,
                'material_type' => 2,
                'remote_url' => $remote,
                'file_url' => $imageFileUrl,
                'thumbnail_url' => $imageFileUrl,
                'duration' => 0,
                'width' => (int)($sourceVideo['width'] ?? 0),
                'height' => (int)($sourceVideo['height'] ?? 0),
                'material_name' => '视频封面',
                'grab_source' => self::GRAB_SOURCE_COVER_FILL,
            ];
            $usedRemotes[$remote] = true;
        }
        return array_values($images);
    }

    public static function adoptMaterialsToQuota(array $videos, array $images, int $vCount, int $iCount): array
    {
        return [
            array_slice(array_values($videos), 0, max(0, $vCount)),
            array_slice(array_values($images), 0, max(0, $iCount)),
        ];
    }

    /**
     * 封面补图若仍是远程 URL，补图阶段再按需转存。
     */
    public static function localizeCoverFillImages(array $images, int $userId): array
    {
        foreach ($images as $i => $img) {
            if (!is_array($img) || (string)($img['grab_source'] ?? '') !== self::GRAB_SOURCE_COVER_FILL) {
                continue;
            }
            $url = (string)($img['file_url'] ?? '');
            if ($url === '' || !preg_match('#^https?://#i', $url)) {
                continue;
            }
            try {
                $local = self::transcodeRemoteFileBySourceSafe($url, 'image', $userId);
                if ($local) {
                    $images[$i]['file_url'] = $local;
                    $images[$i]['thumbnail_url'] = $local;
                }
            } catch (\Throwable $e) {
                Log::channel('explosionVideoSynthesis')->write(
                    '封面补图转存失败：' . mb_substr($url, 0, 180) . ' 错误=' . $e->getMessage()
                );
            }
        }
        return $images;
    }

    private static function rememberGrabStats(int $paidV, int $paidI, int $needV, int $needI, int $keptV, int $keptI, int $coverI = 0): void
    {
        self::$lastGrabStats = [
            'paid_video' => $paidV,
            'paid_image' => $paidI,
            'need_video' => $needV,
            'need_image' => $needI,
            'kept_video' => $keptV,
            'kept_image' => $keptI,
            'cover_image' => $coverI,
        ];
    }
    /**
     * 视频合成主入口
     */
    public static function copywritingImitation($copywritingId)
    {
        $deviceCode = '未知设备';
        try {

            $copywritingRecord = AiPersonaSynthesisCopywriting::where('id', $copywritingId)
                ->where('use_state', 0)
                ->where('publish_media_type', 1)
                ->findOrEmpty();

            if ($copywritingRecord->isEmpty()) {
                throw new \Exception('文案记录不存在或已被处理');
            }
            $deviceCode = $copywritingRecord->device_code;
            $config = AiPersonaSynthesisConfig::where('persona_id', $copywritingRecord->persona_id)
                ->where('user_id', $copywritingRecord->user_id)
                ->findOrEmpty();

            if ($config->isEmpty()) {
                $msg = '人设' . AiPersona::formatLabel(null, (int)$copywritingRecord->persona_id) . '-未找到匹配的合成配置(需满足默认封面且纯素材库)';
                throw new \Exception($msg);
            }
            $persona = AiPersona::where('id', $config->persona_id)
                ->where('publish_mode', 1)
                ->where('status', 1)
                ->findOrEmpty();
            if ($persona->isEmpty()) {
                $msg = '-绑定的人设' . AiPersona::formatLabel(null, (int)$config->persona_id) . '不存在或发布模式不符合要求';
                throw new \Exception($msg);
            }

            Log::channel('explosionVideoSynthesis')->write('文案合成分流判断：' . json_encode([
                'copywriting_id' => (int)$copywritingRecord->id,
                'copywriting_status' => (int)$copywritingRecord->status,
                'copywriting_source' => (int)$config->copywriting_source,
                'copywriting_empty' => empty($copywritingRecord->copywriting) ? 1 : 0,
                'use_state' => (int)$copywritingRecord->use_state,
                'device_code' => (string)$copywritingRecord->device_code,
                'user_id' => (int)$copywritingRecord->user_id,
                'persona_id' => (int)$copywritingRecord->persona_id,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            // 逻辑分流
            if ($copywritingRecord->status == AiPersonaSynthesisCopywriting::STATUS_SUCCESS
                && (int)$config->copywriting_source === AiPersonaSynthesisConfig::COPYWRITING_SOURCE_IMITATE) {
                $nextTaskType = self::getNextTaskType($copywritingRecord->device_code, $copywritingRecord->persona_id, $config);
                if ((int)$nextTaskType === 4) {
                    Log::channel('explosionVideoSynthesis')->write('24h新闻体视频强制切换AI自动生成：' . json_encode([
                        'copywriting_id' => (int)$copywritingRecord->id,
                        'device_code' => (string)$copywritingRecord->device_code,
                        'persona_id' => (int)$copywritingRecord->persona_id,
                        'task_type' => (int)$nextTaskType,
                        'origin_copywriting_source' => (int)$config->copywriting_source,
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                    return self::processPureAiSynthesis($copywritingRecord, $config, (int)$nextTaskType, true);
                }
                return self::processImitationSynthesis($copywritingRecord, $config, (int)$nextTaskType);
            } elseif ($copywritingRecord->status == AiPersonaSynthesisCopywriting::STATUS_FAILED
                || (int)$config->copywriting_source === AiPersonaSynthesisConfig::COPYWRITING_SOURCE_AI) {
                // 仿写失败降级：进入纯 AI 前写入 status=7 错误标记（与纯 AI 成败无关）
                if ((int)$copywritingRecord->status === AiPersonaSynthesisCopywriting::STATUS_FAILED
                    && (int)$config->copywriting_source === AiPersonaSynthesisConfig::COPYWRITING_SOURCE_IMITATE
                ) {
                    self::createImitationFallbackErrorRecord($copywritingRecord);
                }
                return self::processPureAiSynthesis($copywritingRecord, $config);
            } else {
                $msg = '未知的文案来源配置或状态不匹配，文案来源：' . $config->copywriting_source . '|文案状态：' . $copywritingRecord->status . '|文案ID：' . $copywritingRecord->id;
                throw new \Exception($msg);
            }
        } catch (MaterialNotReadyException $e) {
            // 素材转码未就绪:必须穿透到外层 cron,让 cron 清缓存等下一轮;若在此层吞掉,cron 永远收不到信号
            throw $e;
        } catch (\Throwable $e) {
            $errorMsg = $e->getMessage();
            $msg = '设备号' . $deviceCode . '视频合成任务失败：' . $errorMsg;
            Log::channel('explosionVideoSynthesis')->write('视频合成任务失败：' . $errorMsg);
            self::setError($errorMsg);
            return false;
        }
    }

    /**
     * 处理：爆款仿写模式 (Source = 1)
     */
    private static function processImitationSynthesis($copywritingRecord, $config, ?int $forceTaskType = null)
    {
        $title = '未命名仿写任务';
        $rewrittenText = '';
        try {
        $cacheKey = 'video_synthesis_lock_' . $copywritingRecord->id;
        if (!Cache::store('redis')->set($cacheKey, 1, 600)) {
            throw new \Exception('任务正在处理中');
        }
        $rawData = $copywritingRecord->copywriting;
        $copywritingData = $rawData;
        while (is_string($copywritingData)) {
            $decoded = json_decode($copywritingData, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                break;
            }
            $copywritingData = $decoded;
        }
        $rewrittenText = OralCopySanitizer::flattenForClip(trim((string)($copywritingData['rewritten_text'] ?? '')));
        $title = $copywritingData['title'] ?? '未命名仿写任务';

        if (empty($rewrittenText)) throw new \Exception('仿写文案内容为空');

        $publishTopic = ShanjianVideoTask::stringifyTopic(
            $copywritingData['analysis_tags'] ?? $copywritingData['topic_tags'] ?? $copywritingData['tags'] ?? $copywritingData['tag'] ?? ''
        );
        $result = self::executeCoreSynthesis($copywritingRecord, $config, $rewrittenText, $title, 1, $forceTaskType, $publishTopic);
        if ($result) {
            self::markCopywritingAsUsed((int)$copywritingRecord->id, '仿写成功');
        }
        return $result;
        } catch (MaterialNotReadyException $e) {
            // 素材转码未就绪:不落库失败任务、不标记已使用,让外层 cron 清缓存等下一轮重试
            throw $e;
        } catch (\Throwable $e) {
            self::recordFailedSynthesisTaskForCopywriting(
                $copywritingRecord,
                $config,
                $e->getMessage(),
                1,
                $title,
                $rewrittenText,
                $forceTaskType,
                false,
                $publishTopic ?? ''
            );
            throw $e;
        }
    }

    /**
     * 处理：纯AI生成模式 (Source = 2 / 新闻体强制AI)
     */
    private static function processPureAiSynthesis($copywritingRecord, $config, ?int $forceTaskType = null, bool $keepCopywritingUseState = false)
    {
        $title = 'AI自动生成视频';
        $rewrittenText = '';
        $taskType = null;
        try {
        $userId = $copywritingRecord->user_id;
        $personaId = $copywritingRecord->persona_id;
        $taskType = $forceTaskType ?: self::getNextTaskType($copywritingRecord->device_code, $personaId, $config);
        $device = CloudSvDevice::resolve($copywritingRecord->device_code);
        if ($device->isEmpty()) {
            throw new \Exception('设备不存在');
        }
        $persona = AiPersona::where('id', $personaId)->findOrEmpty();
        if ($persona->isEmpty()) {
            throw new \Exception('人设不存在');
        }



        $cozeParams = self::buildPersonaCopywritingParams($device, $persona);
        switch ((int)$taskType) {
            case 1:
                $cozeParams['sn'] = 0;
                $cozeParams['number'] = 1;
                $cozeParams['length'] = 100;
                break;
            case 2:
                $cozeParams['sn'] = 0;
                $cozeParams['number'] = 5;
                $cozeParams['length'] = 80;
                break;
            case 3:
                $cozeParams['sn'] = 5;
                $cozeParams['number'] = 1;
                $cozeParams['length'] = 80;
                break;
            case 4:
                $cozeParams['sn'] = 2;
                $cozeParams['number'] = 1;
                $cozeParams['length'] = 80;
                break;
            default:
                throw new \Exception('视频类型不存在');
        }

        $voice = AiPersonaSynthesisConfig::buildCopywritingGenerationVoice(
            (int)($config->copywriting_generation_type ?? AiPersonaSynthesisConfig::COPYWRITING_GENERATION_TYPE_KNOWLEDGE),
            (string)($config->copywriting_generation_custom ?? '')
        );

        $cozeParams['voice'] = $voice;
        $cozeParams['hook'] = '';

        $copywritingLogContext = [
            'copywriting_id' => (int)$copywritingRecord->id,
            'copywriting_status' => (int)$copywritingRecord->status,
            'copywriting_source' => (int)$config->copywriting_source,
            'device_code' => (string)$copywritingRecord->device_code,
            'user_id' => (int)$userId,
            'persona_id' => (int)$personaId,
            'task_type' => (int)$taskType,
            'sn' => (int)$cozeParams['sn'],
            'number' => (int)$cozeParams['number'],
            'length' => (int)$cozeParams['length'],
            'keywords_preview' => mb_substr((string)($cozeParams['keywords'] ?? ''), 0, 500),
            'copywriting_generation_type' => (int)($config->copywriting_generation_type ?? 1),
            'voice' => $voice,
            'hook' => '',
        ];
        Log::channel('explosionVideoSynthesis')->write('纯AI文案生成请求：' . json_encode($copywritingLogContext, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $aiRes = AutoDeviceSettingLogic::copywriting($cozeParams, $userId, 6);
        $rewrittenText = self::firstCopywritingText($aiRes);
        Log::channel('explosionVideoSynthesis')->write('纯AI文案生成结果：' . json_encode(array_merge($copywritingLogContext, [
            'content_preview' => mb_substr((string)$rewrittenText, 0, 500),
            'content_empty' => $rewrittenText === '' ? 1 : 0,
            'response_keys' => is_array($aiRes) ? array_keys($aiRes) : [],
        ]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if ($rewrittenText === '') throw new \Exception('AI文案生成失败');

        $titleParams = ['sn' => 8, 'number' => 1, 'length' => 15, 'keywords' => $rewrittenText, 'voice' => $voice, 'hook' => ''];
        Log::channel('explosionVideoSynthesis')->write('纯AI标题生成请求：' . json_encode(array_merge($copywritingLogContext, [
            'title_sn' => 8,
            'title_keywords_preview' => mb_substr((string)$rewrittenText, 0, 500),
        ]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $titleRes = AutoDeviceSettingLogic::copywriting($titleParams, $userId, 6);
        $titleContent = $titleRes['content'] ?? '';
        if (is_array($titleContent)) {
            $titleFirst = $titleContent[0] ?? '';
            $title = is_scalar($titleFirst) ? trim((string)$titleFirst) : '';
        } else {
            $title = trim((string)$titleContent);
        }
        if ($title === '') {
            $title = 'AI自动生成视频';
        }
        Log::channel('explosionVideoSynthesis')->write('纯AI标题生成结果：' . json_encode(array_merge($copywritingLogContext, [
            'title_preview' => mb_substr((string)$title, 0, 200),
            'response_keys' => is_array($titleRes) ? array_keys($titleRes) : [],
        ]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $result = self::executeCoreSynthesis($copywritingRecord, $config, $rewrittenText, $title, 2, $taskType);
        if ($result && !$keepCopywritingUseState) {
            self::markCopywritingAsUsed((int)$copywritingRecord->id, '纯AI成功');
        } elseif ($result) {
            Log::channel('explosionVideoSynthesis')->write('新闻体AI合成保留原文案use_state：' . json_encode([
                'copywriting_id' => (int)$copywritingRecord->id,
                'task_type' => (int)$taskType,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        return $result;
        } catch (MaterialNotReadyException $e) {
            // 素材转码未就绪:不落库失败任务、不标记已使用,让外层 cron 清缓存等下一轮重试
            throw $e;
        } catch (\Throwable $e) {
            self::recordFailedSynthesisTaskForCopywriting($copywritingRecord, $config, $e->getMessage(), 2, $title, $rewrittenText, $taskType, $keepCopywritingUseState);
            throw $e;
        }
    }

    /**
     * 构建完整人设文案生成参数，供自动合成主链路与降级链路共用。
     */
    protected static function buildPersonaCopywritingParams($device, $persona): array
    {
        $deviceCode = $device->device_code;
        $userId = $device->user_id;

        $personaLabel = AiPersona::formatLabel($persona);
        switch ((int)$persona->persona_type) {
            case 1:
                $personaInfo = AiPersonaIndividual::where('user_id', $userId)->where('persona_id', $persona->id)->findOrEmpty();
                if ($personaInfo->isEmpty()) {
                    throw new \Exception('设备号' . $deviceCode . '绑定的人设' . $personaLabel . '下个人IP人设不存在');
                }
                break;
            case 2:
                $personaInfo = AiPersonaEnterprise::where('user_id', $userId)->where('persona_id', $persona->id)->findOrEmpty();
                if ($personaInfo->isEmpty()) {
                    throw new \Exception('设备号' . $deviceCode . '绑定的人设' . $personaLabel . '下企业服务人设不存在');
                }
                break;
            case 3:
                $personaInfo = AiPersonaLocal::where('user_id', $userId)->where('persona_id', $persona->id)->findOrEmpty();
                if ($personaInfo->isEmpty()) {
                    throw new \Exception('设备号' . $deviceCode . '绑定的人设' . $personaLabel . '下本地门店人设不存在');
                }
                break;
            default:
                throw new \Exception('设备号' . $deviceCode . '绑定的人设' . $personaLabel . '类型不存在');
        }

        return [
            'keywords' => self::buildPersonaCopywritingKeywordsText($persona, $personaInfo, (int)$persona->persona_type),
            'persona' => $personaInfo->getClueContent($persona),
        ];
    }

    protected static function buildType7CopywritingRequest($device, $persona, $config, int $shanjianType): array
    {
        $coze = self::buildPersonaCopywritingParams($device, $persona);
        $lengthHint = $shanjianType === 1 ? 100 : 80;
        $keywords = trim((string)($coze['keywords'] ?? ''));
        if ($keywords !== '') {
            $keywords .= "\n\n口播约{$lengthHint}字。";
        }

        return [
            'keywords' => $keywords,
            'number' => 1,
            'persona' => (string)($coze['persona'] ?? ''),
            'original' => '',
            'voice' => AiPersonaSynthesisConfig::buildCopywritingGenerationVoice(
                (int)($config->copywriting_generation_type ?? AiPersonaSynthesisConfig::COPYWRITING_GENERATION_TYPE_KNOWLEDGE),
                (string)($config->copywriting_generation_custom ?? '')
            ),
            'hook' => '',
            'model' => 0,
        ];
    }

    protected static function requestType7Copywriting(
        array $titlecoze,
        int $userId,
        int $shanjianType,
        bool $allowEmptyMsg = false,
        string $logChannel = 'ipVideoSynthesis',
        array $logContext = []
    ): array {
        $requestLog = array_merge($logContext, [
            '用户ID' => $userId,
            '视频类型' => $shanjianType,
            '接口类型' => 7,
            '允许空正文' => $allowEmptyMsg ? 1 : 0,
            '请求参数' => $titlecoze,
        ]);
        Log::channel($logChannel)->write('AI文案生成请求：' . json_encode($requestLog, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        try {
            $copywritingResult = AutoDeviceSettingLogic::copywriting($titlecoze, $userId, 7, true);
        } catch (\Throwable $e) {
            Log::channel($logChannel)->write('AI文案生成返回异常：' . json_encode(array_merge($logContext, [
                '用户ID' => $userId,
                '视频类型' => $shanjianType,
                '接口类型' => 7,
                '错误信息' => $e->getMessage(),
            ]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            throw $e;
        }

        $rawContent = $copywritingResult['content'] ?? [];
        $content = $rawContent;
        if (is_string($content)) {
            $content = json_decode($content, true) ?: [];
        }
        if (!is_array($content)) {
            $content = [];
        }

        $taskMsg = OralCopySanitizer::flattenForClip(trim((string)($content['rewritten_text'] ?? '')));
        $taskTitle = trim((string)($content['title'] ?? ''));
        $parsedTitle = $taskTitle;
        if ($taskTitle === '') {
            $parsedTitle = $taskMsg !== '' ? mb_substr($taskMsg, 0, 10, 'utf-8') : 'AI自动生成视频';
        }
        if ($shanjianType === 4) {
            $parsedTitle = $taskMsg;
        }

        Log::channel($logChannel)->write('AI文案生成返回：' . json_encode(array_merge($logContext, [
            '用户ID' => $userId,
            '视频类型' => $shanjianType,
            '接口类型' => 7,
            '原始返回' => $copywritingResult,
            '解析标题' => $parsedTitle,
            '解析正文' => $taskMsg,
            '正文为空' => $taskMsg === '' ? 1 : 0,
            '标题为空' => $taskTitle === '' ? 1 : 0,
        ]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        if ($taskMsg === '' && !$allowEmptyMsg) {
            throw new \Exception('AI文案生成失败');
        }

        return [
            'title' => $parsedTitle,
            'msg' => $taskMsg,
            'material_keywords' => $taskMsg !== '' ? $taskMsg : (string)($titlecoze['keywords'] ?? ''),
        ];
    }

    protected static function buildPersonaCopywritingKeywordsText($persona, $personaInfo, int $personaType): string
    {
        $personaName = $persona->persona_name ?? '';
        $personaDesc = $persona->persona_desc ?? '';
        $mainBusiness = $persona->main_business ?? '';
        $targetPainPoints = $persona->target_pain_points ?? '';
        $conversionHook = $persona->conversion_hook ?? '';
        $locationCity = $persona->store_position ?? '';

        switch ($personaType) {
            case 1:
                $ipName = $personaName ?: ($personaInfo->nickname ?? '');
                $accountType = '个人IP';
                $whatYouDo = $personaInfo->identity ?? '';
                $mainShare = $personaInfo->core_value ?? '';
                $targetViewers = $personaInfo->target_audience ?? '';
                $tone = $personaInfo->personality_tags ?? '';
                $desiredAction = $personaInfo->monetize_paths ?? '';
                $whatYouSell = $mainBusiness;
                $targetBuyers = $targetPainPoints ?: ($personaInfo->target_audience ?? '');
                $advantage = $conversionHook ?: ($personaInfo->highlight_story ?? '');
                $productContent = $mainBusiness;
                break;
            case 2:
                $ipName = $personaName ?: ($personaInfo->brand_name ?? '');
                $accountType = '企业服务';
                $whatYouDo = $personaInfo->main_product ?? '';
                $mainShare = $personaInfo->main_product ?? '';
                $targetViewers = $personaInfo->target_customer ?? '';
                $tone = $personaInfo->brand_tone ?? '';
                $desiredAction = $personaInfo->account_goal ?? '';
                $whatYouSell = ($personaInfo->main_product ?? '') ?: $mainBusiness;
                $targetBuyers = $targetPainPoints ?: ($personaInfo->target_customer ?? '');
                $advantage = $conversionHook ?: ($personaInfo->industry_case ?? '');
                $productContent = $mainBusiness ?: ($personaInfo->main_product ?? '');
                break;
            case 3:
                $ipName = $personaName ?: ($personaInfo->store_name ?? '');
                $accountType = '本地商家';
                $whatYouDo = $personaInfo->store_name ?? '';
                $mainShare = $personaInfo->content_preference ?? '';
                $targetViewers = $personaInfo->target_customer ?? '';
                $tone = $personaInfo->store_atmosphere ?? '';
                $locationCity = $locationCity ?: ($personaInfo->store_name ?? '');
                $desiredAction = $conversionHook ?: ($personaInfo->content_preference ?? '');
                $whatYouSell = ($personaInfo->signature_feature ?? '') ?: $mainBusiness;
                $targetBuyers = $targetPainPoints ?: ($personaInfo->target_customer ?? '');
                $advantage = ($personaInfo->open_story ?? '') ?: $conversionHook;
                $productContent = $mainBusiness ?: ($personaInfo->signature_feature ?? '');
                break;
            default:
                $ipName = $personaName;
                $accountType = '';
                $whatYouDo = '';
                $mainShare = '';
                $targetViewers = '';
                $tone = '';
                $desiredAction = '';
                $whatYouSell = '';
                $targetBuyers = '';
                $advantage = '';
                $productContent = '';
        }

        $text = sprintf(
            "我的IP名称是%s。\n\nIP介绍如下：\n%s\n\n账号类型是%s。\n\n我的职业/业务是：\n%s\n\n我主要分享的内容是：\n%s\n\n我想给谁看的是：\n%s\n\n写作语气（只控制说话方式，禁止把这些字写进文案或标题）：\n%s\n\n我所在的城市/地点是：\n%s\n\n我希望用户看完内容之后的行为是：\n%s\n\n我正在销售的产品/服务是：\n%s\n\n我想卖给的人群是：\n%s\n\n相比同行，我的优势是：\n%s\n\n以下是我的产品内容：\n%s",
            self::stringifyPersonaCopywritingField($ipName),
            self::stringifyPersonaCopywritingField($personaDesc),
            self::stringifyPersonaCopywritingField($accountType),
            self::stringifyPersonaCopywritingField($whatYouDo),
            self::stringifyPersonaCopywritingField($mainShare),
            self::stringifyPersonaCopywritingField($targetViewers),
            self::stringifyPersonaCopywritingField($tone),
            self::stringifyPersonaCopywritingField($locationCity),
            \app\common\service\CopyCtaGuard::softenDesiredActionField($desiredAction),
            self::stringifyPersonaCopywritingField($whatYouSell),
            self::stringifyPersonaCopywritingField($targetBuyers),
            self::stringifyPersonaCopywritingField($advantage),
            self::stringifyPersonaCopywritingField($productContent)
        );

        // 「热点追踪」员工配的爆款追踪词。在手机模式下这些词是下发给手机去平台搜索的，
        // AI 直接生成文案这条路以前完全不读它们，人设配了词也白配。这里把它们作为选题
        // 方向补进 prompt，让追踪词在没有手机时也能影响内容。
        // 词为空时一个字都不追加：没配追踪词的人设，prompt 与改造前逐字节一致。
        $trackingKeywords = self::resolvePersonaTrackingKeywords($personaInfo);
        if ($trackingKeywords !== '') {
            $text .= sprintf(
                "\n\n我近期重点关注的选题方向是：\n%s\n\n请优先围绕这些方向选题；某个方向与我的业务实在不相关时可以跳过，不要生硬套用。",
                $trackingKeywords
            );
        }

        return $text;
    }

    /**
     * 取人设规则表(individual/enterprise/local)上的爆款追踪词并拼成顿号分隔的一行。
     * 人设类型异常导致规则行没有该字段时按无追踪词处理，不能因此让整条文案生成失败。
     */
    protected static function resolvePersonaTrackingKeywords($personaInfo): string
    {
        try {
            return self::stringifyPersonaCopywritingField($personaInfo->hot_words ?? []);
        } catch (\Throwable $e) {
            return '';
        }
    }

    protected static function stringifyPersonaCopywritingField($value): string
    {
        if (is_array($value)) {
            $items = array_map([self::class, 'stringifyPersonaCopywritingField'], $value);
            $items = array_filter($items, static fn($item) => $item !== '');
            return implode('、', $items);
        }

        if ($value === null) {
            return '';
        }

        return trim((string)$value);
    }

    /**
     * 文案维度合成失败时落库失败任务
     */
    private static function recordFailedSynthesisTaskForCopywriting(
        $copywritingRecord,
        $config,
        string $remark,
        int $copywritingSource,
        string $title = '',
        string $msg = '',
        ?int $taskType = null,
        bool $keepCopywritingUseState = false,
        string $publishTopic = ''
    ): void {
        try {
            $device = CloudSvDevice::resolve($copywritingRecord->device_code);
            $persona = AiPersona::where('id', $copywritingRecord->persona_id)->findOrEmpty();
            if ($device->isEmpty() || $persona->isEmpty()) {
                return;
            }
            if ($taskType === null) {
                $taskType = self::getNextTaskType($copywritingRecord->device_code, $copywritingRecord->persona_id, $config);
            }
            self::createFailedSynthesisTask($device, $persona, $taskType, $remark, [
                'config' => $config,
                'copywriting_source' => $copywritingSource,
                'title' => $title,
                'msg' => $msg,
                'is_downgrade' => (int)($copywritingRecord->status == 1),
                'log_channel' => 'explosionVideoSynthesis',
                'publish_topic' => $publishTopic,
            ]);
            if (!$keepCopywritingUseState) {
                self::markCopywritingAsUsed((int)$copywritingRecord->id, '失败任务落库后');
            } else {
                Log::channel('explosionVideoSynthesis')->write('失败任务落库后保留原文案use_state：' . json_encode([
                    'copywriting_id' => (int)$copywritingRecord->id,
                    'task_type' => (int)$taskType,
                    'reason' => '新闻体强制AI',
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
        } catch (\Throwable $ignored) {
        }
    }

    /**
     * 统一更新文案任务使用状态，并同步对应爆款记录使用时间
     */
    private static function markCopywritingAsUsed(int $copywritingId, string $reason = ''): void
    {
        if ($copywritingId <= 0) {
            return;
        }

        $row = Db::name('ai_persona_synthesis_copywriting')
            ->where('id', $copywritingId)
            ->field('id,sv_device_viral_record_id,use_state')
            ->find();
        if (empty($row)) {
            return;
        }

        $now = time();
        $affected = 0;
        if ((int)($row['use_state'] ?? 0) === AiPersonaSynthesisCopywriting::USE_STATE_UNUSED) {
            $affected = Db::name('ai_persona_synthesis_copywriting')
                ->where('id', $copywritingId)
                ->where('use_state', AiPersonaSynthesisCopywriting::USE_STATE_UNUSED)
                ->update([
                    'use_state' => AiPersonaSynthesisCopywriting::USE_STATE_USED,
                    'update_time' => $now,
                ]);
        }

        $recordId = (int)($row['sv_device_viral_record_id'] ?? 0);
        $recordAffected = 0;
        if ($recordId > 0) {
            $recordAffected = Db::name('sv_device_viral_record')
                ->where('id', $recordId)
                ->where('use_time', 0)
                ->update([
                    'use_time' => $now,
                    'update_time' => $now,
                ]);
        }

        Log::channel('explosionVideoSynthesis')->write('copywriting_use_state更新: ' . json_encode([
            'copywriting_id' => $copywritingId,
            'viral_record_id' => $recordId,
            'reason' => $reason,
            'copywriting_affected' => $affected,
            'viral_record_affected' => $recordAffected,
            'use_time' => $now,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * 仿写失败降级进入纯 AI 前，写入 SvDeviceViralRecord status=7 错误标记。
     * 失败只记日志，不阻断后续合成。
     */
    private static function createImitationFallbackErrorRecord($copywritingRecord): void
    {
        try {
            $copywritingId = (int)($copywritingRecord->id ?? 0);
            if ($copywritingId <= 0) {
                return;
            }

            $contentPrefix = 'copywriting_imitation_degrade_error://' . $copywritingId . '/';
            $exists = SvDeviceViralRecord::where('status', SvDeviceViralRecord::STATUS_FALLBACK_ERROR)
                ->where('content', 'like', $contentPrefix . '%')
                ->findOrEmpty();
            if (!$exists->isEmpty()) {
                Log::channel('explosionVideoSynthesis')->write('仿写失败降级status=7已存在，跳过：' . json_encode([
                    'copywriting_id' => $copywritingId,
                    'existing_record_id' => (int)$exists->id,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                return;
            }

            $linkedRecord = null;
            $linkedId = (int)($copywritingRecord->sv_device_viral_record_id ?? 0);
            if ($linkedId > 0) {
                $linkedRecord = SvDeviceViralRecord::where('id', $linkedId)->findOrEmpty();
                if ($linkedRecord->isEmpty()) {
                    $linkedRecord = null;
                }
            }

            $now = time();
            $taskDay = (string)($linkedRecord->day
                ?? $copywritingRecord->day
                ?? date('Y-m-d'));
            if ($taskDay === '') {
                $taskDay = date('Y-m-d');
            }
            $dayKey = str_replace('-', '', $taskDay);
            $errorContent = $contentPrefix . $dayKey . '/' . uniqid('', true);
            $errorHash = hash('sha256', $errorContent);

            $deviceCode = (string)($linkedRecord->device_code ?? $copywritingRecord->device_code ?? '');
            $personaId = (int)($linkedRecord->persona_id ?? $copywritingRecord->persona_id ?? 0);
            $publishMediaType = (int)($linkedRecord->publish_media_type
                ?? $copywritingRecord->publish_media_type
                ?? AiPersona::PUBLISH_MEDIA_TYPE_VIDEO);
            if ($publishMediaType <= 0) {
                $publishMediaType = AiPersona::PUBLISH_MEDIA_TYPE_VIDEO;
            }

            // remark 仅取关联 sv_device_viral_record_id 对应记录；无记录或 remark 为空则用默认文案
            $linkedRemark = trim((string)($linkedRecord->remark ?? ''));
            $failureRemark = $linkedRemark !== '' ? $linkedRemark : '爆款仿写失败降级';

            $errorRecord = SvDeviceViralRecord::create([
                'user_id'            => (int)($linkedRecord->user_id ?? $copywritingRecord->user_id ?? 0),
                'viral_id'           => (int)($linkedRecord->viral_id ?? 0),
                'viral_account_id'   => (int)($linkedRecord->viral_account_id ?? 0),
                'auto_type'          => (int)($linkedRecord->auto_type ?? 1),
                'device_code'        => $deviceCode,
                'account'            => (string)($linkedRecord->account ?? ''),
                'nickname'           => (string)($linkedRecord->nickname ?? ''),
                'persona_id'         => $personaId,
                'keyword'            => (string)($linkedRecord->keyword ?? ''),
                'generation_types'   => $linkedRecord->generation_types ?? [],
                'publish_platform'   => (int)($linkedRecord->publish_platform ?? 4),
                'publish_media_type' => $publishMediaType,
                'video_duration'     => 0,
                'content'            => $errorContent,
                'hash'               => $errorHash,
                'copywriting'        => [],
                'copywriting_type'   => SvDeviceViralRecord::COPYWRITING_TYPE_FALLBACK_ERROR,
                'status'             => SvDeviceViralRecord::STATUS_FALLBACK_ERROR,
                'remark'             => $failureRemark,
                'day'                => $taskDay,
                'use_time'           => $now,
                'retry'              => 0,
                'create_time'        => $now,
                'update_time'        => $now,
            ]);

            Log::channel('explosionVideoSynthesis')->write('仿写失败降级写入status=7成功：' . json_encode([
                'copywriting_id' => $copywritingId,
                'linked_record_id' => $linkedId,
                'error_record_id' => (int)$errorRecord->id,
                'device_code' => $deviceCode,
                'persona_id' => $personaId,
                'remark' => $failureRemark,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (\Throwable $th) {
            Log::channel('explosionVideoSynthesis')->write('仿写失败降级写入status=7失败：' . json_encode([
                'copywriting_id' => (int)($copywritingRecord->id ?? 0),
                'error' => $th->getMessage(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
    }

    /**
     * 核心执行流程
     */
    protected static function executeCoreSynthesis($copywritingRecord, $config, $text, $title, $source, $taskType = null, string $publishTopic = '')
    {
        $deviceCode = $copywritingRecord->device_code;
        $personaId = $copywritingRecord->persona_id;
        // 真设备查表；无手机模式的 cloud:{persona_id} 按人设造虚拟设备
        $device = CloudSvDevice::resolve($deviceCode);
        if ($device->isEmpty()) {
            throw new \Exception('设备不存在');
        }
        $persona = AiPersona::where('id', $personaId)->findOrEmpty();

        if ($persona->isEmpty()) throw new \Exception('设备或人设不存在');
        if ((int)$source === AiPersonaSynthesisConfig::COPYWRITING_SOURCE_IMITATE
            && self::hasOnlyNewsMixcutGenerationTypes($config)
        ) {
            Log::channel('explosionVideoSynthesis')->write('爆款仿写配置仅包含新闻体，新闻体固定AI生成，跳过文案维度：' . $copywritingRecord->id);
            self::markCopywritingAsUsed((int)$copywritingRecord->id, '新闻体固定AI生成跳过仿写文案');
            return false;
        }
        if ($persona->isEmpty()) throw new \Exception('人设不存在');
        $useMode = ShanjianVideoSettingLogic::resolvePersonaMaterialUseMode((int)$personaId);
        $materials = self::getMaterialsForImitation($device, $useMode);

        if (!$taskType) $taskType = self::getNextTaskType($deviceCode, $personaId, $config);

        // status=1 表示关键词/仿写失败，走 Coze 纯 AI 降级生成
        $isDowngrade = (int)($copywritingRecord->status == 1);

        return self::createImitationVideoTask($device, $persona, $config, $materials, $text, $title, $taskType, $source, $isDowngrade, null, '', $publishTopic);
    }

    /**
     * 创建任务逻辑
     */
    protected static function createImitationVideoTask($device, $persona, $config, $groupedData, $rewrittenText, $title, $taskType, $source, int $isDowngrade = 0, $materialKeywords = null, $execTime = '', string $publishTopic = '', array $pairedPublish = [], int $copywritingMusicGroupId = 0, array $copywritingMaterialGroupIds = [])
    {
        // 注:转码就绪/分辨率门禁已下沉到 ShanjianVideoTaskLogic::compositeVideoCron 下发闪剪前统一把关。
        // 这里只负责建 task(status=0,创作记录显示"生成中"),转码完成后由 cron 自动下发。
        $userId = $device->user_id;
        $deviceCode = $device->device_code;
        $card_name = $persona->persona_name ?? '';
        $card_introduced = $persona->persona_desc ?? '';
        $typeName = self::getShanjianTypeName($taskType);
        $keywordsForMaterial = $materialKeywords ?? $rewrittenText;
        $useMode = ShanjianVideoSettingLogic::resolvePersonaMaterialUseMode((int)($persona->id ?? 0));

        // AI 找素材在原图模式下照常走：抓来的素材只转存不转码，按原图硬规格判定后入库，
        // 不合格的降级给自动适配模式(见 splitGrabbedMaterialsByOriginalSpec)。
        $visualSource = ShanjianVideoSettingLogic::resolveVisualMaterialSource($config);
        $willGrabByAi = ShanjianVideoSettingLogic::canUseAiMaterials((int)$taskType, $visualSource);
        $squareGroupIds = $visualSource === AiPersonaSynthesisConfig::VISUAL_MATERIAL_SOURCE_SQUARE
            ? SquareAssetService::normalizeGroupIds($config->square_group_ids ?? [])
            : [];
        $squareGrouped = $visualSource === AiPersonaSynthesisConfig::VISUAL_MATERIAL_SOURCE_SQUARE
            ? SquareAssetService::publicGrouped((int)$userId, (int)($persona->id ?? 0), $squareGroupIds)
            : ['videos' => [], 'images' => []];

        // 「指定素材分组」与文案上的素材绑定，优先级和背景音乐一致：
        // 该类型已经指定了素材分组，就只用类型上的分组；没指定时，才用文案勾选的、且属于当前素材模式的那些分组。
        // 绑的是另一模式的分组时，当没绑定，不拿另一模式的素材。
        $typeMaterialGroupIds = AiPersonaSynthesisConfig::resolveTypeMaterialGroupIds($config, (int)$taskType);
        $keepOriginal = $useMode === ShanjianVideoSettingLogic::MATERIAL_USE_MODE_ORIGINAL
            ? MaterialModel::KEEP_ORIGINAL_YES
            : MaterialModel::KEEP_ORIGINAL_NO;
        $copyMaterialGroupIds = [];
        foreach ($copywritingMaterialGroupIds as $groupId) {
            $groupId = (int)$groupId;
            if ($groupId > 0 && MaterialGroupLogic::owns(
                (int)$userId,
                (int)($persona->id ?? 0),
                $groupId,
                $keepOriginal
            )) {
                $copyMaterialGroupIds[] = $groupId;
            }
        }
        $materialGroupIds = self::preferCopyMaterialGroup($typeMaterialGroupIds, $copyMaterialGroupIds);
        if ($materialGroupIds !== []) {
            $groupedData = self::filterGroupedMaterialsByMaterialGroups($groupedData, $materialGroupIds);
            $squareGrouped = ['videos' => [], 'images' => []];
            $willGrabByAi = false;
            if (empty($groupedData['videos']) && empty($groupedData['images'])) {
                throw new \Exception(self::MATERIAL_GROUP_EMPTY_REMARK);
            }
        }

        if ($useMode === ShanjianVideoSettingLogic::MATERIAL_USE_MODE_ORIGINAL
            && !$willGrabByAi
            && empty($groupedData['videos'])
            && empty($squareGrouped['videos'])
            && ShanjianVideoSettingLogic::originalModeRequiresVideo((int)$taskType)
        ) {
            throw new \Exception('人设下没有可用的原始素材');
        }

        // 新闻体一镜到底：只取 1 条视频，避免自动新闻体混剪不断切换素材。
        // 人设自动合成的三条链路都生效：云手机走本方法，有手机模式的社媒
        // （device\DeviceLogic::createVideoSynthesisTasks）与朋友圈（aiPersona\VideoSynthesis）
        // 共用同一套 resolveSingleShotNewsPick()。设备本地合成等其它链路仍走各自原有规则。
        $singleShot = (int)$taskType === AiPersonaSynthesisConfig::GENERATION_TYPE_NEWS
            && AiPersonaSynthesisConfig::resolveTypeSingleShot($config, AiPersonaSynthesisConfig::GENERATION_TYPE_NEWS);
        $singleShotDuration = 0;

        if ($singleShot) {
            $singleShotVideos = $groupedData['videos'] ?? [];
            if ($visualSource === AiPersonaSynthesisConfig::VISUAL_MATERIAL_SOURCE_SQUARE) {
                // 广场来源要并入上架分组的视频，口径与 selectMaterialsForLibraryAndSquare 一致
                [$ownGrouped] = SquareAssetService::splitOwnAndSquare([
                    'videos' => $groupedData['videos'] ?? [],
                    'images' => $groupedData['images'] ?? [],
                ]);
                $singleShotVideos = array_merge(
                    $ownGrouped['videos'] ?? [],
                    $squareGrouped['videos'] ?? []
                );
            }
            $newsDuration = self::getNewsMixcutDuration($config);
            // 一镜到底下每条视频素材只用一次：同一人设已被自动任务用过（含生成中）的视频不再取用，
            // 避免连续多天/多条任务反复合成同一条素材被平台判重复内容。
            // 混剪不受影响——素材可复用，选材按使用次数升序轮转，保证各素材使用次数接近。
            $singleShotPick = self::resolveSingleShotNewsPick($singleShotVideos, $newsDuration, (int)($persona->id ?? 0));
            $picked = $singleShotPick['picked'];
            if ($picked === []) {
                Log::channel('ipVideoSynthesis')->write('新闻体一镜到底无可合成视频' . json_encode([
                    'device_code' => $deviceCode,
                    'persona_id' => (int)($persona->id ?? 0),
                    'video_candidates' => $singleShotPick['total'],
                    'valid_candidates' => $singleShotPick['available'],
                    'used_candidates' => $singleShotPick['used'],
                    'news_duration' => $newsDuration,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                return self::createFailedSynthesisTask(
                    $device,
                    $persona,
                    (int)$taskType,
                    self::singleShotFailureRemark($singleShotPick['available']),
                    [
                        'config' => $config,
                        'copywriting_source' => (int)$source,
                        'title' => $title,
                        'msg' => $rewrittenText,
                    ]
                );
            }
            $selectedMaterials = [$picked];
            // 素材比设定时长短就出短成片：成片与终态结算都按素材实际时长，避免多扣
            $singleShotDuration = $singleShotPick['duration'];
            if (isset($picked['id'])) {
                Cache::store('material_redis')->inc('material_' . $picked['id'] . '_device_' . $deviceCode);
            }
        } elseif ($visualSource === AiPersonaSynthesisConfig::VISUAL_MATERIAL_SOURCE_SQUARE && $materialGroupIds === []) {
            $selectedMaterials = self::selectMaterialsForLibraryAndSquare(
                $groupedData['videos'] ?? [],
                $groupedData['images'] ?? [],
                (int)$taskType,
                $deviceCode,
                $config
            );
        } elseif ($willGrabByAi) {
            $selectedMaterials = self::selectMaterialsForTaskTypeAndVisualMaterialSource($groupedData['videos'], $groupedData['images'], $taskType, $deviceCode, $config, $keywordsForMaterial);
        } else {
            $selectedMaterials = self::selectMaterialsForTaskType($groupedData['videos'], $groupedData['images'], $taskType, $deviceCode, (int)$persona->id);
        }

        // 闪剪限制：素材总时长不能超过5分钟。图片按2s、视频按实际时长累计裁剪。
        $beforeTrim = $selectedMaterials;
        $selectedMaterials = self::trimMaterialsByDuration($selectedMaterials);
        if (empty($selectedMaterials)) throw new \Exception('人设下无可用素材');
        if ($useMode === ShanjianVideoSettingLogic::MATERIAL_USE_MODE_ORIGINAL
            && ShanjianVideoSettingLogic::originalModeRequiresVideo((int)$taskType)
        ) {
            $emptyVideoError = ShanjianVideoSettingLogic::originalModeEmptyVideoError($selectedMaterials, $beforeTrim);
            if ($emptyVideoError !== '') {
                throw new \Exception($emptyVideoError);
            }
        }

        Db::startTrans();
        try {
            $voiceId = '';
            $anchorId = '';
            $pic = '';
            $selectedAvatar = [];
            $scene = 'oralMixCutting';
            $extradata = [];
            switch ($taskType) {
                case 1:
                    $scene = 'virtualman';
                    $selectedAvatar = self::selectPersonaDigitalAvatarForAutoTask((int)$persona->id, (int)$userId);
                    if (!empty($selectedAvatar)) {
                        $anchorId = $selectedAvatar['third_avatar_id'] ?? '';
                        $voiceId = $selectedAvatar['third_voice_id'] ?? '';
                        $pic = $selectedAvatar['cover_url'] ?? '';
                    }
                    break;
                case 4:
                    // 新闻体混剪不需要音色，也不走 MiniMax TTS
                    $scene = 'newsMixCutting';
                    // 一镜到底：素材比设定时长短就按素材实际时长出片（终态仍按上游实际时长多退少补）
                    $extradata['videoDuration'] = $singleShot
                        ? $singleShotDuration
                        : self::getNewsMixcutDuration($config);
                    if ($singleShot) {
                        $extradata['single_shot'] = 1;
                    }
                    break;
                default:
                    $scene = 'oralMixCutting';
                    $voiceId = self::selectPersonaDigitalVoiceForAutoTask((int)$persona->id, (int)$userId, (int)$taskType);
                    break;
            }
            // 背景音乐按生成类型取：手机模式与无手机模式共用这条链路
            // 文案行绑定了音乐分组时，只在人设该类型没选分组的情况下生效（人设配置优先）
            $taskMusic = self::resolveMusicForTask($config, (int)$persona->id, (int)$taskType, $copywritingMusicGroupId);
            $extradata['volume'] = AiPersonaSynthesisConfig::normalizeMusicVolume($taskMusic['volume']);
            $extradata['speed_ratio'] = AiPersonaSynthesisConfig::resolveTypeSpeechRate($config, (int)$taskType);
            $extradata['material_use_mode'] = $useMode;
            if ($execTime !== '') {
                $extradata['exec_time'] = json_encode([$execTime], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            if ($device instanceof CloudSvDevice) {
                $extradata = ShanjianVideoTask::mergePublishCopy($extradata, '', '', '');
            }
            $extradata = self::applyPairedPublish($extradata, $pairedPublish);
            if (empty($voiceId) && $taskType != 4) throw new \Exception('未绑定有效音色');

            // MiniMax 仅数字人口播(1)/素材混剪(3)需要；新闻体(4)不走音频合成
            // 形象绑定 MiniMax 音色时同样走 TTS 中间任务（AutoVideoSynthesis 入口共用本逻辑）
            $contentForTts = trim((string)$rewrittenText);
            $needsVoiceSynthesis = in_array((int)$taskType, [1, 3], true);
            $isMinimaxVoice = $needsVoiceSynthesis
                && $voiceId !== ''
                && ShanjianVideoSettingLogic::isMinimaxVoiceId((string)$voiceId, (int)$userId);
            Log::channel('ipVideoSynthesis')->write('自动化音色判定' . json_encode([
                'device_code' => $deviceCode,
                'persona_id' => (int)$persona->id,
                'shanjian_type' => (int)$taskType,
                'voice_id' => $voiceId,
                'is_minimax' => $isMinimaxVoice ? 1 : 0,
                'has_tts_content' => $contentForTts !== '' ? 1 : 0,
                'avatar_id' => (int)($selectedAvatar['id'] ?? 0),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            if ($isMinimaxVoice && $contentForTts === '') {
                $fallbackVoiceId = self::resolveNonMinimaxFallbackVoiceId(
                    (int)$persona->id,
                    (int)$userId,
                    (int)$taskType,
                    $selectedAvatar,
                    (string)$voiceId
                );
                if ($fallbackVoiceId === '' || $fallbackVoiceId === $voiceId) {
                    throw new \Exception('MiniMax音色需要文案，当前任务无文案且无人设可用非MiniMax音色');
                }
                Log::channel('ipVideoSynthesis')->write('MiniMax无文案降级非MiniMax音色' . json_encode([
                    'device_code' => $deviceCode,
                    'persona_id' => (int)$persona->id,
                    'from_voice_id' => $voiceId,
                    'to_voice_id' => $fallbackVoiceId,
                    'shanjian_type' => (int)$taskType,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $voiceId = $fallbackVoiceId;
                $isMinimaxVoice = false;
            }

            $formattedMaterials = [];
            $materialLogs = [];
            foreach ($selectedMaterials as $m) {
                if (empty($pic)) $pic = $m['thumbnail_url'];
                $isVideo = (int)($m['material_type'] ?? 0) === 1;
                $formattedMaterials[] = [
                    'type' => $isVideo ? 'video' : 'image',
                    'fileUrl' => $m['file_url'],
                    // 图片固定按2s计入（与闪剪侧校验口径一致），避免 duration=0 导致本地低估
                    'duration' => $isVideo ? (int)max(0, (float)($m['duration'] ?? 0)) : 2
                ];
                $materialLogs[] = [
                    'material_id' => $m['id'],
                    'user_id' => $userId,
                    'persona_id' => $persona->id,
                    'use_scene' => 1,
                    'create_time' => time()
                ];
            }

            // --- 修正后的 ShanjianVideoSetting Copywriting 格式 ---
            // 格式：[{"title":"标题","content":"文案内容"}]
            $settingCopywriting = '';
            $copyData = [];
            if ($source == 3) {
                $settingCopywriting = json_encode([], JSON_UNESCAPED_UNICODE);
            } else {
                $copyData = [
                    [
                        'title'   => $title,
                        'content' => $rewrittenText
                    ]
                ];
                $settingCopywriting = json_encode($copyData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $taskId = generate_unique_task_id();
            $coverKeywords = $rewrittenText;
            if ($source == 3 && $coverKeywords === '') {
                $coverKeywords = $title ?: ($card_introduced ?: $card_name);
            }
            $cover = self::resolveCoverByConfig($config, (string)$pic, (string)$coverKeywords, (int)$userId, $taskId);
            $pic = $cover['pic'];
            $thumb_status = $cover['thumb_status'];
            $cover_result_id = $cover['cover_result_id'];

            $settingName = '社媒平台-' . mb_substr($title, 0, 8) . '-' . date('YmdHis');
            foreach ($formattedMaterials as &$m) {
                $m['fileUrl'] = FileService::getFileUrl($m['fileUrl']);
            }
            unset($m);

            $music_url = $taskMusic['url'];
            $clipId = SynthesisTemplateConfigService::pickTemplateId(
                $config->template_config ?? [],
                (int)$taskType,
                1
            );
            $visual_material_source = (int)$config->visual_material_source;
            if ($source == 3 || in_array($taskType, [3, 4], true)) {
                $visual_material_source = 3;
            }

            $pendingTask = [
                'name' => $settingName,
                'pic' => $pic,
                'task_id' => $taskId,
                'status' => 0,
                'audio_type' => 1,
                'auto_type' => 1,
                'card_name' => $card_name,
                'card_introduced' => $card_introduced,
                'device_code' => $deviceCode,
                'shanjian_type' => $taskType,
                'user_id' => $userId,
                'anchor_id' => $anchorId,
                'voice_id' => $voiceId ?: '',
                'persona_id' => $persona->id,
                'music_url' => $music_url,
                'title' => $title,
                'msg' => $rewrittenText,
                'material' => json_encode($formattedMaterials, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'clip_id' => $clipId,
                'copywriting_source' => $source,
                'extra' => json_encode($extradata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'visual_material_source' => $visual_material_source,
                'video_cover_source' => $config->video_cover_source,
                'thumb_status' => $thumb_status,
                'cover_result_id' => $cover_result_id,
                'is_downgrade' => $isDowngrade,
            ];

            if ($isMinimaxVoice) {
                // 对齐手动 addType3：先建 setting + MiniMax TTS 中间任务，并同步落 status=-1 占位视频任务，
                // 供列表立即展示；TTS/ASR 完成后由 VoiceLogic 回填 audio_url 并改为 status=0。
                $pendingTask['status'] = -1;
                $requestJson = [
                    'user_id' => $userId,
                    'auto_pending_task' => $pendingTask,
                    'copywriting' => $copyData,
                    'voice' => $voiceId,
                ];
                $setting = ShanjianVideoSetting::create([
                    'name'          => $settingName,
                    'auto_type'     => 1,
                    'device_code'   => $deviceCode,
                    'user_id'       => $userId,
                    'task_id'       => generate_unique_task_id(),
                    'status'        => 2,
                    'shanjian_type' => $taskType,
                    'copywriting'   => $settingCopywriting,
                    'material'      => json_encode($formattedMaterials, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'voice'         => $voiceId ?: '',
                    'video_count'   => 1,
                    'request_json'  => json_encode($requestJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'create_time'   => time(),
                    'update_time'   => time()
                ]);

                $minimaxTask = ShanjianVideoSettingLogic::createAudioTask(
                    $setting->id,
                    $voiceId,
                    [['content' => $contentForTts]],
                    (int)$userId
                );
                $minimaxTaskId = (int)($minimaxTask->id ?? 0);

                $task = ShanjianVideoTask::create(array_merge($pendingTask, [
                    'video_setting_id' => $setting->id,
                    'minimax_task_id' => $minimaxTaskId,
                    'audio_url' => '',
                    'create_time' => time(),
                    'update_time' => time(),
                ]));

                foreach ($materialLogs as &$log) {
                    $log['task_id'] = $task->id;
                }
                unset($log);
                MaterialUseLog::insertAll($materialLogs);

                Db::commit();
                Log::channel('ipVideoSynthesis')->write('自动化命中MiniMax音色，已建占位任务等待TTS' . json_encode([
                    'setting_id' => $setting->id,
                    'task_id' => $task->id,
                    'minimax_task_id' => $minimaxTaskId,
                    'voice_id' => $voiceId,
                    'device_code' => $deviceCode,
                    'persona_id' => $persona->id,
                    'shanjian_type' => $taskType,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                return ['task_id' => $task->id, 'setting_id' => $setting->id, 'minimax_pending' => 1];
            }

            $setting = ShanjianVideoSetting::create([
                'name'          => $settingName,
                'auto_type'     => 1,
                'device_code'   => $deviceCode,
                'user_id'       => $userId,
                'task_id'       => generate_unique_task_id(),
                'status'        => 2,
                'shanjian_type' => $taskType,
                'copywriting'   => $settingCopywriting,
                'material'      => json_encode($formattedMaterials, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'voice'         => $voiceId ?: '',
                'video_count'   => 1,
                'create_time'   => time(),
                'update_time'   => time()
            ]);

            $task = ShanjianVideoTask::create(array_merge($pendingTask, [
                'video_setting_id' => $setting->id,
                'create_time' => time(),
                'update_time' => time(),
            ]));

            foreach ($materialLogs as &$log) {
                $log['task_id'] = $task->id;
            }
            MaterialUseLog::insertAll($materialLogs);

            Db::commit();
            return ['task_id' => $task->id];
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }

    /**
     * 远程文件转存（兼容方法不存在或单文件失败场景）
     */
    public static function transcodeRemoteFileBySourceSafe(string $fileUrl, string $type, int $userId, int $timeout = 0, ?int &$outSize = null, bool $skipTranscode = false): ?string
    {
        $outSize = 0;
        if (array_key_exists('transcode', self::$testHooks)) {
            $hook = self::$testHooks['transcode'];
            if ($hook instanceof \Throwable) {
                throw $hook;
            }
            if (is_callable($hook)) {
                $ret = $hook($fileUrl, $type, $userId, $timeout);
                if ($ret === false) {
                    return null;
                }
                if (is_array($ret)) {
                    $outSize = (int)($ret['size'] ?? $ret['file_size'] ?? 0);
                    $url = (string)($ret['url'] ?? '');
                    return $url !== '' ? $url : $fileUrl;
                }
                return is_string($ret) && $ret !== '' ? $ret : $fileUrl;
            }
            if ($hook === false) {
                return null;
            }
            if (is_array($hook)) {
                $outSize = (int)($hook['size'] ?? $hook['file_size'] ?? 0);
                $url = (string)($hook['url'] ?? '');
                return $url !== '' ? $url : $fileUrl;
            }
            return is_string($hook) && $hook !== '' ? $hook : $fileUrl;
        }
        if (!method_exists(UploadService::class, 'transcodeRemoteFileBySource')) {
            throw new \RuntimeException('UploadService::transcodeRemoteFileBySource 方法不可用');
        }
        $startAt = microtime(true);
        $timeout = $timeout > 0 ? $timeout : self::transcodeTimeoutSec($type);
        Log::channel('explosionVideoSynthesis')->write('transcode监控:start ' . json_encode([
            'type' => $type,
            'user_id' => $userId,
            'timeout_sec' => $timeout,
            'url' => mb_substr($fileUrl, 0, 200),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        try {
            $localFileUrl = UploadService::transcodeRemoteFileBySource($fileUrl, $type, $userId, 0, $timeout, $outSize, $skipTranscode);
            Log::channel('explosionVideoSynthesis')->write('transcode监控:end ' . json_encode([
                'type' => $type,
                'user_id' => $userId,
                'elapsed_ms' => (int)((microtime(true) - $startAt) * 1000),
                'success' => !empty($localFileUrl),
                'size' => $outSize,
                'local_url' => !empty($localFileUrl) ? mb_substr((string)$localFileUrl, 0, 200) : '',
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            return $localFileUrl ?: null;
        } catch (\Throwable $e) {
            Log::channel('explosionVideoSynthesis')->write('transcode监控:exception ' . json_encode([
                'type' => $type,
                'user_id' => $userId,
                'elapsed_ms' => (int)((microtime(true) - $startAt) * 1000),
                'url' => mb_substr($fileUrl, 0, 200),
                'error' => $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            return null;
        }
    }

    /**
     * 视频文案带了发布标题或正文时，写成片快照。两边都空则不覆盖，云端之后仍按原规则生成。
     */
    protected static function applyPairedPublish(array $extra, array $paired): array
    {
        $title = trim((string)($paired['title'] ?? ''));
        $content = trim((string)($paired['content'] ?? ''));
        if ($title === '' && $content === '') {
            return $extra;
        }
        return ShanjianVideoTask::mergePublishCopy($extra, $title, $content, (string)($paired['topic'] ?? ''));
    }

    /**
     * 创建失败的视频合成任务记录（Setting + Task）
     */
    public static function createFailedSynthesisTask($device, $persona, int $taskType, string $remark, array $options = []): ?array
    {
        try {
            return Db::transaction(function () use ($device, $persona, $taskType, $remark, $options) {
            $userId = (int)$device->user_id;
            $deviceCode = (string)$device->device_code;
            $cardName = $persona->persona_name ?? '';
            $cardIntroduced = $persona->persona_desc ?? '';
            $typeName = self::getShanjianTypeName($taskType);
            $wechatType = (int)($options['wechat_type'] ?? 0);
            $namePrefix = $wechatType ? '朋友圈' : '社媒平台';
            $title = (string)($options['title'] ?? ($namePrefix . '-生成失败-' . $typeName));
            $msg = (string)($options['msg'] ?? '');
            $source = (int)($options['copywriting_source'] ?? 0);
            $remark = mb_substr($remark, 0, 255);

            $config = $options['config'] ?? null;
            $visualMaterialSource = (int)($options['visual_material_source'] ?? ($config->visual_material_source ?? 0));
            $videoCoverSource = (int)($options['video_cover_source'] ?? ($config->video_cover_source ?? 0));

            $settingCopywriting = '';
            if ($msg !== '' || $title !== '') {
                $settingCopywriting = json_encode([
                    ['title' => $title, 'content' => $msg],
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }

            $extradata = [];
            if (!empty($options['exec_time'])) {
                $extradata['exec_time'] = json_encode([$options['exec_time']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $extradata['material_use_mode'] = ShanjianVideoSettingLogic::resolvePersonaMaterialUseMode(
                (int)($persona->id ?? 0)
            );
            if ($device instanceof CloudSvDevice) {
                $extradata = ShanjianVideoTask::mergePublishCopy($extradata, '', '', '');
            }
            $extradata = self::applyPairedPublish($extradata, (array)($options['paired_publish'] ?? []));

            $settingName = $namePrefix . '-' . mb_substr($title, 0, 8) . '-' . date('YmdHis') . '-' . $typeName;
            $setting = ShanjianVideoSetting::create([
                'name' => $settingName,
                'auto_type' => 1,
                'wechat_type' => $wechatType,
                'device_code' => $deviceCode,
                'user_id' => $userId,
                'task_id' => generate_unique_task_id(),
                'status' => 5,
                'shanjian_type' => $taskType,
                'copywriting' => $settingCopywriting,
                'material' => json_encode([], JSON_UNESCAPED_UNICODE),
                'video_count' => 1,
                'success_num' => 0,
                'error_num' => 1,
                'create_time' => time(),
                'update_time' => time(),
            ]);

            $task = ShanjianVideoTask::create([
                'name' => $settingName,
                'pic' => '',
                'task_id' => generate_unique_task_id(),
                'status' => ShanjianVideoTask::STATUS_FAILED,
                'remark' => $remark,
                'audio_type' => 1,
                'auto_type' => 1,
                'wechat_type' => $wechatType,
                'device_code' => $deviceCode,
                'shanjian_type' => $taskType,
                'user_id' => $userId,
                'video_setting_id' => $setting->id,
                'anchor_id' => '',
                'voice_id' => '',
                'persona_id' => $persona->id,
                'card_name' => $cardName,
                'card_introduced' => $cardIntroduced,
                'title' => $title,
                'msg' => $msg,
                'material' => json_encode([], JSON_UNESCAPED_UNICODE),
                'clip_id' => '',
                'music_url' => '',
                'copywriting_source' => $source,
                'extra' => json_encode($extradata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'visual_material_source' => $visualMaterialSource,
                'video_cover_source' => $videoCoverSource,
                'is_downgrade' => (int)($options['is_downgrade'] ?? 0),
                'create_time' => time(),
                'update_time' => time(),
            ]);

            return [
                'task_id' => $task->id,
                'setting_id' => $setting->id,
                'failed' => true,
            ];
            });
        } catch (\Throwable $e) {
            $channel = $options['log_channel'] ?? (!empty($options['wechat_type']) ? 'wechatVideoSynthesis' : 'ipVideoSynthesis');
            Log::channel($channel)->write('创建失败视频任务记录异常: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * 人设内容记录「重新生成」：失败占位任务没有 clip_id/素材，不能直接丢给闪剪。
     * 按当前人设合成配置把缺失字段补齐，仍保持 status=失败，由 retryFailedGenerate 改待处理。
     */
    public static function hydrateFailedAutoTask(ShanjianVideoTask $task): void
    {
        $taskType = (int)$task->shanjian_type;
        $userId = (int)$task->user_id;
        $personaId = (int)$task->persona_id;
        $deviceCode = (string)$task->device_code;
        if ($personaId <= 0) {
            throw new \Exception('任务未绑定人设，无法重新生成');
        }

        $persona = AiPersona::where('id', $personaId)->findOrEmpty();
        if ($persona->isEmpty()) {
            throw new \Exception('人设不存在或已删除');
        }
        $device = CloudSvDevice::resolve($deviceCode);
        if ($device->isEmpty()) {
            throw new \Exception('设备不存在');
        }

        $config = AiPersonaSynthesisConfig::where('persona_id', $personaId)
            ->where('user_id', $userId)
            ->findOrEmpty();

        $extra = is_array($task->extra) ? $task->extra : [];
        $needClip = trim((string)$task->clip_id) === '';
        $needMaterial = !self::taskHasUsableMaterial($task);
        $needCopy = self::isFailedPlaceholderCopy((string)$task->title, (string)$task->msg);
        $needVoice = $taskType !== 4 && trim((string)$task->voice_id) === '';
        $needAnchor = $taskType === 1 && trim((string)$task->anchor_id) === '';

        if ($needClip) {
            $task->clip_id = SynthesisTemplateConfigService::pickTemplateId(
                $config->isEmpty() ? [] : ($config->template_config ?? []),
                $taskType,
                1
            );
        }

        if ($needAnchor || ($taskType === 1 && $needVoice)) {
            $avatar = self::selectPersonaDigitalAvatarForAutoTask($personaId, $userId);
            if (empty($avatar)) {
                throw new \Exception('人设未绑定数字人形象，无法重新生成数字人口播');
            }
            if ($needAnchor) {
                $task->anchor_id = (string)($avatar['third_avatar_id'] ?? '');
            }
            if ($needVoice && trim((string)($avatar['third_voice_id'] ?? '')) !== '') {
                $task->voice_id = (string)$avatar['third_voice_id'];
                $needVoice = false;
            }
            if (trim((string)$task->pic) === '' && !empty($avatar['cover_url'])) {
                $task->pic = (string)$avatar['cover_url'];
            }
        }

        if ($needVoice) {
            $voiceId = self::selectPersonaDigitalVoiceForAutoTask($personaId, $userId, $taskType, true);
            if ($voiceId === '') {
                $voiceId = self::selectPersonaDigitalVoiceForAutoTask($personaId, $userId, $taskType, false);
            }
            if ($voiceId === '') {
                throw new \Exception('人设未绑定音色，无法重新生成');
            }
            $task->voice_id = $voiceId;
        }

        if ($needCopy) {
            $keywords = \app\api\logic\aiPersona\VideoSynthesis::buildCozeKeywords(
                $deviceCode,
                $userId,
                $personaId,
                (int)($persona->persona_type ?? 0)
            );
            $sn = match ($taskType) {
                1 => 5,
                4 => 2,
                default => 3,
            };
            $copyResult = AutoDeviceSettingLogic::copywriting([
                'sn' => $sn,
                'number' => 1,
                'length' => $taskType === 1 ? 100 : 80,
                'keywords' => $keywords,
            ], $userId, 6);
            $msg = self::firstCopywritingText($copyResult);
            if ($msg === '') {
                throw new \Exception('文案重新生成失败，请稍后重试');
            }
            $titleResult = AutoDeviceSettingLogic::copywriting([
                'sn' => 8,
                'number' => 1,
                'length' => 15,
                'keywords' => $msg,
            ], $userId, 6);
            $title = VideoTitleSanitizer::one(self::firstCopywritingText($titleResult));
            if ($title === '') {
                $title = mb_substr($msg, 0, 25);
            }
            $task->msg = $msg;
            $task->title = $title;
        }

        $msg = trim((string)$task->msg);
        $title = trim((string)$task->title);
        $typeName = self::getShanjianTypeName($taskType);
        $namePrefix = (int)$task->wechat_type === 1 ? '朋友圈' : '社媒平台';
        if ($title !== '' && mb_strpos($title, '生成失败') === false) {
            $task->name = $namePrefix . '-' . mb_substr($title, 0, 8) . '-' . date('YmdHis') . '-' . $typeName;
        }

        $formattedMaterials = [];
        if ($needMaterial) {
            $selected = self::selectMaterialsForFailedAutoTask(
                $device,
                $persona,
                $config,
                $taskType,
                $deviceCode,
                $msg,
                (int)$task->wechat_type
            );
            if ($selected === []) {
                throw new \Exception('人设下无可用素材，请先补充素材后再重新生成');
            }
            $materialLogs = [];
            foreach ($selected as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $isVideo = (($item['type'] ?? '') === 'video')
                    || (int)($item['material_type'] ?? 0) === 1;
                $fileUrl = trim((string)($item['fileUrl'] ?? $item['file_url'] ?? ''));
                if ($fileUrl === '') {
                    continue;
                }
                $formattedMaterials[] = [
                    'type' => $isVideo ? 'video' : 'image',
                    'fileUrl' => FileService::getFileUrl($fileUrl),
                    'duration' => $isVideo ? (int)max(0, (float)($item['duration'] ?? 0)) : 2,
                ];
                if (!empty($item['id'])) {
                    $materialLogs[] = [
                        'material_id' => (int)$item['id'],
                        'user_id' => $userId,
                        'persona_id' => $personaId,
                        'task_id' => (int)$task->id,
                        'use_scene' => 1,
                        'use_status' => 0,
                        'create_time' => time(),
                        'update_time' => time(),
                    ];
                }
                if (trim((string)$task->pic) === '') {
                    $task->pic = (string)($item['thumbnail_url'] ?? $item['cover'] ?? '');
                }
            }
            if ($formattedMaterials === []) {
                throw new \Exception('人设下无可用素材，请先补充素材后再重新生成');
            }
            $task->material = $formattedMaterials;
            if ($materialLogs !== []) {
                MaterialUseLog::insertAll($materialLogs);
            }
        }

        $taskMusic = $config->isEmpty()
            ? ['url' => self::resolveSystemMusicUrl(), 'volume' => AiPersonaSynthesisConfig::MUSIC_VOLUME_DEFAULT]
            : self::resolveMusicForTask($config, $personaId, $taskType);
        if (trim((string)$task->music_url) === '') {
            $task->music_url = (string)$taskMusic['url'];
        }
        $extra['volume'] = AiPersonaSynthesisConfig::normalizeMusicVolume($taskMusic['volume'] ?? AiPersonaSynthesisConfig::MUSIC_VOLUME_DEFAULT);
        $extra['speed_ratio'] = $config->isEmpty()
            ? AiPersonaSynthesisConfig::SPEECH_RATE_DEFAULT
            : AiPersonaSynthesisConfig::resolveTypeSpeechRate($config, $taskType);
        $extra['material_use_mode'] = ShanjianVideoSettingLogic::resolvePersonaMaterialUseMode($personaId);
        $task->extra = $extra;

        if (!(int)$task->visual_material_source) {
            $task->visual_material_source = ShanjianVideoSettingLogic::resolveVisualMaterialSource($config);
        }
        if (trim((string)$task->pic) !== '' && (int)$task->thumb_status === 0) {
            $cover = self::resolveManualCoverByConfig($config->isEmpty() ? null : $config, (string)$task->pic);
            $task->pic = $cover['pic'] ?: $task->pic;
            $task->thumb_status = (int)($cover['thumb_status'] ?? 4);
        }

        $task->update_time = time();
        $task->save();

        $settingId = (int)$task->video_setting_id;
        if ($settingId > 0) {
            $setting = ShanjianVideoSetting::where('id', $settingId)->find();
            if ($setting) {
                $settingData = [
                    'name' => (string)$task->name,
                    'voice' => (string)$task->voice_id,
                    'update_time' => time(),
                ];
                if ($formattedMaterials !== []) {
                    $settingData['material'] = json_encode($formattedMaterials, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
                if ($title !== '' || $msg !== '') {
                    $settingData['copywriting'] = json_encode([
                        ['title' => $title, 'content' => $msg],
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
                $setting->save($settingData);
            }
        }

        Log::channel('shanjiannotice')->write('retry_hydrate 失败占位任务已补齐参数' . json_encode([
            'id' => (int)$task->id,
            'shanjian_type' => $taskType,
            'clip_id' => (string)$task->clip_id,
            'material_count' => is_array($task->material) ? count($task->material) : 0,
            'need_clip' => $needClip ? 1 : 0,
            'need_material' => $needMaterial ? 1 : 0,
            'need_copy' => $needCopy ? 1 : 0,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function isFailedPlaceholderCopy(string $title, string $msg): bool
    {
        $title = trim($title);
        $msg = trim($msg);
        if ($msg === '') {
            return true;
        }
        return $title === '' || mb_strpos($title, '生成失败') !== false;
    }

    /**
     * 取文案/标题正文。高级文案 sn≠0 中台常回字符串，用 content[0] 会变成第一个字节，写入 name 触发 MySQL 1366。
     *
     * @param mixed $result
     */
    public static function firstCopywritingText($result): string
    {
        $content = is_array($result) ? ($result['content'] ?? '') : $result;
        if (is_array($content)) {
            $first = $content[0] ?? $content['0'] ?? '';
            if (is_array($first)) {
                $first = $first['content'] ?? $first['title'] ?? '';
            }
            return trim((string)$first);
        }
        return trim((string)$content);
    }

    private static function taskHasUsableMaterial(ShanjianVideoTask $task): bool
    {
        $material = is_array($task->material) ? $task->material : [];
        foreach ($material as $item) {
            if (!is_array($item)) {
                continue;
            }
            $fileUrl = trim((string)($item['fileUrl'] ?? $item['file_url'] ?? $item['url'] ?? ''));
            if ($fileUrl !== '' && $fileUrl !== '0') {
                return true;
            }
        }
        return false;
    }

    private static function selectMaterialsForFailedAutoTask(
        $device,
        $persona,
        $config,
        int $taskType,
        string $deviceCode,
        string $copyText,
        int $wechatType = 0
    ): array {
        $useMode = ShanjianVideoSettingLogic::resolvePersonaMaterialUseMode((int)($persona->id ?? 0));
        $groupedData = $wechatType === 1
            ? self::loadCircleMaterialsForFailedAutoTask($device, $persona, $useMode)
            : self::getMaterialsForImitation($device, $useMode);

        $materialGroup = self::applyTypeMaterialGroups($groupedData, $config, $taskType);
        $typeVideos = $materialGroup['grouped']['videos'] ?? [];
        $typeImages = $materialGroup['grouped']['images'] ?? [];
        if ($materialGroup['active'] && $typeVideos === [] && $typeImages === []) {
            throw new \Exception(self::MATERIAL_GROUP_EMPTY_REMARK);
        }

        $visualSource = ShanjianVideoSettingLogic::resolveVisualMaterialSource($config);
        $squareEnabled = !$materialGroup['active']
            && $visualSource === AiPersonaSynthesisConfig::VISUAL_MATERIAL_SOURCE_SQUARE;
        $aiMaterialsEnabled = !$materialGroup['active']
            && ShanjianVideoSettingLogic::canUseAiMaterials($taskType, $visualSource);

        $singleShot = $taskType === AiPersonaSynthesisConfig::GENERATION_TYPE_NEWS
            && !$config->isEmpty()
            && AiPersonaSynthesisConfig::resolveTypeSingleShot($config, AiPersonaSynthesisConfig::GENERATION_TYPE_NEWS);

        if ($singleShot) {
            $singleShotVideos = $typeVideos;
            if ($squareEnabled) {
                $publicGrouped = SquareAssetService::publicGrouped(
                    (int)$device->user_id,
                    (int)$persona->id,
                    SquareAssetService::normalizeGroupIds($config->square_group_ids ?? [])
                );
                $singleShotVideos = self::mergeSingleShotVideos($singleShotVideos, $publicGrouped['videos'] ?? []);
            }
            $pick = self::resolveSingleShotNewsPick(
                $singleShotVideos,
                self::getNewsMixcutDuration($config),
                (int)$persona->id
            );
            if (($pick['picked'] ?? []) === []) {
                throw new \Exception(self::singleShotFailureRemark((int)($pick['available'] ?? 0)));
            }
            $selected = [$pick['picked']];
        } elseif ($squareEnabled) {
            $selected = self::selectMaterialsForLibraryAndSquare(
                $typeVideos,
                $typeImages,
                $taskType,
                $deviceCode,
                $config
            );
        } elseif ($aiMaterialsEnabled) {
            $selected = self::selectMaterialsForTaskTypeAndVisualMaterialSource(
                $typeVideos,
                $typeImages,
                $taskType,
                $deviceCode,
                $config,
                $copyText
            );
        } else {
            $selected = self::selectMaterialsForTaskType(
                $typeVideos,
                $typeImages,
                $taskType,
                $deviceCode,
                (int)$persona->id
            );
        }

        return self::trimMaterialsByDuration(is_array($selected) ? $selected : []);
    }

    /** 朋友圈失败占位：对齐 VideoSynthesis 的 is_wechat / keep_original 口径 */
    private static function loadCircleMaterialsForFailedAutoTask($device, $persona, int $useMode): array
    {
        $isOriginalMode = $useMode === ShanjianVideoSettingLogic::MATERIAL_USE_MODE_ORIGINAL;
        $keepOriginal = $isOriginalMode
            ? MaterialModel::KEEP_ORIGINAL_YES
            : MaterialModel::KEEP_ORIGINAL_NO;
        $isWechatMaterial = ($isOriginalMode || (int)($persona->wechat_publish_mode ?? 0) === 3) ? 0 : 1;

        $all = MaterialModel::where('persona_id', (int)$device->persona_id)
            ->where('use_status', 1)
            ->where('is_wechat', $isWechatMaterial)
            ->where('publish_mode', 1)
            ->where('keep_original', $keepOriginal)
            ->whereIn('material_type', [MaterialModel::MATERIAL_TYPE_VIDEO, MaterialModel::MATERIAL_TYPE_IMAGE])
            ->select()
            ->toArray();

        $res = ['videos' => [], 'images' => []];
        foreach ($all as $item) {
            if ((int)$item['material_type'] === MaterialModel::MATERIAL_TYPE_VIDEO) {
                $res['videos'][] = $item;
            } elseif ((int)$item['material_type'] === MaterialModel::MATERIAL_TYPE_IMAGE) {
                $res['images'][] = $item;
            }
        }
        return $res;
    }

    protected static function getNextTaskType($deviceCode, $personaId, $config)
    {
        $isImitationConfig = (int)($config->copywriting_source ?? 0) === AiPersonaSynthesisConfig::COPYWRITING_SOURCE_IMITATE;
        $generationTypes = $isImitationConfig
            ? self::getImitationGenerationTypes($config)
            : ($config->generation_types ?? []);
        if (empty($generationTypes)) {
            $taskType = 3;
        } else {
            $rotationTypes = array_values(array_map('intval', $generationTypes));
            // 轮转锚点必须与轮转列表同口径：仿写配置的列表已排除新闻体(4)，
            // 若锚点仍按全量任务取上一条类型，命中新闻体时 array_search 查不到，
            // 轮转会被打回列表首个类型，数字人口播(1)永远轮不到。
            $lastType = ShanjianVideoTask::where('device_code', $deviceCode)
                ->where('persona_id', $personaId)
                ->where('auto_type', 1)
                ->where('wechat_type', 0)
                ->whereIn('shanjian_type', $rotationTypes)
                ->order('id', 'desc')
                ->value('shanjian_type');
            $taskType = self::resolveNextRotationType($rotationTypes, $lastType);
        }

        $resolvedTaskType = self::resolveTaskTypeByVoice($taskType, $personaId, (int)$config->user_id);
        if ($isImitationConfig && $resolvedTaskType === 4) {
            return $taskType;
        }

        return $resolvedTaskType;
    }

    /**
     * 按轮转列表计算下一个生成类型。
     * 锚点类型不在列表内（含无历史任务）时回到列表首个类型。
     *
     * @param array<int, int|string> $rotationTypes
     * @param int|string|null $lastType
     */
    protected static function resolveNextRotationType(array $rotationTypes, $lastType): int
    {
        $rotationTypes = array_values(array_map('intval', $rotationTypes));
        if (empty($rotationTypes)) {
            return 3;
        }

        $currentIndex = $lastType === null ? false : array_search((int)$lastType, $rotationTypes, true);
        if ($currentIndex === false) {
            return $rotationTypes[0];
        }

        return $rotationTypes[($currentIndex + 1) % count($rotationTypes)];
    }

    protected static function hasOnlyNewsMixcutGenerationTypes($config): bool
    {
        $generationTypes = $config->generation_types ?? [];
        if (!is_array($generationTypes) || empty($generationTypes)) {
            return false;
        }

        foreach ($generationTypes as $type) {
            if ((int)$type !== 4) {
                return false;
            }
        }

        return true;
    }

    protected static function getImitationGenerationTypes($config): array
    {
        $generationTypes = $config->generation_types ?? [];
        if (!is_array($generationTypes)) {
            return [];
        }

        return array_values(array_filter($generationTypes, static function ($type) {
            return (int)$type !== 4;
        }));
    }

    protected static function getNewsMixcutDuration($config = null): int
    {
        $duration = $config->news_mixcut_duration ?? AiPersonaSynthesisConfig::NEWS_MIXCUT_DURATION_DEFAULT;
        return AiPersonaSynthesisConfig::normalizeNewsMixcutDuration($duration);
    }

    /**
     * 素材混剪(3)需闪剪音色；未配置则降级为新闻体(4)
     */
    protected static function resolveTaskTypeByVoice(int $taskType, int $personaId, int $userId): int
    {
        if ($taskType === 1) {
            $avatar = AiPersonaDigitalAvatar::availableQuery()
                ->where('ad.persona_id', $personaId)
                ->where('ad.user_id', $userId)
                ->findOrEmpty();
            if ($avatar->isEmpty()) {
                $taskType = 3;
            }
        }
        if ($taskType === 3) {
            $voice = AiPersonaDigitalVoice::availableQuery()
                ->where('ad.persona_id', $personaId)
                ->where('ad.user_id', $userId)
                ->whereIn('ad.provider', AiPersonaDigitalVoice::synthesisProviders())
                ->findOrEmpty();
            if ($voice->isEmpty()) {
                return 4;
            }
        }
        return $taskType;
    }

    /**
     * 自动合成数字人口播时从人设可用形象中随机选取。
     * 按 third_avatar_id 去重，避免 shanjian_anchor 一对多 JOIN 导致重复项偏置。
     */
    protected static function selectPersonaDigitalAvatarForAutoTask(int $personaId, int $userId): array
    {
        $avatars = AiPersonaDigitalAvatar::availableQuery()
            ->field('ad.*')
            ->where('ad.persona_id', $personaId)
            ->where('ad.user_id', $userId)
            ->order(['ad.sort' => 'desc', 'ad.id' => 'asc'])
            ->select()
            ->toArray();

        $unique = [];
        foreach ($avatars as $avatar) {
            $avatarId = (string)($avatar['third_avatar_id'] ?? '');
            if ($avatarId === '' || isset($unique[$avatarId])) {
                continue;
            }
            $unique[$avatarId] = $avatar;
        }
        $avatars = array_values($unique);

        if (empty($avatars)) {
            return [];
        }

        return $avatars[array_rand($avatars)];
    }

    /**
     * MiniMax 无文案时降级到非 MiniMax 音色：
     * 1) 数字人口播优先回落到所选形象的闪剪原音
     * 2) 再回落到人设可用非 MiniMax 音色列表
     */
    protected static function resolveNonMinimaxFallbackVoiceId(
        int $personaId,
        int $userId,
        int $taskType,
        array $selectedAvatar,
        string $currentVoiceId
    ): string {
        if ($taskType === 1) {
            $dhId = (int)($selectedAvatar['dh_id'] ?? 0);
            if ($dhId > 0) {
                $shanjian = ShanjianAnchor::where('dh_id', $dhId)
                    ->where('user_id', $userId)
                    ->where('status', 6)
                    ->whereNull('delete_time')
                    ->findOrEmpty();
                $originVoiceId = trim((string)($shanjian['voice_id'] ?? ''));
                if ($originVoiceId !== ''
                    && $originVoiceId !== $currentVoiceId
                    && !ShanjianVideoSettingLogic::isMinimaxVoiceId($originVoiceId, $userId)
                ) {
                    return $originVoiceId;
                }
            }
        }

        return self::selectPersonaDigitalVoiceForAutoTask($personaId, $userId, $taskType, true);
    }

    /**
     * 自动合成非数字人口播时按闪剪音色列表轮换，避免始终使用第一条音色。
     * @param bool $excludeMinimax 为 true 时排除 MiniMax(model_version 10/11)
     */
    protected static function selectPersonaDigitalVoiceForAutoTask(int $personaId, int $userId, int $taskType, bool $excludeMinimax = false): string
    {
        $query = AiPersonaDigitalVoice::availableQuery()
            ->where('ad.persona_id', $personaId)
            ->where('ad.user_id', $userId)
            ->whereIn('ad.provider', AiPersonaDigitalVoice::synthesisProviders())
            ->order(['ad.sort' => 'desc', 'ad.id' => 'asc']);
        if ($excludeMinimax) {
            // availableQuery 已 leftJoin human_voice hv；兼容历史 provider=shanjian 的 MiniMax 记录
            $query->whereRaw('(hv.model_version IS NULL OR hv.model_version NOT IN (10, 11))')
                ->where('ad.provider', '<>', AiPersonaDigitalVoice::PROVIDER_MINIMAX);
        }
        $voices = $query->column('ad.third_voice_id');
        $voices = array_values(array_filter(array_map('strval', $voices), static function ($voiceId) {
            return $voiceId !== '';
        }));

        if (empty($voices)) {
            return '';
        }

        $index = self::getNextAutoResourceIndex($userId, $personaId, $taskType, 'voice_id', $voices);

        return $voices[$index] ?? $voices[0];
    }

    /**
     * 根据最近一次已建自动任务使用的资源，取资源列表中的下一条。
     */
    private static function getNextAutoResourceIndex(int $userId, int $personaId, int $taskType, string $resourceField, array $resourceIds): int
    {
        $resourceIds = array_values(array_filter($resourceIds, static function ($resourceId) {
            return $resourceId !== '';
        }));
        $total = count($resourceIds);
        if ($total === 0) {
            return 0;
        }

        $lastResourceId = ShanjianVideoTask::where('user_id', $userId)
            ->where('persona_id', $personaId)
            ->where('auto_type', 1)
            ->where('shanjian_type', $taskType)
            ->where($resourceField, '<>', '')
            ->order('id', 'desc')
            ->value($resourceField);

        if ($lastResourceId !== null && $lastResourceId !== '') {
            $lastIndex = array_search((string)$lastResourceId, $resourceIds, true);
            if ($lastIndex !== false) {
                return ($lastIndex + 1) % $total;
            }
        }

        $usedCount = ShanjianVideoTask::where('user_id', $userId)
            ->where('persona_id', $personaId)
            ->where('auto_type', 1)
            ->where('shanjian_type', $taskType)
            ->where($resourceField, '<>', '')
            ->count();

        return ((int)$usedCount) % $total;
    }

    protected static function getMaterialsForImitation($device, int $materialUseMode = 1)
    {
        $query = MaterialModel::where('persona_id', $device->persona_id)
        ->where('use_status', 1)
        ->where('is_wechat', 0)
        ->where('publish_mode', 1)
        ->whereIn('material_type', [MaterialModel::MATERIAL_TYPE_VIDEO, MaterialModel::MATERIAL_TYPE_IMAGE]);
        // 两种模式各取各的库：原图只取原片，自动适配只取转码/切片素材。
        // 与小程序素材列表的查询口径一致，避免"列表看不到的素材被合成用掉"。
        if ($materialUseMode === ShanjianVideoSettingLogic::MATERIAL_USE_MODE_ORIGINAL) {
            $userId = (int)($device->user_id ?? 0);
            $query->where('keep_original', MaterialModel::KEEP_ORIGINAL_YES);
            if ($userId > 0) {
                $query->where('user_id', $userId);
            }
        } else {
            $query->where('keep_original', MaterialModel::KEEP_ORIGINAL_NO);
        }
        $all = $query->select()->toArray();
        $res = ['videos' => [], 'images' => []];
        foreach ($all as $item) {
            if ((int)$item['material_type'] === MaterialModel::MATERIAL_TYPE_VIDEO) {
                $res['videos'][] = $item;
            } elseif ((int)$item['material_type'] === MaterialModel::MATERIAL_TYPE_IMAGE) {
                $res['images'][] = $item;
            }
        }
        return SquareAssetService::appendLibraryMaterials(
            $res,
            (int)($device->user_id ?? 0),
            (int)($device->persona_id ?? 0)
        );
    }

    /**
     * 系统音乐库：静态池随机
     */
    public static function resolveSystemMusicUrl(): string
    {
        return \app\common\service\SystemMusicService::randomUrl();
    }

    /**
     * 按合成配置选择背景音乐 URL（等价「数字人口播」类型的顶层回落值）。
     * music_source: 1系统 2人设(空则系统兜底) 3不使用
     *
     * 音乐库不分素材模式：两种模式取同一批音乐；取不到时按系统音乐兜底，
     * 不会因为音乐库为空就让成片没有背景音。
     */
    public static function resolveMusicUrlByConfig($config, int $personaId): string
    {
        $music = AiPersonaSynthesisConfig::resolveTypeMusic(
            $config,
            AiPersonaSynthesisConfig::GENERATION_TYPE_DIGITAL_HUMAN
        );
        return self::resolveMusicUrlByTypeMusic($music, $personaId);
    }

    /**
     * 按生成类型取背景音乐与音量。
     * 两种运行模式共用：手机模式与无手机模式都按该类型的来源/分组/指定曲目/音量出片。
     *
     * @param int $copywritingMusicGroupId 文案行绑定的公共音乐分组，0=未绑定
     * @return array{url:string, volume:float}
     */
    public static function resolveMusicForTask($config, int $personaId, int $taskType, int $copywritingMusicGroupId = 0): array
    {
        $music = AiPersonaSynthesisConfig::resolveTypeMusic($config, (int)$taskType);
        $music['group_id'] = self::resolveEffectiveMusicGroupId($music, $copywritingMusicGroupId);
        return [
            'url' => self::resolveMusicUrlByTypeMusic($music, $personaId),
            'volume' => (float)($music['volume'] ?? AiPersonaSynthesisConfig::MUSIC_VOLUME_DEFAULT),
        ];
    }

    /**
     * 生效的音乐分组：人设类型配置选过分组时以人设为准，没选才用文案行绑定的分组。
     * 背景音乐来源不是系统音乐库（人设音乐库 / 不使用）时，文案绑定分组不生效。
     */
    public static function resolveEffectiveMusicGroupId(array $music, int $copywritingGroupId = 0): int
    {
        $source = AiPersonaSynthesisConfig::normalizeMusicSource(
            $music['source'] ?? AiPersonaSynthesisConfig::MUSIC_SOURCE_SYSTEM
        );
        $group = max(0, (int)($music['group_id'] ?? 0));
        if ($source !== AiPersonaSynthesisConfig::MUSIC_SOURCE_SYSTEM) {
            return $group;
        }
        return $group > 0 ? $group : max(0, $copywritingGroupId);
    }

    /**
     * 单一类型音乐配置 → 播放地址。
     *
     * @param array{source:int, group_id:int, pinned_id:string, volume:float} $music
     */
    private static function resolveMusicUrlByTypeMusic(array $music, int $personaId): string
    {
        $source = AiPersonaSynthesisConfig::normalizeMusicSource($music['source'] ?? AiPersonaSynthesisConfig::MUSIC_SOURCE_SYSTEM);
        if ($source === AiPersonaSynthesisConfig::MUSIC_SOURCE_NONE) {
            return '';
        }
        if ($source === AiPersonaSynthesisConfig::MUSIC_SOURCE_PERSONA && $personaId > 0) {
            // 仅排除已知超过闪剪 300s 上限的音乐；NULL/0（未知时长）仍放行，等时长补全后自然收敛
            $query = MaterialModel::where('persona_id', $personaId)
                ->where('use_status', MaterialModel::USE_STATUS_ENABLED)
                ->where('material_type', MaterialModel::MATERIAL_TYPE_MUSIC)
                ->where('file_url', '<>', '')
                ->where(function ($q) {
                    $q->whereNull('duration')->whereOr('duration', '<=', MaterialModel::MUSIC_MAX_DURATION);
                });
            // 音乐库不按素材模式分库：keep_original 对音乐只表示「已校验格式、合成时不必重编码」，
            // 是单个文件的属性，不该拿来切成两个互不相通的库。
            // 原先按模式过滤会让用户在另一模式下传的音乐整批消失，成片直接没有背景音
            $urls = $query->column('file_url');
            if (!empty($urls)) {
                $picked = (string)$urls[array_rand($urls)];
                if ($picked !== '') {
                    return FileService::getFileUrl($picked);
                }
            }
            // 人设音乐库一首都取不到时退回系统音乐。
            // 原图模式原先在这里返回空串（成片无声），但音乐是独立音轨，
            // 不涉及画面的「不压缩不适配」，为它整条静音得不偿失
        }
        // 指定曲目下架/越组后自动出片退回组内随机，不中断任务
        return \app\common\service\SystemMusicService::resolveInGroup(
            (string)($music['pinned_id'] ?? ''),
            (int)($music['group_id'] ?? 0),
            false
        );
    }

    /**
     * 「指定素材分组」：只保留属于所选分组的自有素材。
     * 广场素材没有本站素材分组概念，开启后一并剔除，避免绕过「只用指定分组」的约束。
     *
     * @param array<int, int> $groupIds
     */
    /**
     * 素材分组取值与背景音乐相同：类型已指定时以类型为准，没指定才用文案绑定。
     * 文案绑定只在属于当前素材模式时生效。
     *
     * @param array<int, int> $typeGroupIds
     * @param array<int, int> $copyMaterialGroupIds 已经确认属于当前素材模式的文案绑定
     * @return array<int, int>
     */
    public static function preferCopyMaterialGroup(array $typeGroupIds, array $copyMaterialGroupIds): array
    {
        if ($typeGroupIds !== []) {
            return array_values($typeGroupIds);
        }
        $ids = [];
        foreach ($copyMaterialGroupIds as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        return array_values($ids);
    }

    protected static function filterGroupedMaterialsByMaterialGroups(array $grouped, array $groupIds): array
    {
        $allowed = array_fill_keys(array_map('intval', $groupIds), true);
        foreach (['videos', 'images'] as $key) {
            $grouped[$key] = array_values(array_filter(
                $grouped[$key] ?? [],
                static function ($item) use ($allowed) {
                    if (!is_array($item) || ($item['source'] ?? '') === 'square') {
                        return false;
                    }
                    return isset($allowed[(int)($item['group_id'] ?? 0)]);
                }
            ));
        }
        return $grouped;
    }

    /**
     * 是否必须从素材库取素材（shanjian_type=3/4 或 visual_material_source=2/3）
     */
    protected static function requiresLibraryMaterials(array $videoTypes, int $visualMaterialSource): bool
    {
        foreach ($videoTypes as $type) {
            if (in_array((int)$type, [3, 4], true)) {
                return true;
            }
        }
        return in_array((int)$visualMaterialSource, [2, 3, 4], true);
    }

    /**
     * 校验素材库是否满足本次任务类型要求
     */
    protected static function assertGroupedMaterialsAvailable(array $groupedData, int $personaId, array $videoTypes, int $visualMaterialSource): void
    {
        if (!self::requiresLibraryMaterials($videoTypes, $visualMaterialSource)) {
            return;
        }
        if (!empty($groupedData['videos']) || !empty($groupedData['images'])) {
            return;
        }
        if ((int)$visualMaterialSource === AiPersonaSynthesisConfig::VISUAL_MATERIAL_SOURCE_SQUARE) {
            $config = AiPersonaSynthesisConfig::where('persona_id', $personaId)->findOrEmpty();
            $public = SquareAssetService::publicLibraryRows(
                (int)($config->user_id ?? 0),
                $personaId,
                SquareAssetService::normalizeGroupIds($config->square_group_ids ?? [])
            );
            if ($public !== []) {
                return;
            }
        }
        throw new \Exception('-绑定的人设' . AiPersona::formatLabel(null, $personaId) . '下没有可用的素材');
    }

    protected static function selectMaterialsForTaskType($videos, $images, $taskType, $deviceCode, int $personaId = 0)
    {
        $rules = [
            1 => ['v_min' => 2, 'v_max' => 3, 'i_min' => 2, 'i_max' => 3],
            3 => ['v_min' => 8, 'v_max' => 8, 'i_min' => 2, 'i_max' => 3],
            4 => ['v_min' => 5, 'v_max' => 5, 'i_min' => 2, 'i_max' => 3],
            2 => ['v_min' => 4, 'v_max' => 4, 'i_min' => 2, 'i_max' => 2],
        ];
        $rule = $rules[$taskType] ?? $rules[3];
        $vCount = rand($rule['v_min'], $rule['v_max']);
        $iCount = rand($rule['i_min'], $rule['i_max']);
        // 按使用次数升序取用：用得少的先选，避免部分素材反复用、部分一次不用
        $selectedVideos = MaterialUsageService::pickLeastUsed($videos, $vCount, $personaId);
        $selectedImages = MaterialUsageService::pickLeastUsed($images, $iCount, $personaId);

        $videoGap = $vCount - count($selectedVideos);
        $imageGap = $iCount - count($selectedImages);

        // 某一类素材不足时，用另一类已满足基础配额后的剩余素材补齐总数量。
        if ($videoGap > 0) {
            $remainingImages = LeastUsedPicker::exclude($images, $selectedImages);
            $selectedImages = array_merge(
                $selectedImages,
                MaterialUsageService::pickLeastUsed($remainingImages, $videoGap, $personaId)
            );
        }
        if ($imageGap > 0) {
            $remainingVideos = LeastUsedPicker::exclude($videos, $selectedVideos);
            $selectedVideos = array_merge(
                $selectedVideos,
                MaterialUsageService::pickLeastUsed($remainingVideos, $imageGap, $personaId)
            );
        }

        $selected = self::trimMaterialsByDuration(array_merge($selectedVideos, $selectedImages));
        foreach ($selected as $s) {
            if (isset($s['id'])) {
                Cache::store('material_redis')->inc('material_' . $s['id'] . '_device_' . $deviceCode);
            }
        }
        return $selected;
    }

    /**
     * 新闻体一镜到底选片：只取 1 条视频。
     *
     * 规则（与闪剪单素材硬限制对齐，>59s 的素材下发会被裁掉）：
     * - 只认 duration > 0 且 <= 59 的视频，图片/未知时长一律不参与；
     * - 跳过 $excludeIds 里的素材：一镜到底下每条视频只使用一次，用过的不再取；
     * - 优先在「时长 >= 目标时长」的候选里随机取一条；
     * - 都不够长时取最长的一条（同时长随机），成片时长按该素材实际时长；
     * - 没有候选返回空数组，由调用方决定判失败。
     *
     * @param array<int, array<string, mixed>> $videos
     * @param array<int, int|string> $excludeIds 已使用过的素材 ID（一镜到底下每条视频只使用一次）
     * @return array<string, mixed> 选中素材行，未命中返回 []
     */
    public static function pickSingleShotVideo(array $videos, int $targetDuration, array $excludeIds = []): array
    {
        $candidates = self::singleShotCandidates($videos, $excludeIds);
        if ($candidates === []) {
            return [];
        }

        $targetDuration = max(1, $targetDuration);
        $longEnough = array_values(array_filter(
            $candidates,
            static fn ($video) => (float)($video['duration'] ?? 0) >= $targetDuration
        ));
        if ($longEnough !== []) {
            return $longEnough[array_rand($longEnough)];
        }

        // 都不够设定时长：取最长的那条，成片按它的实际时长出
        usort($candidates, static fn ($a, $b) => (float)($b['duration'] ?? 0) <=> (float)($a['duration'] ?? 0));
        $longestDuration = (float)($candidates[0]['duration'] ?? 0);
        $longest = array_values(array_filter(
            $candidates,
            static fn ($video) => (float)($video['duration'] ?? 0) === $longestDuration
        ));

        return $longest[array_rand($longest)];
    }

    /**
     * 一镜到底可用视频候选：时长 >0 且 <=59 秒，并剔除已使用过的素材。
     *
     * @param array<int, array<string, mixed>> $videos
     * @param array<int, int|string> $excludeIds
     * @return array<int, array<string, mixed>>
     */
    public static function singleShotCandidates(array $videos, array $excludeIds = []): array
    {
        $exclude = [];
        foreach ($excludeIds as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $exclude[$id] = true;
            }
        }

        $candidates = [];
        foreach ($videos as $video) {
            if (!is_array($video)) {
                continue;
            }
            $duration = (float)($video['duration'] ?? 0);
            if ($duration <= 0 || $duration > 59) {
                continue;
            }
            $id = (int)($video['id'] ?? 0);
            if ($id > 0 && isset($exclude[$id])) {
                continue;
            }
            $candidates[] = $video;
        }

        return $candidates;
    }

    /**
     * 一镜到底「已用过」的素材 ID：同一人设下自动任务用过的视频不再取用。
     *
     * 口径与素材列表「已用N次」一致（只数自动任务 auto_type=1、只看 AI 生成场景），
     * 但额外把「生成中(0)」也算已用——同一批里前一条任务刚建单、还没回调成功，
     * 后一条任务不能再选同一条视频，否则一天的成片都是同一个素材。
     * 失败(2) 不计入，上游失败的素材允许重试。
     *
     * @return array<int, int>
     */
    public static function usedSingleShotMaterialIds(int $personaId): array
    {
        if ($personaId <= 0) {
            return [];
        }

        $ids = MaterialUseLog::alias('log')
            ->join('shanjian_video_task task', 'task.id = log.task_id')
            ->where('log.persona_id', $personaId)
            ->where('log.use_scene', MaterialUseLog::USE_SCENE_AI_GENERATE)
            ->whereIn('log.use_status', [MaterialUseLog::USE_STATUS_USING, MaterialUseLog::USE_STATUS_SUCCESS])
            ->where('task.auto_type', MaterialUseLogLists::AUTO_TASK)
            ->column('log.material_id');

        $ids = array_map('intval', $ids ?: []);
        $ids = array_values(array_unique(array_filter($ids)));

        return $ids;
    }

    /**
     * 应用「指定素材分组」：该类型只从所选分组取自有素材，广场素材与 AI 抓取素材都不参与。
     *
     * 云手机链路（createImitationVideoTask）原先自己写这段，有手机模式的社媒/朋友圈两条链路
     * 完全没接（开关勾了分组也照旧从全库+广场取），统一收口到这里。
     *
     * @return array{grouped: array{videos: array, images: array}, group_ids: array<int, int>, active: bool}
     *         active=true 表示本类型开了「指定素材分组」且选了分组
     */
    public static function applyTypeMaterialGroups(array $grouped, $config, int $taskType): array
    {
        $groupIds = AiPersonaSynthesisConfig::resolveTypeMaterialGroupIds($config, $taskType);
        $grouped = [
            'videos' => $grouped['videos'] ?? [],
            'images' => $grouped['images'] ?? [],
        ];
        if ($groupIds === []) {
            return ['grouped' => $grouped, 'group_ids' => [], 'active' => false];
        }

        return [
            'grouped' => self::filterGroupedMaterialsByMaterialGroups($grouped, $groupIds),
            'group_ids' => $groupIds,
            'active' => true,
        ];
    }

    /**
     * 一镜到底候选池：自有素材 + 广场上架视频，按文件地址去重。
     * 广场素材被「加入人设」后两边都会出现，不去重会让同一条视频在池子里占两份、被重复抽中。
     *
     * @param array<int, array<string, mixed>> $videos
     * @param array<int, array<string, mixed>> $squareVideos
     * @return array<int, array<string, mixed>>
     */
    public static function mergeSingleShotVideos(array $videos, array $squareVideos = []): array
    {
        $pool = [];
        $seen = [];
        foreach (array_merge($videos, $squareVideos) as $video) {
            if (!is_array($video)) {
                continue;
            }
            $url = MaterialModel::rawFileUrl($video);
            if ($url !== '' && isset($seen[$url])) {
                continue;
            }
            if ($url !== '') {
                $seen[$url] = true;
            }
            $pool[] = $video;
        }

        return $pool;
    }

    /**
     * 一镜到底选片结果：云手机（本类 createImitationVideoTask）与有手机模式
     * （device\DeviceLogic::createVideoSynthesisTasks）共用，选片规则只保留一份。
     *
     * 有手机模式的社媒旧链路原先直接按「新闻体 5 视频 + 2~3 图」取素材，
     * 开关打开也不会生效；改成调这里后两条链路的素材条数、选片规则、
     * 失败措辞与成片时长完全一致。
     *
     * @param array<int, array<string, mixed>> $videos 候选视频（自有素材，按来源可能已并入广场）
     * @return array{picked: array<string, mixed>, duration: int, total: int, available: int, used: int}
     *         duration：成片时长，素材比设定时长短时按素材实际时长（无可用素材为 0）
     */
    public static function resolveSingleShotNewsPick(array $videos, int $newsDuration, int $personaId): array
    {
        $usedIds = self::usedSingleShotMaterialIds($personaId);
        $available = self::singleShotCandidates($videos);
        $picked = self::pickSingleShotVideo($videos, $newsDuration, $usedIds);

        return [
            'picked' => $picked,
            'duration' => $picked === []
                ? 0
                : min(max(1, $newsDuration), max(1, (int)($picked['duration'] ?? $newsDuration))),
            'total' => count($videos),
            'available' => count($available),
            'used' => count($available) - count(self::singleShotCandidates($videos, $usedIds)),
        ];
    }

    /**
     * 一镜到底选不到素材时的失败提示：区分「压根没有合规视频」与「候选都被用过了」。
     *
     * @param int $available 合规候选条数（不含「已被使用过」的排除）；为 0 说明人设下压根没有可用视频
     */
    public static function singleShotFailureRemark(int $available): string
    {
        if ($available <= 0) {
            return '新闻体已开启一镜到底，但人设下没有可用视频素材（需 1 条 59 秒以内的视频），请补充视频或关闭一镜到底';
        }

        return sprintf(
            '新闻体已开启一镜到底，可用视频素材已用完（%d 条候选视频都已被自动任务使用过，一镜到底下每条视频只使用一次），请补充新的视频素材',
            $available
        );
    }

    /**
     * 素材库+广场：自有与广场对半取，不够再用另一边补。
     * 广场取上架分组，不要求客户先手动加入引用。
     */
    public static function selectMaterialsForLibraryAndSquare($localVideos, $localImages, $taskType, $deviceCode, $config): array
    {
        $rules = [
            1 => ['v_min' => 2, 'v_max' => 3, 'i_min' => 2, 'i_max' => 3],
            3 => ['v_min' => 8, 'v_max' => 8, 'i_min' => 2, 'i_max' => 3],
            4 => ['v_min' => 5, 'v_max' => 5, 'i_min' => 2, 'i_max' => 3],
            2 => ['v_min' => 4, 'v_max' => 4, 'i_min' => 2, 'i_max' => 2],
        ];
        $rule = $rules[$taskType] ?? $rules[3];
        $needV = rand($rule['v_min'], $rule['v_max']);
        $needI = rand($rule['i_min'], $rule['i_max']);
        $personaId = (int)($config->persona_id ?? 0);
        // 自有素材按使用次数轮转，广场素材没有本体系的使用次数，仍随机取用
        $usageCounts = MaterialUsageService::countsForPersona(
            $personaId,
            MaterialUsageService::ownMaterialIds(array_merge(
                is_array($localVideos) ? $localVideos : [],
                is_array($localImages) ? $localImages : []
            ))
        );
        $selected = SquareAssetService::selectLibraryAndSquare(
            ['videos' => is_array($localVideos) ? $localVideos : [], 'images' => is_array($localImages) ? $localImages : []],
            (int)($config->user_id ?? 0),
            $personaId,
            SquareAssetService::normalizeGroupIds($config->square_group_ids ?? []),
            $needV,
            $needI,
            $usageCounts
        );
        $selected = self::trimMaterialsByDuration($selected);
        foreach ($selected as $s) {
            if (isset($s['id'])) {
                Cache::store('material_redis')->inc('material_' . $s['id'] . '_device_' . $deviceCode);
            }
        }
        return $selected;
    }

    /**
     * 按闪剪规则裁剪素材：委托统一门禁 ShanjianVideoSettingLogic::trimMaterialsByDuration
     */
    protected static function trimMaterialsByDuration(array $materials, float $maxTotal = 290, float $maxSingle = 59): array
    {
        return \app\api\logic\shanjian\ShanjianVideoSettingLogic::trimMaterialsByDuration($materials, $maxTotal, $maxSingle);
    }

    // private static function selectMaterialsForTaskTypeAndVisualMaterialSource($videos, $images, $taskType, $deviceCode, $visualMaterialSource) {
    //     $vCount = ($taskType == 3) ? 8 : 4; $iCount = 2;
    //     shuffle($videos); shuffle($images);
    //     $selected = array_merge(array_slice($videos, 0, $vCount), array_slice($images, 0, $iCount));
    //     foreach ($selected as $s) Cache::store('material_redis')->inc('material_' . $s['id'] . '_device_' . $deviceCode);
    //     return $selected;
    // }

    protected static function getShanjianTypeName(int $type): string
    {
        $typeNames = [1 => '数字人口播', 2 => '真人口播', 3 => '素材混剪', 4 => '新闻体'];
        return $typeNames[$type] ?? '未知类型';
    }

    /**
     * 优化后的素材选择逻辑
     * 涵盖：纯AI、AI+素材库、纯素材库三种模式
     * public：旧链路 device\DeviceLogic 也要走同一套判定，避免两边口径漂移
     */
    public static function selectMaterialsForTaskTypeAndVisualMaterialSource($localVideos, $localImages, $taskType, $deviceCode, $config, $rewrittenText)
    {
        // 1. 定义基础生成规则所需的数量
        $rules = [
            1 => ['avatar' => true, 'v_min' => 2, 'v_max' => 3, 'i_min' => 2, 'i_max' => 3], // 数字人口播混剪: 1形象 + 2~3视频 + 2~3图片
            3 => ['avatar' => false, 'v_min' => 8, 'v_max' => 8, 'i_min' => 2, 'i_max' => 3], // 素材混剪: 8视频 + 2~3图片
            4 => ['avatar' => false, 'v_min' => 5, 'v_max' => 5, 'i_min' => 2, 'i_max' => 3], // 新闻体: 5视频 + 2~3图片
            2 => ['avatar' => false, 'v_min' => 4, 'v_max' => 4, 'i_min' => 2, 'i_max' => 2], // 默认/真人口播
        ];
        $rule = $rules[$taskType] ?? $rules[3];
        $needV = rand($rule['v_min'], $rule['v_max']);
        $needI = rand($rule['i_min'], $rule['i_max']);

        $finalVideos = [];
        $finalImages = [];

       // 1. 初始化默认值（处理 case 3 和 else 的逻辑）
        $personaId = (int)($config->persona_id ?? 0);
        // 按使用次数升序取用：用得少的先选，避免部分素材反复用、部分一次不用
        $finalVideos = MaterialUsageService::pickLeastUsed($localVideos, $needV, $personaId);
        $finalImages = MaterialUsageService::pickLeastUsed($localImages, $needI, $personaId);

// 2. 仅在 taskType == 1 时根据不同模式调整素材来源
        if ($taskType == 1) {
            $sourceMode = $config->visual_material_source;

            if ($sourceMode == 1) {
                // 纯 AI 模式：直接覆盖初始化的本地素材
                // 抓取预算仅在总开关开启时下发，关闭时传空 opts 保持旧行为（无墙钟、无熔断）
                $aiOpts = self::aiMaterialOptsForNeed($needV, $needI);
                list($finalVideos, $finalImages) = self::getAiMaterials($rewrittenText, $needV, $needI, $config->user_id, $config->persona_id, $aiOpts);
            } 
            elseif ($sourceMode == 2) {
                // AI + 素材库模式：计算缺口并补充；预算按实际缺口计算，素材库已满足大部分时不放大等待
                $vGap = $needV - count($finalVideos);
                $iGap = $needI - count($finalImages);

                if ($vGap > 0 || $iGap > 0) {
                    $aiOpts = self::aiMaterialOptsForNeed(max(0, $vGap), max(0, $iGap));
                    list($aiV, $aiI) = self::getAiMaterials($rewrittenText, max(0, $vGap), max(0, $iGap), $config->user_id, $config->persona_id, $aiOpts);
                    $finalVideos = array_merge($finalVideos, $aiV);
                    $finalImages = array_merge($finalImages, $aiI);
                }
            }
        }


        // 2. 根据模式处理素材
       
        // 4. 格式化并记录缓存
        $selected = self::trimMaterialsByDuration(array_merge($finalVideos, $finalImages));
        foreach ($selected as $s) {
            if (isset($s['id'])) {
                Cache::store('material_redis')->inc('material_' . $s['id'] . '_device_' . $deviceCode);
            }
        }

        return $selected;
    }

    /**
     * 流程级 candidate_eval 事件：逐条候选记录序号、分数、决策与原因，供按 trace 重放判定链。
     * 闸门级通过/拒绝由 AiMaterialRelevanceService 自己记录，这里只覆盖流程级跳过/采用。
     */
    private static function logCandidateEval(
        string $type,
        string $keyword,
        int $candidateIndex,
        float $score,
        bool $accepted,
        string $reason,
        string $url,
        int $elapsedMs = 0
    ): void {
        AiMaterialRelevanceService::logCandidateEval('explosionVideoSynthesis', [
            'gate' => 'pipeline',
            'candidate_type' => $type === KeywordLedger::TYPE_VIDEO ? '视频' : '图片',
            'decision' => $accepted ? '采用' : '跳过',
            'reason' => $reason,
            'keyword' => mb_substr($keyword, 0, 50, 'UTF-8'),
            'candidate_index' => $candidateIndex,
            'score' => round($score, 2),
            'url' => mb_substr($url, 0, 180, 'UTF-8'),
            'elapsed_ms' => $elapsedMs,
        ]);
    }

    /**
     * 连续转存失败是否应熔断。max=0 表示不熔断（爆炸视频默认路径）。
     */
    public static function shouldOpenTranscodeCircuit(int $failStreak, int $maxTranscodeFail): bool
    {
        return $maxTranscodeFail > 0 && $failStreak >= $maxTranscodeFail;
    }

    /**
     * 超时或转存熔断后跳过行业兜底，避免锁过期二次认领。
     */
    public static function shouldSkipIndustryFallback(bool $timeoutTriggered, bool $transcodeCircuitOpen): bool
    {
        return $timeoutTriggered || $transcodeCircuitOpen;
    }

    public static function getAiMaterials($text, $vCount, $iCount, $userId, $personaId, array $opts = [])
    {
        $videos = [];
        $images = [];
        $now = time();
        $vCount = max(0, (int)$vCount);
        $iCount = max(0, (int)$iCount);
        $totalNeed = $vCount + $iCount;
        $paidVideoGrabs = 0;
        $paidImageGrabs = 0;
        $maxElapsedSecOpt = max(0, (int)($opts['max_elapsed_sec'] ?? 0));
        $keywordBudgetSec = max(0, (int)($opts['max_keyword_elapsed_sec'] ?? 0));
        $maxCandidatesPerKeyword = max(0, (int)($opts['max_candidates_per_keyword'] ?? 0));
        $maxTranscodeFail = max(0, (int)($opts['max_transcode_fail'] ?? 0));
        $maxTranscodeSec = max(0, (int)($opts['max_transcode_sec'] ?? 0));
        if ($maxTranscodeSec <= 0) {
            $maxTranscodeSec = self::TRANSCODE_VIDEO_SEC;
        }
        $imageOvertimeSec = max(0, (int)($opts['image_overtime_sec'] ?? self::IMAGE_OVERTIME_SEC));
        $videoTranscodeSec = self::transcodeTimeoutSec('video', $maxTranscodeSec);
        $imageTranscodeSec = self::transcodeTimeoutSec('image', $maxTranscodeSec);
        $useWallBudget = $maxElapsedSecOpt > 0;
        $transcodeCircuitOpen = false;
        $materialStore = self::resolveMaterialStore($opts);
        // 重试阻断词：上一轮被全候选拒绝的词不再回到 available（仅账本模式生效）
        $blockedKeywords = self::normalizeBlockedKeywords($opts['blocked_keywords'] ?? []);
        self::$lastFailedKeywords = ['video' => [], 'image' => []];
        // 热点日志只写给 sv_media 素材库链路；人设素材链路带抓取预算不等于热点链路
        $hotspotBudget = $materialStore === 'sv_media';
        $platform = (string)($opts['platform'] ?? '');
        // 日志贯通：同一次抓取的所有事件共用 trace_id；task_id 由调用方透传（热点/设备/爆炸），便于按任务回放
        $traceId = trim((string)($opts['trace_id'] ?? ''));
        if ($traceId === '') {
            $traceId = 'grab_' . date('YmdHis') . '_' . substr(bin2hex(random_bytes(4)), 0, 8);
        }
        self::$logContext = [
            'trace_id' => mb_substr($traceId, 0, 64, 'UTF-8'),
            'task_id' => mb_substr((string)($opts['task_id'] ?? ''), 0, 64, 'UTF-8'),
        ];
        // 原图模式的人设：抓来的素材只转存不重编码，入库前按原图硬规格逐条判定。
        // 热点库(sv_media)不归人设素材模式管，照旧转码。
        $isOriginalGrab = $materialStore === 'persona'
            && ShanjianVideoSettingLogic::resolvePersonaMaterialUseMode((int)$personaId)
                === ShanjianVideoSettingLogic::MATERIAL_USE_MODE_ORIGINAL;
        $existingRemoteUrlMap = self::loadExistingRemoteUrlMap($materialStore, $userId, $personaId);
        $currentBatchRemoteUrlMap = [];
        $startAt = microtime(true);
        $fetchStartAt = $startAt;
        $textPreview = mb_substr((string)$text, 0, 60);
        $wallExhaustedLogged = false;
        $logStage = function (string $stage, array $extra = []) use (&$videos, &$images, $startAt, &$fetchStartAt, $vCount, $iCount, $totalNeed, $userId, $personaId, $textPreview, $useWallBudget, $maxElapsedSecOpt, &$wallExhaustedLogged) {
            $payload = array_merge([
                'stage' => $stage,
                'user_id' => $userId,
                'persona_id' => $personaId,
                'need_video' => $vCount,
                'need_image' => $iCount,
                'need_total' => $totalNeed,
                'current_video' => count($videos),
                'current_image' => count($images),
                'elapsed_ms' => (int)((microtime(true) - $startAt) * 1000),
                'fetch_elapsed_ms' => (int)((microtime(true) - $fetchStartAt) * 1000),
                'memory_mb' => round(memory_get_usage(true) / 1024 / 1024, 2),
                'memory_peak_mb' => round(memory_get_peak_usage(true) / 1024 / 1024, 2),
                'text_preview' => $textPreview,
                'wall_budget' => $useWallBudget ? 1 : 0,
            ], $extra);
            self::emitLogEvent($stage, $payload);
            // 墙钟熔断事件只记一次：首条 timeout_guard 命中时同步落 wall_budget_exhausted，便于按 trace 回放
            if ($stage === 'timeout_guard' && !$wallExhaustedLogged && (int)($payload['wall_budget'] ?? 0) === 1) {
                $wallExhaustedLogged = true;
                self::emitLogEvent('wall_budget_exhausted', [
                    'timeout_stage' => $extra['timeout_stage'] ?? '',
                    'max_elapsed_sec' => $extra['max_elapsed_sec'] ?? $maxElapsedSecOpt,
                    'task_elapsed_sec' => $extra['task_elapsed_sec'] ?? 0,
                    'need_total' => $totalNeed,
                    'current_video' => count($videos),
                    'current_image' => count($images),
                ]);
            }
        };
        $maxElapsedSec = $useWallBudget ? $maxElapsedSecOpt : 100;
        $timeoutTriggered = false;
        // 默认：每次关键词提取/素材抓取前重置。热点抓取预算：抽词结束后单独起算。
        $taskStartAt = microtime(true);
        $elapsedFetch = static function () use ($useWallBudget, &$taskStartAt, &$fetchStartAt): float {
            if (isset(self::$testHooks['elapsedSec']) && is_numeric(self::$testHooks['elapsedSec'])) {
                return (float)self::$testHooks['elapsedSec'];
            }
            return $useWallBudget ? (microtime(true) - $fetchStartAt) : (microtime(true) - $taskStartAt);
        };
        $imagePhaseStartAt = microtime(true);
        $imagePhaseElapsed = static function () use (&$imagePhaseStartAt): float {
            if (isset(self::$testHooks['imagePhaseElapsedSec']) && is_numeric(self::$testHooks['imagePhaseElapsedSec'])) {
                return (float)self::$testHooks['imagePhaseElapsedSec'];
            }
            return microtime(true) - $imagePhaseStartAt;
        };
        $ensureNotTimeout = function (string $stage) use ($maxElapsedSec, $logStage, $useWallBudget, $elapsedFetch) {
            $elapsedSec = $elapsedFetch();
            if ($elapsedSec > $maxElapsedSec) {
                $logStage('timeout_guard', [
                    'timeout_stage' => $stage,
                    'task_elapsed_sec' => round($elapsedSec, 3),
                    'max_elapsed_sec' => $maxElapsedSec,
                    'wall_budget' => $useWallBudget ? 1 : 0,
                ]);
                return false;
            }
            return true;
        };
        $ensureKeywordNotTimeout = function (string $stage) use ($useWallBudget, $keywordBudgetSec, $startAt, $logStage, &$taskStartAt, $maxElapsedSec) {
            $elapsedSec = $useWallBudget && $keywordBudgetSec > 0
                ? (microtime(true) - $startAt)
                : (microtime(true) - $taskStartAt);
            $limit = $useWallBudget && $keywordBudgetSec > 0 ? $keywordBudgetSec : $maxElapsedSec;
            if ($elapsedSec > $limit) {
                $logStage('timeout_guard', [
                    'timeout_stage' => $stage,
                    'task_elapsed_sec' => round($elapsedSec, 3),
                    'max_elapsed_sec' => $limit,
                    'wall_budget' => $useWallBudget ? 1 : 0,
                    'keyword_budget' => 1,
                ]);
                return false;
            }
            return true;
        };

        if (!method_exists(UploadService::class, 'transcodeRemoteFileBySource')) {
            $logStage('check_upload_service_method_missing');
            throw new \RuntimeException('UploadService::transcodeRemoteFileBySource 方法不可用');
        }

        try {
            $logStage('start');
            $request['keywords'] = $text;

            // A. 提取关键词：循环直到关键词数量至少能覆盖总需求（或达到最大循环）
            $keywordList = [];
            $loopCount = 0;
            $maxLoops = 5;
            while (count($keywordList) < $totalNeed && $loopCount < $maxLoops) {
                $taskStartAt = microtime(true);
                if ($useWallBudget && !$ensureKeywordNotTimeout('extract_keywords_precheck')) {
                    $logStage('extract_keywords_timeout_skip', ['keyword_loop' => $loopCount + 1]);
                    break;
                }
                $keywords = self::requestUrl($request, self::EXTRACT_KEYWORDS, $userId);
                if (!$ensureKeywordNotTimeout('extract_keywords_loop')) {
                    $logStage('extract_keywords_timeout_skip', ['keyword_loop' => $loopCount + 1]);
                    if ($useWallBudget) {
                        break;
                    }
                    continue;
                }
                $newKeywords = $keywords['content'] ?? [];
                if (empty($newKeywords)) break;
                $keywordList = array_values(array_unique(array_merge($keywordList, $newKeywords)));
                $loopCount++;
            }
            $logStage('keywords_ready', [
                'keyword_count' => count($keywordList),
                'keyword_loop_count' => $loopCount,
            ]);
            $maxKeywordProcess = self::keywordProcessLimit($totalNeed);
            if (count($keywordList) > $maxKeywordProcess) {
                $keywordList = array_slice($keywordList, 0, $maxKeywordProcess);
                $logStage('keywords_trimmed', [
                    'trimmed_to' => count($keywordList),
                    'max_keyword_process' => $maxKeywordProcess,
                ]);
            }

            if (empty($keywordList)) {
                Log::channel('explosionVideoSynthesis')->write('grabMaterial关键词提取失败，文案：' . $text);
                $logStage('keywords_empty');
                self::rememberGrabStats(0, 0, $vCount, $iCount, 0, 0, 0);
                return [$videos, $images];
            }

            // Phase 2：长尾词 + 行业泛词打底 → 词级账本；开关关闭时 ledger=null 走旧逻辑
            $grabPool = self::buildAiKeywordPoolForTest($keywordList, self::queryPersonaIndustry($userId, $personaId), $totalNeed);
            $keywordLedger = $grabPool['ledger'];
            $keywordSupply = $grabPool['supply'];
            if ($keywordLedger !== null && ($blockedKeywords['video'] !== [] || $blockedKeywords['image'] !== [])) {
                $keywordLedger->loadBlocked($blockedKeywords);
                $logStage('blocked_keywords_loaded', [
                    'video_count' => count($blockedKeywords['video']),
                    'image_count' => count($blockedKeywords['image']),
                ]);
            }
            if ($keywordLedger !== null) {
                $logStage('keyword_pool_ready', [
                    'supply' => $keywordSupply,
                ]);
                if (!($keywordSupply['supply_ok'] ?? false)) {
                    $logStage('keywords_supply_insufficient', [
                        'need_total' => $keywordSupply['need_total'] ?? 0,
                        'total' => $keywordSupply['total'] ?? 0,
                        'longtail_count' => $keywordSupply['longtail_count'] ?? 0,
                        'generic_count' => $keywordSupply['generic_count'] ?? 0,
                        'generic_ratio_target' => $keywordSupply['generic_ratio_target'] ?? 0,
                        'industry' => $keywordSupply['industry'] ?? '',
                    ]);
                    Log::channel('explosionVideoSynthesis')->write('grabMaterial关键词供给不达标，如实失败不再发起素材搜索：' . json_encode($keywordSupply, JSON_UNESCAPED_UNICODE));
                    self::rememberGrabStats(0, 0, $vCount, $iCount, 0, 0, 0);
                    return [$videos, $images];
                }
            }
            if ($useWallBudget) {
                $fetchStartAt = microtime(true);
                $logStage('fetch_clock_reset', [
                    'max_elapsed_sec' => $maxElapsedSec,
                    'keyword_budget_sec' => $keywordBudgetSec,
                ]);
            }
            $videoUsedKeys = $imageUsedKeys = [];
            $videoFailStreak = 0;
            $imageFailStreak = 0;
            $stopVideoFetch = false;
            $noteTranscodeFail = function (string $type, string $keyword, string $reason) use (
                $hotspotBudget,
                $maxTranscodeFail,
                $logStage,
                &$videoFailStreak,
                &$imageFailStreak,
                &$transcodeCircuitOpen
            ): bool {
                if ($type === '视频') {
                    $videoFailStreak++;
                    $streak = $videoFailStreak;
                } else {
                    $imageFailStreak++;
                    $streak = $imageFailStreak;
                }
                $reasonClip = mb_substr($reason, 0, 180);
                if ($hotspotBudget) {
                    HotspotLog::write(sprintf(
                        '素材转存失败：类型=%s 关键词=%s 原因=%s',
                        $type,
                        $keyword,
                        $reasonClip
                    ));
                }
                if (!self::shouldOpenTranscodeCircuit($streak, $maxTranscodeFail)) {
                    return false;
                }
                $transcodeCircuitOpen = true;
                $logStage('transcode_fail_fast', [
                    'type' => $type === '视频' ? 'video' : 'image',
                    'fail_streak' => $streak,
                    'error' => $reasonClip,
                ]);
                if ($hotspotBudget) {
                    HotspotLog::write(sprintf(
                        '素材转存熔断：类型=%s 连续失败=%d 停止互补与兜底',
                        $type,
                        $streak
                    ));
                }
                return true;
            };
            // B. 尝试按原计划获取视频
            // 账本模式：pickKeyword 即付费搜索占位，一词一类型只搜一次；失败词自动换“未使用”词
            // 旧模式（开关关闭）：按 keywordList 原序游标推进，行为与 foreach 完全一致
            $keywordCursor = 0;
            $pickVideoKeyword = $keywordLedger !== null
                ? static fn() => $keywordLedger->pickKeyword(KeywordLedger::TYPE_VIDEO, 'video_fetch')
                : static function () use (&$keywordCursor, $keywordList) {
                    return $keywordCursor < count($keywordList) ? $keywordList[$keywordCursor++] : null;
                };
            while (true) {
                if ($timeoutTriggered || $transcodeCircuitOpen || $stopVideoFetch || !self::canStartPaidGrab(count($videos), $paidVideoGrabs, $vCount)) break;
                $fetchElapsed = $elapsedFetch();
                if (self::shouldSkipPaidGrabForBudget($useWallBudget, $timeoutTriggered, $fetchElapsed, $maxElapsedSec)) {
                    if ($fetchElapsed > $maxElapsedSec) {
                        $timeoutTriggered = true;
                        $logStage('timeout_guard', [
                            'timeout_stage' => 'video_fetch_precheck',
                            'task_elapsed_sec' => round($fetchElapsed, 3),
                            'max_elapsed_sec' => $maxElapsedSec,
                        ]);
                    } else {
                        $logStage('video_fetch_budget_skip', [
                            'keyword' => $keywordCursor > 0 ? $keywordList[$keywordCursor - 1] : '',
                            'remaining_sec' => round($maxElapsedSec - $fetchElapsed, 3),
                        ]);
                    }
                    $stopVideoFetch = true;
                    break;
                }
                if (self::shouldStopVideoForImageReserve(
                    $useWallBudget,
                    count($videos),
                    $vCount,
                    count($images),
                    $iCount,
                    $fetchElapsed,
                    $maxElapsedSec
                )) {
                    $logStage('video_fetch_reserve_images', [
                        'remaining_sec' => round($maxElapsedSec - $fetchElapsed, 3),
                    ]);
                    $stopVideoFetch = true;
                    break;
                }
                // 取词即付费搜索占位，必须放在所有中断检查之后，避免超时/熔断/满额时空耗词
                $key = $pickVideoKeyword();
                if ($key === null) break;
                $taskStartAt = microtime(true);
                $materialtaskid = generate_unique_task_id();
                $vRejectBreakdown = [];
                $logStage('video_fetch_request_start', ['keyword' => $key]);
                $vRes = self::requestUrl(['searchTerm' => $key, 'orientation' => 'portrait'], self::GRAB_VIDEO, $userId,$materialtaskid);
                if (!$useWallBudget && !$ensureNotTimeout('video_fetch_loop')) {
                    $timeoutTriggered = true;
                    $logStage('video_fetch_keyword_timeout_skip', ['keyword' => $key]);
                    self::refundGrabTokens($materialtaskid, 'video', $userId, '视频抓取超时退费');
                    continue;
                }
                $logStage('video_fetch_request_end', [
                    'keyword' => $key,
                    'result_count' => is_array($vRes) ? count($vRes) : 0,
                ]);
                if (!empty($vRes)) {
                    $videoAdded = false;
                    $triedCandidates = 0;
                    // 账本模式：候选按 relevance 分降序再逐条判定，把最贴词的候选放前面，减少无效转码消耗
                    if ($keywordLedger !== null) {
                        usort($vRes, static function ($a, $b) use ($key) {
                            return AiMaterialRelevanceService::candidateScore($b, $key, 'video')
                                <=> AiMaterialRelevanceService::candidateScore($a, $key, 'video');
                        });
                    }
                    $candidateIndex = 0;
                    $candidateLink = '';
                    $candidateScoreVal = 0.0;
                    $candidateStartedAt = microtime(true);
                    $noteVideoReject = function (string $reason) use (
                        &$vRejectBreakdown,
                        $keywordLedger,
                        $key,
                        &$candidateIndex,
                        &$candidateLink,
                        &$candidateScoreVal,
                        &$candidateStartedAt
                    ): void {
                        $vRejectBreakdown[$reason] = ($vRejectBreakdown[$reason] ?? 0) + 1;
                        // 闸门拒绝由 AiMaterialRelevanceService 记 candidate_eval，这里只记流程级跳过，避免重复
                        if ($keywordLedger === null
                            || in_array($reason, [KeywordLedger::REJECT_TEXT_GATE, KeywordLedger::REJECT_VISUAL_GATE], true)) {
                            return;
                        }
                        self::logCandidateEval(
                            KeywordLedger::TYPE_VIDEO,
                            $key,
                            $candidateIndex,
                            $candidateScoreVal,
                            false,
                            KeywordLedger::REJECT_LABELS[$reason] ?? '候选不可用',
                            $candidateLink,
                            (int)((microtime(true) - $candidateStartedAt) * 1000)
                        );
                    };
                    foreach ($vRes as $item) {
                        $candidateIndex++;
                        $candidateLink = (string)($item['link'] ?? '');
                        $candidateScoreVal = $keywordLedger !== null
                            ? AiMaterialRelevanceService::candidateScore($item, $key, 'video')
                            : 0.0;
                        $candidateStartedAt = microtime(true);
                        if (count($videos) >= $vCount) break;
                        if ($maxCandidatesPerKeyword > 0 && $triedCandidates >= $maxCandidatesPerKeyword) {
                            break;
                        }
                        // 计入"已尝试候选"：闸门判定（含画面判图）与转存都算一次尝试，避免候选上限失效
                        $triedCandidates++;
                        // 墙钟：付费请求已发出，不因墙钟中断本笔转存
                        if (!$useWallBudget && !$ensureNotTimeout('video_transcode')) {
                            $timeoutTriggered = true;
                            $stopVideoFetch = true;
                            break;
                        }
                        
                        $remoteUrl = $item['link'] ?? '';
                        $fileUrl = $remoteUrl;
                        $thumbUrl = $item['image'] ?? '';
                        if (empty($remoteUrl)) {
                            $noteVideoReject(KeywordLedger::REJECT_EMPTY);
                            continue;
                        }
                        if (!FileService::isAllowedGrabMaterialUrl($remoteUrl, 'video')) {
                            $noteVideoReject(KeywordLedger::REJECT_INVALID_URL);
                            continue;
                        }
                        if (isset($existingRemoteUrlMap[$remoteUrl]) || isset($currentBatchRemoteUrlMap[$remoteUrl])) {
                            $noteVideoReject(KeywordLedger::REJECT_DUP_URL);
                            continue;
                        }
                        // 相关性闸门：标题与搜索词无文字交集的候选直接丢弃，避免跨行业素材混入
                        if (!AiMaterialRelevanceService::passes($item, $key, 'explosionVideoSynthesis', 'AI找视频素材')) {
                            $noteVideoReject(KeywordLedger::REJECT_TEXT_GATE);
                            continue;
                        }

                        // 画面闸门前置：先用远端封面判图，通过后再下载转存，画面全拒时不再产生整段转存成本
                        if (!AiMaterialRelevanceService::passesVisual($thumbUrl, $key, 'explosionVideoSynthesis', 'AI找视频素材画面校验')) {
                            $noteVideoReject(KeywordLedger::REJECT_VISUAL_GATE);
                            continue;
                        }

                        // 下载远程文件到本地，失败则跳过
                        if (!empty($fileUrl)) {
                            try {
                                $transcodeSize = 0;
                                $localFileUrl = self::transcodeRemoteFileBySourceSafe($fileUrl, 'video', $userId, $videoTranscodeSec, $transcodeSize, $isOriginalGrab);
                                if ($localFileUrl) {
                                    $fileUrl = $localFileUrl;
                                    $videoFailStreak = 0;
                                } else {
                                    if ($noteTranscodeFail('视频', $key, '转存结果为空')) {
                                        $stopVideoFetch = true;
                                        break;
                                    }
                                    $noteVideoReject(KeywordLedger::REJECT_TRANSCODE);
                                    continue;
                                }
                            } catch (\Throwable $e) {
                                Log::channel('explosionVideoSynthesis')->write("grabMaterial视频下载失败，关键词: {$key}，URL: {$fileUrl}，错误: " . $e->getMessage());
                                if ($noteTranscodeFail('视频', $key, $e->getMessage())) {
                                    $stopVideoFetch = true;
                                    break;
                                }
                                $noteVideoReject(KeywordLedger::REJECT_TRANSCODE);
                                continue;
                            }
                        }else{
                            $noteVideoReject(KeywordLedger::REJECT_INVALID_URL);
                            continue;
                        }
                        
                        // 热点墙钟：封面先保留远程 URL，补图时再按需转存；空封面仍收下视频
                        if (!$useWallBudget && !empty($thumbUrl)) {
                            try {
                                $localThumbUrl = self::transcodeRemoteFileBySourceSafe($thumbUrl, 'image', $userId, $imageTranscodeSec);
                                if ($localThumbUrl) {
                                    $thumbUrl = $localThumbUrl;
                                }
                            } catch (\Throwable $e) {
                                Log::channel('explosionVideoSynthesis')->write("grabMaterial缩略图下载失败，关键词: {$key}，URL: {$thumbUrl}，错误: " . $e->getMessage());
                            }
                        }

                        $videos[] = [
                            'id' => 0,
                            'material_type' => 1,
                            'remote_url' => $remoteUrl,
                            'file_url' => $fileUrl,
                            'thumbnail_url' => $thumbUrl,
                            'duration' => $item['duration'] ?? 10,
                            'width' => $item['width'] ?? 0,
                            'height' => $item['height'] ?? 0,
                            'material_name' => $key,
                            'size' => $transcodeSize,
                        ];
                        $currentBatchRemoteUrlMap[$remoteUrl] = true;
                        // 标记该关键词已使用，防止图片重复使用（可选）
                        $videoUsedKeys[] = $key;
                        $videoAdded = true;
                        $paidVideoGrabs++;
                        if ($keywordLedger !== null) {
                            self::logCandidateEval(
                                KeywordLedger::TYPE_VIDEO,
                                $key,
                                $candidateIndex,
                                $candidateScoreVal,
                                true,
                                '候选已转存入样片',
                                $candidateLink,
                                (int)((microtime(true) - $candidateStartedAt) * 1000)
                            );
                        }
                        break;
                    }
                    if (!$videoAdded) {
                        self::refundGrabTokens($materialtaskid, 'video', $userId, '视频抓取结果不可用退费');
                    }
                } else {
                    self::refundGrabTokens($materialtaskid, 'video', $userId, '视频抓取空结果退费');
                }
                // 词级终局：成功即占用记录，全候选被拒即失败标记（后续阶段不再复用该词）
                if ($keywordLedger !== null) {
                    if (!empty($vRes) && $videoAdded) {
                        $keywordLedger->markUsed($key, KeywordLedger::TYPE_VIDEO, 1);
                    } else {
                        $keywordLedger->markFailed(
                            $key,
                            KeywordLedger::TYPE_VIDEO,
                            empty($vRes) ? [KeywordLedger::REJECT_EMPTY => 1] : $vRejectBreakdown
                        );
                    }
                }
                // 墙钟：本笔付费素材处理完后再拦下一笔，已收下的不因墙钟退费
                if ($useWallBudget && !$ensureNotTimeout('video_paid_after')) {
                    $timeoutTriggered = true;
                    $stopVideoFetch = true;
                }
            }
            $logStage('video_fetch_done', [
                'video_used_keys_count' => count($videoUsedKeys),
            ]);

            // C. 尝试按原计划获取图片（视频超时后仍给加班时窗）
            // 账本模式：图片账本独立于视频账本，同一词对图片类型仍有一次机会（类型隔离）
            $imagePhaseStartAt = microtime(true);
            $stopImageFetch = false;
            $keywordImageCursor = 0;
            $pickImageKeyword = $keywordLedger !== null
                ? static fn() => $keywordLedger->pickKeyword(KeywordLedger::TYPE_IMAGE, 'image_fetch')
                : static function () use (&$keywordImageCursor, $keywordList) {
                    return $keywordImageCursor < count($keywordList) ? $keywordList[$keywordImageCursor++] : null;
                };
            while (true) {
                if ($transcodeCircuitOpen || $stopImageFetch || !self::canStartPaidGrab(count($images), $paidImageGrabs, $iCount)) {
                    break;
                }
                $imageElapsed = $imagePhaseElapsed();
                if ($timeoutTriggered && !self::shouldAllowPaidImageAfterVideoTimeout(true, $imageElapsed, $imageOvertimeSec)) {
                    $logStage('image_fetch_skipped_timeout', [
                        'image_phase_elapsed_sec' => round($imageElapsed, 3),
                        'image_overtime_sec' => $imageOvertimeSec,
                    ]);
                    break;
                }
                $fetchElapsed = $elapsedFetch();
                if (!$timeoutTriggered && self::shouldSkipPaidGrabForBudget($useWallBudget, false, $fetchElapsed, $maxElapsedSec)) {
                    if ($fetchElapsed > $maxElapsedSec) {
                        $timeoutTriggered = true;
                        $logStage('timeout_guard', [
                            'timeout_stage' => 'image_fetch_precheck',
                            'task_elapsed_sec' => round($fetchElapsed, 3),
                            'max_elapsed_sec' => $maxElapsedSec,
                        ]);
                        if (!self::shouldAllowPaidImageAfterVideoTimeout(true, $imagePhaseElapsed(), $imageOvertimeSec)) {
                            $logStage('image_fetch_skipped_timeout', [
                                'image_phase_elapsed_sec' => round($imagePhaseElapsed(), 3),
                                'image_overtime_sec' => $imageOvertimeSec,
                            ]);
                            $stopImageFetch = true;
                        }
                    } else {
                        $logStage('image_fetch_budget_skip', [
                            'keyword' => $keywordImageCursor > 0 ? $keywordList[$keywordImageCursor - 1] : '',
                            'remaining_sec' => round($maxElapsedSec - $fetchElapsed, 3),
                        ]);
                        $stopImageFetch = true;
                    }
                    break;
                }
                // 取词即付费搜索占位，必须放在所有中断检查之后
                $key = $pickImageKeyword();
                if ($key === null) break;
                $taskStartAt = microtime(true);
                $materialtaskid = generate_unique_task_id();
                $iRejectBreakdown = [];
                $candidateIndex = 0;
                $candidateLink = '';
                $candidateScoreVal = 0.0;
                $candidateStartedAt = microtime(true);
                $noteImageReject = function (string $reason) use (
                    &$iRejectBreakdown,
                    $keywordLedger,
                    $key,
                    &$candidateIndex,
                    &$candidateLink,
                    &$candidateScoreVal,
                    &$candidateStartedAt
                ): void {
                    $iRejectBreakdown[$reason] = ($iRejectBreakdown[$reason] ?? 0) + 1;
                    // 闸门拒绝由 AiMaterialRelevanceService 记 candidate_eval，这里只记流程级跳过，避免重复
                    if ($keywordLedger === null
                        || in_array($reason, [KeywordLedger::REJECT_TEXT_GATE, KeywordLedger::REJECT_VISUAL_GATE], true)) {
                        return;
                    }
                    self::logCandidateEval(
                        KeywordLedger::TYPE_IMAGE,
                        $key,
                        $candidateIndex,
                        $candidateScoreVal,
                        false,
                        KeywordLedger::REJECT_LABELS[$reason] ?? '候选不可用',
                        $candidateLink,
                        (int)((microtime(true) - $candidateStartedAt) * 1000)
                    );
                };
                $logStage('image_fetch_request_start', ['keyword' => $key]);
                $iRes = self::requestUrl(['searchTerm' => $key, 'orientation' => 'portrait'], self::GRAB_IMAGE, $userId,$materialtaskid);
                if (!$useWallBudget && !$ensureNotTimeout('image_fetch_loop')) {
                    $timeoutTriggered = true;
                    $logStage('image_fetch_keyword_timeout_skip', ['keyword' => $key]);
                    self::refundGrabTokens($materialtaskid, 'image', $userId, '图片抓取超时退费');
                    continue;
                }
                $logStage('image_fetch_request_end', [
                    'keyword' => $key,
                    'result_count' => is_array($iRes) ? count($iRes) : 0,
                ]);
                if (!empty($iRes)) {
                    $imageAdded = false;
                    $imageFailReason = '图片抓取结果不可用退费';
                    $triedCandidates = 0;
                    // 账本模式：候选按 relevance 分降序再逐条判定
                    if ($keywordLedger !== null) {
                        usort($iRes, static function ($a, $b) use ($key) {
                            return AiMaterialRelevanceService::candidateScore($b, $key, 'image')
                                <=> AiMaterialRelevanceService::candidateScore($a, $key, 'image');
                        });
                    }
                    foreach ($iRes as $item) {
                        $candidateIndex++;
                        $candidateLink = (string)($item['link'] ?? '');
                        $candidateScoreVal = $keywordLedger !== null
                            ? AiMaterialRelevanceService::candidateScore($item, $key, 'image')
                            : 0.0;
                        $candidateStartedAt = microtime(true);
                        if (count($images) >= $iCount) break;
                        if ($maxCandidatesPerKeyword > 0 && $triedCandidates >= $maxCandidatesPerKeyword) {
                            break;
                        }
                        // 计入"已尝试候选"：闸门判定（含画面判图）与转存都算一次尝试，避免候选上限失效
                        $triedCandidates++;
                        // 墙钟：付费请求已发出，不因墙钟中断本笔转存
                        if (!$useWallBudget && !$ensureNotTimeout('image_transcode')) {
                            $timeoutTriggered = true;
                            $stopImageFetch = true;
                            break;
                        }
                        
                        $remoteUrl = $item['link'] ?? '';
                        $fileUrl = $remoteUrl;
                        if (empty($remoteUrl)) {
                            $imageFailReason = '图片抓取远程文件为空退费';
                            $noteImageReject(KeywordLedger::REJECT_EMPTY);
                            continue;
                        }
                        if (!FileService::isAllowedGrabMaterialUrl($remoteUrl, 'image')) {
                            $imageFailReason = '图片抓取后缀不支持退费';
                            $noteImageReject(KeywordLedger::REJECT_INVALID_URL);
                            continue;
                        }
                        if (isset($existingRemoteUrlMap[$remoteUrl]) || isset($currentBatchRemoteUrlMap[$remoteUrl])) {
                            $imageFailReason = '图片抓取文件已存在退费';
                            $noteImageReject(KeywordLedger::REJECT_DUP_URL);
                            continue;
                        }
                        // 相关性闸门：标题与搜索词无文字交集的候选直接丢弃，避免跨行业素材混入
                        if (!AiMaterialRelevanceService::passes($item, $key, 'explosionVideoSynthesis', 'AI找图片素材')) {
                            $imageFailReason = '图片抓取候选与关键词无关退费';
                            $noteImageReject(KeywordLedger::REJECT_TEXT_GATE);
                            continue;
                        }

                        // 画面闸门前置：先用远端图片判图，通过后再下载转存，画面全拒时不再产生下载成本
                        if (!AiMaterialRelevanceService::passesVisual($remoteUrl, $key, 'explosionVideoSynthesis', 'AI找图片素材画面校验')) {
                            $imageFailReason = '图片画面与关键词无关退费';
                            $noteImageReject(KeywordLedger::REJECT_VISUAL_GATE);
                            continue;
                        }
                        
                        // 下载远程文件到本地，失败则跳过
                        if (!empty($fileUrl)) {
                            try {
                                $transcodeSize = 0;
                                $localFileUrl = self::transcodeRemoteFileBySourceSafe($fileUrl, 'image', $userId, $imageTranscodeSec, $transcodeSize, $isOriginalGrab);
                                if ($localFileUrl) {
                                    $fileUrl = $localFileUrl;
                                    $imageFailStreak = 0;
                                } else {
                                    $imageFailReason = '图片抓取下载失败退费';
                                    if ($noteTranscodeFail('图片', $key, '转存结果为空')) {
                                        $stopImageFetch = true;
                                        break;
                                    }
                                    $noteImageReject(KeywordLedger::REJECT_TRANSCODE);
                                    continue;
                                }
                            } catch (\Throwable $e) {
                                Log::channel('explosionVideoSynthesis')->write("grabMaterial图片下载失败，关键词: {$key}，URL: {$fileUrl}，错误: " . $e->getMessage());
                                $imageFailReason = '图片抓取下载失败退费';
                                if ($noteTranscodeFail('图片', $key, $e->getMessage())) {
                                    $stopImageFetch = true;
                                    break;
                                }
                                $noteImageReject(KeywordLedger::REJECT_TRANSCODE);
                                continue;
                            }
                        }else{
                            $imageFailReason = '图片抓取远程文件为空退费';
                            $noteImageReject(KeywordLedger::REJECT_EMPTY);
                            continue;
                        }

                        $images[] = [
                              'id' => 0,
                              'material_type' => 2,
                              'remote_url' => $remoteUrl,
                              'file_url' => $fileUrl,
                              'thumbnail_url' => $fileUrl,
                              'duration' => 0,
                              'width' => $item['width'] ?? 0,
                              'height' => $item['height'] ?? 0,
                              'material_name' => $key,
                              'size' => $transcodeSize,
                        ];
                        $currentBatchRemoteUrlMap[$remoteUrl] = true;
                        $imageUsedKeys[] = $key;
                        $imageAdded = true;
                        $paidImageGrabs++;
                        if ($keywordLedger !== null) {
                            self::logCandidateEval(
                                KeywordLedger::TYPE_IMAGE,
                                $key,
                                $candidateIndex,
                                $candidateScoreVal,
                                true,
                                '候选已转存入样片',
                                $candidateLink,
                                (int)((microtime(true) - $candidateStartedAt) * 1000)
                            );
                        }
                        break;
                    }
                    if (!$imageAdded) {
                        self::refundGrabTokens($materialtaskid, 'image', $userId, $imageFailReason);
                    }
                } else {
                    self::refundGrabTokens($materialtaskid, 'image', $userId, '图片抓取空结果退费');
                }
                // 词级终局：成功即占用记录，全候选被拒即失败标记（后续兜底阶段不再复用该词）
                if ($keywordLedger !== null) {
                    if (!empty($iRes) && $imageAdded) {
                        $keywordLedger->markUsed($key, KeywordLedger::TYPE_IMAGE, 1);
                    } else {
                        $keywordLedger->markFailed(
                            $key,
                            KeywordLedger::TYPE_IMAGE,
                            empty($iRes) ? [KeywordLedger::REJECT_EMPTY => 1] : $iRejectBreakdown
                        );
                    }
                }
                // 墙钟：本笔付费素材处理完后再拦下一笔；加班时窗未用尽则继续搜图
                if ($useWallBudget && !$ensureNotTimeout('image_paid_after')) {
                    $timeoutTriggered = true;
                    if (!self::shouldAllowPaidImageAfterVideoTimeout(true, $imagePhaseElapsed(), $imageOvertimeSec)) {
                        $stopImageFetch = true;
                    }
                }
            }
            $logStage('image_fetch_done', [
                'image_used_keys_count' => count($imageUsedKeys),
            ]);

            $appendMaterialBySearch = function (string $key, int $targetType, string $stageTag) use (
                $userId,
                &$videos,
                &$images,
                &$currentBatchRemoteUrlMap,
                $existingRemoteUrlMap,
                $logStage,
                $noteTranscodeFail,
                &$transcodeCircuitOpen,
                &$videoFailStreak,
                &$imageFailStreak,
                &$paidVideoGrabs,
                &$paidImageGrabs,
                $vCount,
                $iCount,
                $useWallBudget,
                $maxElapsedSec,
                $elapsedFetch,
                &$timeoutTriggered,
                $videoTranscodeSec,
                $imageTranscodeSec,
                $isOriginalGrab
            ) {
                if ($transcodeCircuitOpen) {
                    return false;
                }
                if ($targetType === 1 && !self::canStartPaidGrab(count($videos), $paidVideoGrabs, $vCount)) {
                    return false;
                }
                if ($targetType === 2 && !self::canStartPaidGrab(count($images), $paidImageGrabs, $iCount)) {
                    return false;
                }
                $fetchElapsed = $elapsedFetch();
                if (self::shouldSkipPaidGrabForBudget($useWallBudget, $timeoutTriggered, $fetchElapsed, $maxElapsedSec)) {
                    $logStage('fallback_paid_grab_skip', [
                        'stage_tag' => $stageTag,
                        'keyword' => $key,
                        'remaining_sec' => round($maxElapsedSec - $fetchElapsed, 3),
                    ]);
                    return false;
                }
                $scene = $targetType === 1 ? self::GRAB_VIDEO : self::GRAB_IMAGE;
                $typeLabel = $targetType === 1 ? '视频' : '图片';
                $materialtaskid = generate_unique_task_id();
                $res = self::requestUrl(['searchTerm' => $key, 'orientation' => 'portrait'], $scene, $userId,$materialtaskid);
                if (empty($res)) {
                    self::refundGrabTokens($materialtaskid, $targetType === 1 ? 'video' : 'image', $userId, $stageTag . '空结果退费');
                    return false;
                }
                $appended = false;
                $refundReason = $stageTag . '不可用结果退费';
                foreach ($res as $item) {
                    if ($transcodeCircuitOpen) {
                        break;
                    }
                    $remoteUrl = (string)($item['link'] ?? '');
                    $fileUrl = $remoteUrl;
                    $thumbUrl = (string)($item['image'] ?? '');
                    if ($remoteUrl === '') {
                        $refundReason = $stageTag . ($targetType === 2 ? '远程文件为空退费' : '不可用结果退费');
                        continue;
                    }
                    if (!FileService::isAllowedGrabMaterialUrl($remoteUrl, $targetType === 1 ? 'video' : 'image')) {
                        $refundReason = $stageTag . '后缀不支持退费';
                        continue;
                    }
                    if (isset($existingRemoteUrlMap[$remoteUrl]) || isset($currentBatchRemoteUrlMap[$remoteUrl])) {
                        $refundReason = $stageTag . ($targetType === 2 ? '文件已存在退费' : '不可用结果退费');
                        continue;
                    }
                    // 相关性闸门：兜底关键词为行业泛词，最易抓到近邻行业素材，入库前必须校验
                    if (!AiMaterialRelevanceService::passes($item, $key, 'explosionVideoSynthesis', $stageTag)) {
                        $refundReason = $stageTag . '候选与关键词无关退费';
                        continue;
                    }
                    $transcodeSize = 0;
                    try {
                        $localFileUrl = self::transcodeRemoteFileBySourceSafe(
                            $fileUrl,
                            $targetType === 1 ? 'video' : 'image',
                            $userId,
                            $targetType === 1 ? $videoTranscodeSec : $imageTranscodeSec,
                            $transcodeSize,
                            $isOriginalGrab
                        );
                        if (empty($localFileUrl)) {
                            $refundReason = $stageTag . ($targetType === 2 ? '下载失败退费' : '不可用结果退费');
                            if ($noteTranscodeFail($typeLabel, $key, '转存结果为空')) {
                                break;
                            }
                            continue;
                        }
                        if ($targetType === 1) {
                            $videoFailStreak = 0;
                        } else {
                            $imageFailStreak = 0;
                        }
                        $fileUrl = $localFileUrl;
                        if (!$useWallBudget && $thumbUrl !== '') {
                            $localThumbUrl = self::transcodeRemoteFileBySourceSafe($thumbUrl, 'image', $userId, $imageTranscodeSec);
                            if (!empty($localThumbUrl)) {
                                $thumbUrl = $localThumbUrl;
                            }
                        }
                    } catch (\Throwable $e) {
                        $logStage('material_append_error', [
                            'stage_tag' => $stageTag,
                            'target_type' => $targetType,
                            'keyword' => $key,
                            'error' => $e->getMessage(),
                        ]);
                        $refundReason = $stageTag . ($targetType === 2 ? '下载失败退费' : '不可用结果退费');
                        if ($noteTranscodeFail($typeLabel, $key, $e->getMessage())) {
                            break;
                        }
                        continue;
                    }

                    // 画面闸门：兜底泛词最易抓到不精准素材，入库前用视觉模型校验画面
                    if (!AiMaterialRelevanceService::passesVisual($targetType === 1 ? $thumbUrl : $fileUrl, $key, 'explosionVideoSynthesis', $stageTag . '画面校验')) {
                        $refundReason = $stageTag . '画面与关键词无关退费';
                        continue;
                    }

                    $itemPayload = [
                        'id' => 0,
                        'material_type' => $targetType,
                        'remote_url' => $remoteUrl,
                        'file_url' => $fileUrl,
                        'thumbnail_url' => $targetType === 1 ? ($thumbUrl ?: $fileUrl) : $fileUrl,
                        'duration' => $targetType === 1 ? ($item['duration'] ?? 10) : 0,
                        'width' => $item['width'] ?? 0,
                        'height' => $item['height'] ?? 0,
                        'material_name' => $key . '(' . $stageTag . ')',
                        'size' => $transcodeSize,
                    ];
                    if ($targetType === 1) {
                        $videos[] = $itemPayload;
                    } else {
                        $images[] = $itemPayload;
                    }
                    $currentBatchRemoteUrlMap[$remoteUrl] = true;
                    $appended = true;
                    if ($targetType === 1) {
                        $paidVideoGrabs++;
                    } else {
                        $paidImageGrabs++;
                    }
                    break;
                }
                if (!$appended) {
                    self::refundGrabTokens($materialtaskid, $targetType === 1 ? 'video' : 'image', $userId, $refundReason);
                }
                return $appended;
            };

            // 第三阶段：不再用视频封面补图片，缺口如实返回

            // 第四阶段：异常兜底（最多一次），使用 iw_ai_persona.industry 作为泛关键词来源
            $fallbackCount = 0;
            $isFallbackTriggered = false;
            $currentTotal = count($videos) + count($images);
            if ($currentTotal < $totalNeed && !self::shouldSkipIndustryFallback($timeoutTriggered, $transcodeCircuitOpen) && $fallbackCount < 1 && !$isFallbackTriggered) {
                $shortage = max(0, $vCount - count($videos)) + max(0, $iCount - count($images));
                $fallbackKeywordNeed = self::fallbackKeywordLimit($shortage);
                $industry = self::queryPersonaIndustry($userId, $personaId);

                if ($industry === '' && $keywordLedger === null) {
                    $logStage('fallback_skipped_industry_empty', [
                        'fallback_reason' => 'material_not_enough',
                        'shortage' => $shortage,
                        'fallback_count' => $fallbackCount,
                    ]);
                } else {
                    $isFallbackTriggered = true;
                    $fallbackCount++;
                    $fallbackKeywordList = [];
                    if ($keywordLedger === null) {
                        // 旧模式：行业词重抽取词源（账本模式下词源统一为账本内未使用词，省一次付费抽词）
                        $extractLoop = 0;
                        $maxExtractLoop = 3;
                        while (count($fallbackKeywordList) < $fallbackKeywordNeed && $extractLoop < $maxExtractLoop) {
                            $extractLoop++;
                            $taskStartAt = microtime(true);
                            $fetchElapsed = $elapsedFetch();
                            if (self::shouldSkipPaidGrabForBudget($useWallBudget, $timeoutTriggered, $fetchElapsed, $maxElapsedSec)) {
                                $logStage('fallback_extract_keywords_timeout_skip', ['extract_loop' => $extractLoop]);
                                break;
                            }
                            $fallbackRes = self::requestUrl(['keywords' => $industry], self::EXTRACT_KEYWORDS, $userId);
                            if (!$useWallBudget && !$ensureNotTimeout('fallback_extract_keywords_loop')) {
                                $timeoutTriggered = true;
                                $logStage('fallback_extract_keywords_timeout_skip', ['extract_loop' => $extractLoop]);
                                continue;
                            }
                            $fallbackPart = $fallbackRes['content'] ?? [];
                            if (empty($fallbackPart)) {
                                break;
                            }
                            $fallbackKeywordList = array_values(array_unique(array_merge($fallbackKeywordList, $fallbackPart)));
                        }
                        if (empty($fallbackKeywordList)) {
                            $fallbackKeywordList = preg_split('/[\s,，、]+/u', $industry, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                        }
                        if (count($fallbackKeywordList) > $fallbackKeywordNeed) {
                            $fallbackKeywordList = array_slice($fallbackKeywordList, 0, $fallbackKeywordNeed);
                        }
                    }

                    $logStage('fallback_triggered', [
                        'fallback_reason' => 'material_not_enough',
                        'industry' => $industry,
                        'shortage' => $shortage,
                        'fallback_keyword_need' => $fallbackKeywordNeed,
                        'fallback_keyword_count' => count($fallbackKeywordList),
                        'fallback_count' => $fallbackCount,
                    ]);

                    $fallbackCursor = 0;
                    while (true) {
                        if ($transcodeCircuitOpen || $timeoutTriggered) {
                            break;
                        }
                        if ($keywordLedger !== null) {
                            // 账本模式：缺口视频优先取视频类型的未使用词；视频缺口收满后取图片类型的未使用词
                            // 取词即付费搜索占位，置于中断检查之后
                            $fallbackPick = self::pickFallbackKeyword(
                                $keywordLedger,
                                count($videos),
                                $vCount,
                                count($images),
                                $iCount
                            );
                            if ($fallbackPick === null) {
                                break;
                            }
                            $fKey = $fallbackPick['word'];
                            $tryVideoFirst = $fallbackPick['type'] === KeywordLedger::TYPE_VIDEO;
                        } else {
                            if ($fallbackCursor >= count($fallbackKeywordList)) {
                                break;
                            }
                            $fKey = $fallbackKeywordList[$fallbackCursor++];
                            $tryVideoFirst = count($videos) < $vCount;
                        }
                        $taskStartAt = microtime(true);
                        $fetchElapsed = $elapsedFetch();
                        if (self::shouldSkipPaidGrabForBudget($useWallBudget, $timeoutTriggered, $fetchElapsed, $maxElapsedSec)) {
                            $logStage('fallback_fetch_timeout_skip', ['keyword' => $fKey]);
                            break;
                        }
                        if ($keywordLedger !== null ? $tryVideoFirst : (count($videos) < $vCount)) {
                            if ($appendMaterialBySearch($fKey, 1, '行业兜底视频')) {
                                $videoUsedKeys[] = $fKey;
                                if ($keywordLedger !== null) {
                                    $keywordLedger->markUsed($fKey, KeywordLedger::TYPE_VIDEO, 1);
                                }
                            } elseif ($keywordLedger !== null) {
                                $keywordLedger->markFailed($fKey, KeywordLedger::TYPE_VIDEO, []);
                            }
                        }
                        if (count($images) < $iCount) {
                            // 账本模式：本词此前只占位了视频类型时，须先附加占用图片类型（一词一类型一搜恒成立）
                            $imageReserveOk = true;
                            if ($keywordLedger !== null && $tryVideoFirst) {
                                $imageReserveOk = $keywordLedger->reserveType($fKey, KeywordLedger::TYPE_IMAGE);
                            }
                            if ($imageReserveOk) {
                                if ($appendMaterialBySearch($fKey, 2, '行业兜底图片')) {
                                    $imageUsedKeys[] = $fKey;
                                    if ($keywordLedger !== null) {
                                        $keywordLedger->markUsed($fKey, KeywordLedger::TYPE_IMAGE, 1);
                                    }
                                } elseif ($keywordLedger !== null) {
                                    $keywordLedger->markFailed($fKey, KeywordLedger::TYPE_IMAGE, []);
                                }
                            }
                        }
                        if (!$useWallBudget && !$ensureNotTimeout('fallback_fetch_loop')) {
                            $timeoutTriggered = true;
                            $logStage('fallback_fetch_timeout_skip', ['keyword' => $fKey]);
                            continue;
                        }
                        if (count($videos) >= $vCount && count($images) >= $iCount) {
                            break;
                        }
                    }

                    // 不再用视频封面补图
                }
            } elseif ($transcodeCircuitOpen && $currentTotal < $totalNeed) {
                $logStage('fallback_skipped_transcode_circuit', [
                    'fallback_reason' => 'transcode_fail_fast',
                    'current_total' => $currentTotal,
                ]);
            }

            $currentTotal = count($videos) + count($images);
            if ($currentTotal < $totalNeed && !$timeoutTriggered && !$transcodeCircuitOpen) {
                $msg = '视频总数数量' . count($videos) . '，图片总数数量' . count($images);
                $logStage('material_not_enough', [
                    'current_total' => $currentTotal,
                    'video_shortage' => max(0, $vCount - count($videos)),
                    'image_shortage' => max(0, $iCount - count($images)),
                    'message' => $msg,
                    'action' => 'log_only_continue',
                ]);
                Log::channel('explosionVideoSynthesis')->write('AI素材获取数量不够，已记录并放行：' . json_encode([
                    'user_id' => $userId,
                    'persona_id' => $personaId,
                    'need_video' => $vCount,
                    'need_image' => $iCount,
                    'current_video' => count($videos),
                    'current_image' => count($images),
                    'current_total' => $currentTotal,
                    'need_total' => $totalNeed,
                    'msg' => $msg,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
            if ($timeoutTriggered) {
                $logStage('timeout_skip_fetch', ['current_total' => $currentTotal]);
            }
            $logStage('fetch_complete', [
                'current_total' => $currentTotal,
                'transcode_circuit' => $transcodeCircuitOpen ? 1 : 0,
            ]);
            if ($transcodeCircuitOpen && $videos === [] && $images === []) {
                throw new \RuntimeException('素材转存失败，连续多次无法下载到本地');
            }
        } catch (\Throwable $e) {
            $wenan = mb_substr($text ?? '', 0, 100);
            $logStage('exception', ['error' => $e->getMessage()]);
            Log::channel('explosionVideoSynthesis')->write("grabMaterial文案[{$wenan}]获取失败：" . $e->getMessage());
            throw $e;
        }

        if ($timeoutTriggered && empty($videos) && empty($images)) {
            $fallback = self::loadTimeoutFallbackMaterial($materialStore, $userId, $personaId);
            if ($fallback !== null) {
                if ((int)$fallback['material_type'] === 1) {
                    $videos[] = $fallback;
                } else {
                    $images[] = $fallback;
                }
                $logStage('timeout_fallback_one_material', [
                    'fallback_material_id' => $fallback['id'],
                    'fallback_material_type' => $fallback['material_type'],
                    'fallback_material_name' => mb_substr((string)($fallback['material_name'] ?? ''), 0, 80, 'UTF-8'),
                ]);
            } else {
                $logStage('timeout_fallback_empty');
            }
        }

        $downgraded = [];
        if ($isOriginalGrab) {
            [$videos, $images, $downgraded] = self::splitGrabbedMaterialsByOriginalSpec($videos, $images);
            $logStage('original_spec_split', [
                'kept_video' => count($videos),
                'kept_image' => count($images),
                'downgraded' => count($downgraded),
            ]);
        }

        [$videos, $images] = self::adoptMaterialsToQuota($videos, $images, $vCount, $iCount);
        $coverImageCount = self::countCoverFillImages($images);
        $prePersistVideoCount = count($videos);
        $prePersistImageCount = count($images);
        $prePersistDowngradedCount = count($downgraded);
        $allMaterials = self::persistGrabbedMaterials(
            $materialStore,
            $userId,
            $personaId,
            array_merge($videos, $images, $downgraded),
            $now,
            $platform
        );
        // 扣费-入库对账日志：验证付费成功数、预入素材数、实际入库数三者一致，
        // 出现 paid != prePersist 或 prePersist != 实际入库数时需要排障
        $persistedVideoCount = 0;
        $persistedImageCount = 0;
        $missingIdVideo = 0;
        $missingIdImage = 0;
        foreach ($allMaterials as $m) {
            if (!is_array($m)) continue;
            $t = (int)($m['material_type'] ?? 0);
            if ($t === 1) {
                $persistedVideoCount++;
                if ((int)($m['id'] ?? 0) <= 0) $missingIdVideo++;
            } elseif ($t === 2) {
                $persistedImageCount++;
                if ((int)($m['id'] ?? 0) <= 0) $missingIdImage++;
            }
        }
        Log::channel('explosionVideoSynthesis')->info('素材抓取对账：' . json_encode([
            'persona_id' => $personaId,
            'user_id' => $userId,
            'paid_video' => $paidVideoGrabs,
            'paid_image' => $paidImageGrabs,
            'pre_persist_video' => $prePersistVideoCount,
            'pre_persist_image' => $prePersistImageCount,
            'pre_persist_downgraded' => $prePersistDowngradedCount,
            'persisted_video_total' => $persistedVideoCount,
            'persisted_image_total' => $persistedImageCount,
            'video_missing_id' => $missingIdVideo,
            'image_missing_id' => $missingIdImage,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        // 降级素材已入库留给自动适配模式，但不参与本次原图合成
        $videos = array_values(array_filter(
            $allMaterials,
            static fn($item) => (int)($item['material_type'] ?? 0) === 1 && empty($item['original_downgraded'])
        ));
        $images = array_values(array_filter(
            $allMaterials,
            static fn($item) => (int)($item['material_type'] ?? 0) === 2 && empty($item['original_downgraded'])
        ));
        // 结果摘要：一条事件还原本次抓取的产出/缺口/预算/账本状态，避免翻全量日志
        $keywordSnapshot = ($keywordLedger ?? null) instanceof KeywordLedger ? $keywordLedger->snapshot() : null;
        $ledgerCount = static function (?array $snap, string $bucket): int {
            if ($snap === null) {
                return 0;
            }
            $total = 0;
            foreach (['video', 'image'] as $type) {
                $total += isset($snap[$bucket][$type]) && is_array($snap[$bucket][$type])
                    ? count($snap[$bucket][$type])
                    : 0;
            }
            return $total;
        };
        $logStage('material_result_summary', [
            'kept_video' => count($videos),
            'kept_image' => count($images),
            'shortage_video' => max(0, $vCount - count($videos)),
            'shortage_image' => max(0, $iCount - count($images)),
            'paid_video' => $paidVideoGrabs,
            'paid_image' => $paidImageGrabs,
            'cover_image' => $coverImageCount,
            'timeout_triggered' => $timeoutTriggered ? 1 : 0,
            'ledger_available' => $ledgerCount($keywordSnapshot, 'available'),
            'ledger_used' => $ledgerCount($keywordSnapshot, 'used'),
            'ledger_failed' => $ledgerCount($keywordSnapshot, 'failed'),
        ]);
        $logStage('end', [
            'insert_count' => count($allMaterials),
            'paid_video' => $paidVideoGrabs,
            'paid_image' => $paidImageGrabs,
            'cover_image' => $coverImageCount,
        ]);
        self::captureFailedKeywords($keywordLedger ?? null);
        self::rememberGrabStats(
            $paidVideoGrabs,
            $paidImageGrabs,
            $vCount,
            $iCount,
            count($videos),
            count($images),
            $coverImageCount
        );

        return [$videos, $images];
    }

    public static function resolveMaterialStoreForTest(array $opts): string
    {
        return self::resolveMaterialStore($opts);
    }

    public static function loadExistingRemoteUrlMapForTest(string $store, int $userId, int $personaId): array
    {
        return self::loadExistingRemoteUrlMap($store, $userId, $personaId);
    }

    public static function persistGrabbedMaterialsForTest(
        string $store,
        int $userId,
        int $personaId,
        array $all,
        int $now,
        string $platform
    ): array {
        return self::persistGrabbedMaterials($store, $userId, $personaId, $all, $now, $platform);
    }

    public static function resolveFileSizeBytesForTest(string $fileUrl): int
    {
        return self::resolveFileSizeBytes($fileUrl);
    }

    public static function resolveHotspotMaterialSize(array $item): int
    {
        $size = (int)($item['size'] ?? $item['file_size'] ?? 0);
        if ($size > 0) {
            return $size;
        }
        $fileUrl = (string)($item['file_url'] ?? '');
        if ($fileUrl === '') {
            return 0;
        }
        return self::resolveFileSizeBytes($fileUrl);
    }

    public static function composeSvMaterialNameForTest(string $raw): string
    {
        return self::composeSvMaterialName($raw);
    }

    private static function resolveMaterialStore(array $opts): string
    {
        return (($opts['material_store'] ?? '') === 'sv_media') ? 'sv_media' : 'persona';
    }

    private static function loadExistingRemoteUrlMap(string $store, int $userId, int $personaId): array
    {
        if (array_key_exists('existingRemoteUrlMap', self::$testHooks)) {
            $hook = self::$testHooks['existingRemoteUrlMap'];
            if (is_callable($hook)) {
                $map = $hook($store, $userId, $personaId);
                return is_array($map) ? $map : [];
            }
            return is_array($hook) ? $hook : [];
        }
        if ($store === 'sv_media') {
            $existingRemoteUrlMap = [];
            foreach (SvMediaMaterial::listExistingRemoteUrls($userId, SvMediaMaterial::SOURCE_HOTSPOT) as $url) {
                $url = trim((string)$url);
                if ($url === '') {
                    continue;
                }
                $existingRemoteUrlMap[$url] = true;
            }
            return $existingRemoteUrlMap;
        }
        if ($store !== 'persona') {
            return [];
        }
        $existingRemoteUrls = Db::name('ai_persona_material')
            ->where('persona_id', $personaId)
            ->where('user_id', $userId)
            ->whereNull('delete_time')
            ->where('remote_url', '<>', '')
            ->column('remote_url');
        $existingRemoteUrlMap = [];
        foreach ($existingRemoteUrls as $url) {
            $existingRemoteUrlMap[(string)$url] = true;
        }
        return $existingRemoteUrlMap;
    }

    private static function loadTimeoutFallbackMaterial(string $store, int $userId, int $personaId): ?array
    {
        if ($store === 'sv_media') {
            // 只兜底视频/图片：sv_media 的 m_type 除 1图片/2视频外还可能混入其它类型，
            // toPersonaMaterialType 会把非视频一律折成图片，混进来会被当图片塞进成片。
            $row = Db::name('sv_media_material')
                ->where('user_id', $userId)
                ->where('source', SvMediaMaterial::SOURCE_HOTSPOT)
                ->whereIn('m_type', [SvMediaMaterial::TYPE_IMAGE, SvMediaMaterial::TYPE_VIDEO])
                ->whereNull('delete_time')
                ->orderRaw('rand()')
                ->find();
            if (empty($row)) {
                return null;
            }
            return [
                'id' => (int)$row['id'],
                'material_type' => SvMediaMaterial::toPersonaMaterialType((int)($row['m_type'] ?? 0)),
                'remote_url' => '',
                'file_url' => (string)($row['content'] ?? ''),
                'thumbnail_url' => (string)($row['pic'] ?? ''),
                'duration' => (int)($row['duration'] ?? 0),
                'width' => 0,
                'height' => 0,
                'material_name' => (string)($row['name'] ?? '兜底素材'),
                'material_store' => 'sv_media',
            ];
        }

        // 兜底素材同样各取各的库，否则原图任务会被塞进一条切片素材，下发时整单卡在规格门禁
        $fallbackKeepOriginal = ShanjianVideoSettingLogic::resolvePersonaMaterialUseMode($personaId)
            === ShanjianVideoSettingLogic::MATERIAL_USE_MODE_ORIGINAL
            ? MaterialModel::KEEP_ORIGINAL_YES
            : MaterialModel::KEEP_ORIGINAL_NO;
        $fallbackMaterial = Db::name('ai_persona_material')
            ->where('persona_id', $personaId)
            ->where('user_id', $userId)
            ->where('use_status', 1)
            ->where('is_wechat', 0)
            ->where('publish_mode', 1)
            ->where('keep_original', $fallbackKeepOriginal)
            // 人设库还可能有音乐(3)等非成片素材，兜底只取视频/图片
            ->whereIn('material_type', [MaterialModel::MATERIAL_TYPE_VIDEO, MaterialModel::MATERIAL_TYPE_IMAGE])
            ->whereNull('delete_time')
            ->orderRaw('rand()')
            ->find();
        if (empty($fallbackMaterial)) {
            return null;
        }
        return [
            'id' => (int)$fallbackMaterial['id'],
            'material_type' => (int)$fallbackMaterial['material_type'],
            'remote_url' => (string)($fallbackMaterial['remote_url'] ?? ''),
            'file_url' => (string)($fallbackMaterial['file_url'] ?? ''),
            'thumbnail_url' => (string)($fallbackMaterial['thumbnail_url'] ?? ''),
            'duration' => (int)($fallbackMaterial['duration'] ?? 0),
            'width' => (int)($fallbackMaterial['width'] ?? 0),
            'height' => (int)($fallbackMaterial['height'] ?? 0),
            'material_name' => (string)($fallbackMaterial['material_name'] ?? '兜底素材'),
            'material_store' => 'persona',
        ];
    }

    private static function resolveFileSizeBytes(string $fileUrl): int
    {
        $fileUrl = trim($fileUrl);
        if ($fileUrl === '') {
            return 0;
        }
        $uri = ltrim((string)FileService::setFileUrl($fileUrl), '/\\');
        $candidates = [];
        if (is_file($fileUrl)) {
            $candidates[] = $fileUrl;
        }
        if ($uri !== '') {
            $public = FileService::getFileUrl($uri, 'public_path');
            if ($public !== '' && !str_starts_with($public, 'http://') && !str_starts_with($public, 'https://')) {
                $candidates[] = $public;
            }
            $rel = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $uri);
            $candidates[] = rtrim(public_path(), '/\\') . DIRECTORY_SEPARATOR . $rel;
            if (function_exists('root_path')) {
                $candidates[] = rtrim(root_path(), '/\\') . DIRECTORY_SEPARATOR . $rel;
            }
        }
        foreach ($candidates as $path) {
            if ($path === '' || !is_file($path)) {
                continue;
            }
            $size = filesize($path);
            if ($size !== false && $size > 0) {
                return (int)$size;
            }
        }
        if ($uri !== '') {
            try {
                $file = File::where('uri', $uri)->whereNull('delete_time')->order('id', 'desc')->find();
                if ($file && isset($file['size']) && (int)$file['size'] > 0) {
                    return (int)$file['size'];
                }
            } catch (\Throwable $e) {
            }
        }
        return 0;
    }

    private static function composeSvMaterialName(string $raw): string
    {
        $prefix = VideoService::NAME_PREFIX;
        $raw = trim($raw);
        if ($raw !== '' && str_starts_with($raw, $prefix)) {
            return $raw;
        }
        return $prefix . $raw;
    }

    /**
     * 原图模式下把抓来的素材按原图硬规格分两堆。
     *
     * 合格的标 keep_original=1 参与本次合成；不合格的降级成自动适配素材照常入库——
     * 抓取已经扣过算力，留在库里人设切回自动适配还用得上，只是本次原图任务不碰它。
     * 顺带用探测到的真实时长/宽高回填素材字段：抓取接口返回的元数据经常缺失或是占位值
     * （duration 缺失时代码填的是 10 秒），拿它当判据会让超长素材蒙混进来，
     * 一路到下发才被 trimMaterialsByDuration 丢掉。
     *
     * @return array{0:array<int,array>,1:array<int,array>,2:array<int,array>} [合格视频, 合格图片, 降级素材]
     */
    private static function splitGrabbedMaterialsByOriginalSpec(array $videos, array $images): array
    {
        $keptVideos = [];
        $keptImages = [];
        $downgraded = [];

        foreach ([MaterialModel::MATERIAL_TYPE_VIDEO => $videos, MaterialModel::MATERIAL_TYPE_IMAGE => $images] as $materialType => $items) {
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                // 已有 id 的是从库里取的兜底素材，取的时候已经按模式筛过，不重复判定
                if ((int)($item['id'] ?? 0) > 0) {
                    if ($materialType === MaterialModel::MATERIAL_TYPE_VIDEO) {
                        $keptVideos[] = $item;
                    } else {
                        $keptImages[] = $item;
                    }
                    continue;
                }

                [$item, $reason] = self::judgeGrabbedOriginalMaterial($item, $materialType);
                if ($reason === '') {
                    $item['keep_original'] = MaterialModel::KEEP_ORIGINAL_YES;
                    $item['source_type'] = MaterialModel::SOURCE_TYPE_ORIGINAL;
                    if ($materialType === MaterialModel::MATERIAL_TYPE_VIDEO) {
                        $keptVideos[] = $item;
                    } else {
                        $keptImages[] = $item;
                    }
                    continue;
                }

                $item['keep_original'] = MaterialModel::KEEP_ORIGINAL_NO;
                $item['original_downgraded'] = true;
                $downgraded[] = $item;
                Log::channel('explosionVideoSynthesis')->write('原图模式抓取素材降级：' . json_encode([
                    'material_type' => $materialType,
                    'reason' => $reason,
                    'file_url' => mb_substr((string)($item['file_url'] ?? ''), 0, 180),
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
        }

        return [$keptVideos, $keptImages, $downgraded];
    }

    /**
     * 按原图硬规格判一条抓来的素材，同时把探测到的真实规格回填进去。
     *
     * @return array{0:array,1:string} [回填后的素材, 不合格原因(空串=合格)]
     */
    private static function judgeGrabbedOriginalMaterial(array $item, int $materialType): array
    {
        $fileUrl = trim((string)($item['file_url'] ?? ''));
        if ($fileUrl === '') {
            return [$item, '素材地址为空'];
        }

        if ($materialType === MaterialModel::MATERIAL_TYPE_VIDEO) {
            $probed = OriginalMaterialSpec::describeVideo($fileUrl);
            if ($probed === null) {
                return [$item, '无法识别视频规格'];
            }
            $item['duration'] = round((float)$probed['duration'], 2);
            $item['width'] = (int)$probed['width'];
            $item['height'] = (int)$probed['height'];
            $guard = OriginalMaterialSpec::assertVideoForIngest(array_merge($probed, ['url' => $fileUrl]));
            return [$item, $guard === true ? '' : (string)$guard];
        }

        $dims = OriginalMaterialSpec::probeImage($fileUrl);
        if (is_array($dims)) {
            $item['width'] = (int)$dims[0];
            $item['height'] = (int)$dims[1];
        }
        $guard = OriginalMaterialSpec::assertImage([
            'url' => $fileUrl,
            'width' => (int)($item['width'] ?? 0),
            'height' => (int)($item['height'] ?? 0),
        ]);
        return [$item, $guard === true ? '' : (string)$guard];
    }

    private static function persistGrabbedMaterials(
        string $store,
        int $userId,
        int $personaId,
        array $all,
        int $now,
        string $platform
    ): array {
        if (self::$testHooks !== []) {
            if (!isset(self::$testHooks['persistCalls']) || !is_array(self::$testHooks['persistCalls'])) {
                self::$testHooks['persistCalls'] = [];
            }
            self::$testHooks['persistCalls'][] = $all;
            if (array_key_exists('persist', self::$testHooks)) {
                $hook = self::$testHooks['persist'];
                if (is_callable($hook)) {
                    return $hook($store, $userId, $personaId, $all, $now, $platform);
                }
                $id = 1;
                foreach ($all as $i => $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    if ((int)($item['id'] ?? 0) <= 0) {
                        $all[$i]['id'] = $id++;
                    }
                    $all[$i]['material_store'] = $store;
                    if ($store === 'sv_media') {
                        $all[$i]['size'] = self::resolveHotspotMaterialSize($item);
                    }
                }
                return array_values($all);
            }
        }
        if ($all === []) {
            return [];
        }
        $insertData = [];
        $insertPositions = [];
        foreach ($all as $index => $item) {
            if (!is_array($item)) {
                continue;
            }
            $all[$index]['material_store'] = $store;
            if ((int)($item['id'] ?? 0) > 0) {
                continue;
            }
            if ($store === 'sv_media') {
                $fileUrl = (string)($item['file_url'] ?? '');
                $size = self::resolveHotspotMaterialSize($item);
                if ($size <= 0) {
                    $msg = '热点素材无法计算文件大小：' . mb_substr($fileUrl, 0, 180);
                    Log::channel('explosionVideoSynthesis')->write($msg);
                    HotspotLog::write($msg);
                }
                $row = SvMediaMaterial::buildHotspotRow(
                    $userId,
                    self::composeSvMaterialName((string)($item['material_name'] ?? '')),
                    $fileUrl,
                    (string)($item['thumbnail_url'] ?? ''),
                    SvMediaMaterial::fromPersonaMaterialType((int)($item['material_type'] ?? 0)),
                    SvMediaMaterial::mapHotspotPlatform($platform),
                    (int)($item['duration'] ?? 0),
                    $size,
                    (string)($item['remote_url'] ?? ''),
                    $now
                );
                if ($row === null) {
                    continue;
                }
                $existingId = SvMediaMaterial::findExistingId(
                    $userId,
                    SvMediaMaterial::SOURCE_HOTSPOT,
                    (string)$row['content']
                );
                if ($existingId > 0) {
                    $all[$index]['id'] = $existingId;
                    continue;
                }
                $insertPositions[] = $index;
                $insertData[] = $row;
                continue;
            }
            $insertPositions[] = $index;
            $insertData[] = [
                'persona_id' => $personaId,
                'user_id' => $userId,
                'material_name' => $item['material_name'] ?? '',
                'material_type' => $item['material_type'],
                'remote_url' => $item['remote_url'] ?? '',
                'is_wechat' => 0,
                'file_url' => $item['file_url'],
                'thumbnail_url' => $item['thumbnail_url'] ?? '',
                'duration' => $item['duration'] ?? 0,
                'width' => $item['width'] ?? 0,
                'height' => $item['height'] ?? 0,
                'use_status' => 1,
                'publish_mode' => 1,
                'grab_type' => 1,
                // 原图模式判定合格的才标原图，其余与改动前一致(0 / 空串)
                'keep_original' => (int)($item['keep_original'] ?? MaterialModel::KEEP_ORIGINAL_NO) === MaterialModel::KEEP_ORIGINAL_YES
                    ? MaterialModel::KEEP_ORIGINAL_YES
                    : MaterialModel::KEEP_ORIGINAL_NO,
                'source_type' => (string)($item['source_type'] ?? ''),
                'create_time' => $now,
                'update_time' => $now,
            ];
        }
        if ($insertData === []) {
            return array_values($all);
        }
        $expectedCount = count($insertData);
        $result = $store === 'sv_media'
            ? SvMediaMaterial::saveMaterialRows($insertData)
            : (new MaterialModel())->saveAll($insertData);
        $insertedCount = count($result);
        // 入库完整性校验：saveAll 在 MySQL 非严格模式下可能静默截断或丢失部分行，
        // 这里确保实际入库条数与预期一致，不一致时记录 error 日志供排障
        if ($insertedCount !== $expectedCount) {
            Log::channel('explosionVideoSynthesis')->warning('素材入库条数不匹配：' . json_encode([
                'store' => $store,
                'expected' => $expectedCount,
                'inserted' => $insertedCount,
                'persona_id' => $personaId,
                'user_id' => $userId,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        foreach ($result as $j => $model) {
            $pos = $insertPositions[$j] ?? null;
            if ($pos === null) {
                continue;
            }
            $all[$pos]['id'] = is_object($model) ? (int)($model->id ?? 0) : (int)($model['id'] ?? 0);
            $all[$pos]['material_store'] = $store;
        }
        // 补全 saveAll 未覆盖的 item 的 store 标记（inserted < expected 时）
        foreach ($insertPositions as $j => $pos) {
            if (!isset($all[$pos]['id']) || (int)($all[$pos]['id'] ?? 0) <= 0) {
                $all[$pos]['material_store'] = $store;
            }
        }
        return array_values($all);
    }


    private static function requestUrl(array $request, string $scene, int $userId, string $taskId='')
    {
        $startAt = microtime(true);
        $response = [];
        if (self::$testHooks !== []) {
            self::$testHooks['requestUrlCalls'][] = [
                'scene' => $scene,
                'request' => $request,
                'user_id' => $userId,
                'task_id' => $taskId,
            ];
            if (array_key_exists('requestUrl', self::$testHooks)) {
                $hook = self::$testHooks['requestUrl'];
                if ($hook instanceof \Throwable) {
                    throw $hook;
                }
                if (is_callable($hook)) {
                    return $hook($request, $scene, $userId, $taskId);
                }
                if (is_array($hook) && array_key_exists($scene, $hook)) {
                    $mapped = $hook[$scene];
                    return is_callable($mapped) ? $mapped($request, $userId, $taskId) : $mapped;
                }
            }
        }
        try {

            [$tokenScene, $tokenCode] = match ($scene) {
                self::EXTRACT_KEYWORDS => ['extract_keywords', AccountLogEnum::TOKENS_DEC_EXTRACT_KEYWORDS],
                self::GRAB_IMAGE => ['grab_image', AccountLogEnum::TOKENS_DEC_GRAB_IMAGE],   
                self::GRAB_VIDEO => ['grab_video', AccountLogEnum::TOKENS_DEC_GRAB_VIDEO],
                self::SHANJIAN_AI_COVER => ['shanjian_ai_cover', AccountLogEnum::TOKENS_DEC_SHANJIAN_AI_COVER],
            }; //计费
            $unit = TokenLogService::checkToken($userId, $tokenScene); // 添加辅助参数
            $request['task_id'] = $taskId;
            $request['user_id'] = $userId;
            $request['now'] = time();
            self::logThirdPartyExchange('第三方请求参数', $scene, $userId, $taskId, $request);
            switch ($scene) {
                case self::EXTRACT_KEYWORDS:
                     $response = \app\common\service\ToolsService::Coze()->extractKeywords($request);
                    break;
                case self::GRAB_IMAGE:
                    $response = \app\common\service\ToolsService::Grab()->image($request);
                    break;
                case self::GRAB_VIDEO:
                    $response = \app\common\service\ToolsService::Grab()->video($request);
                    break;
                case self::SHANJIAN_AI_COVER:
                    $response = \app\common\service\ToolsService::shanjian()->aiCover($request);
                    break;
                default:
            } //成功响应，需要扣费
            self::logThirdPartyExchange('第三方原始返回', $scene, $userId, $taskId, $response ?? []);
            if (isset($response['code']) && $response['code'] == 10000) {
                $points = $unit;
                if ($points > 0) {
                    $break = true;
                    $extra = [];
                    switch ($scene) {
                        case self::EXTRACT_KEYWORDS:
                            $break = false;
                            $extra = ['扣费项目' => '根据输入内容提取短视频热点搜索关键词', '算力单价' => $unit, '实际消耗算力' => $points];
                            break;
                        case self::GRAB_IMAGE:
                            $break = false;
                            $extra = ['扣费项目' =>'调用AI图片素材生成或匹配能力进行素材处理', '算力单价' => $unit, '实际消耗算力' => $points];
                            break;
                        case self::GRAB_VIDEO:  
                            $break = false;
                            $extra = ['扣费项目' =>'调用AI视频素材生成或匹配能力进行素材处理', '算力单价' => $unit, '实际消耗算力' => $points];
                            break;
                        case self::SHANJIAN_AI_COVER:
                            $break = false;
                            $extra = ['扣费项目' =>'使用调用AI自动生成视频封面图预扣费减少算力', '算力单价' => $unit, '实际消耗算力' => $points];
                            break;
                        default:
                    }
                    if ($break) {
                        return $response['data'] ?? [];
                    }

                    //token扣除
                    User::userTokensChange($userId, $points);
                    //记录日志
                    AccountLogLogic::recordUserTokensLog(true, $userId, $tokenCode, $points, $taskId, $extra);
                }
                Log::channel('explosionVideoSynthesis')->write('requestUrl监控:end ' . json_encode([
                    'scene' => $scene,
                    'user_id' => $userId,
                    'task_id' => $taskId,
                    'elapsed_ms' => (int)((microtime(true) - $startAt) * 1000),
                    'code' => $response['code'] ?? null,
                    'result_count' => is_array($response['data'] ?? null) ? count($response['data']) : 0,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                return $response['data'] ?? [];
            }
            Log::channel('explosionVideoSynthesis')->write('requestUrl监控:end_non10000 ' . json_encode([
                'scene' => $scene,
                'user_id' => $userId,
                'task_id' => $taskId,
                'elapsed_ms' => (int)((microtime(true) - $startAt) * 1000),
                'code' => $response['code'] ?? null,
                'message' => $response['message'] ?? '',
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            return $response;
        } catch (\Throwable $e) {
            $reason = self::upstreamErrorMessage($e);
            Log::channel('explosionVideoSynthesis')->write('requestUrl监控:exception ' . json_encode([
                'scene' => $scene,
                'user_id' => $userId,
                'task_id' => $taskId,
                'elapsed_ms' => (int)((microtime(true) - $startAt) * 1000),
                'error' => $reason,
                'exception' => $e::class,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            throw new \Exception($reason);
        }
    }

    /**
     * 中台请求失败时 ToolsService::send() 抛的是 HttpResponseException（common.php 的 message()），
     * 它只带一个 Response，getMessage() 恒为空串——直接往上抛等于把原因整个丢掉，
     * 调用方只能打印一句空错误，再往上就退化成笼统的「XX失败，请稍后重试」。
     * 真正的原因在响应体里，这里挖出来；实在拿不到才给一句能定位到环节的兜底。
     */
    private static function upstreamErrorMessage(\Throwable $e): string
    {
        $message = trim($e->getMessage());
        if ($message !== '') {
            return $message;
        }
        if ($e instanceof HttpResponseException) {
            $data = $e->getResponse()->getData();
            if (is_array($data)) {
                foreach (['msg', 'message', 'error'] as $key) {
                    $value = trim((string)($data[$key] ?? ''));
                    if ($value !== '') {
                        return $value;
                    }
                }
            }
        }
        return '中台接口无响应或返回异常';
    }

    private static function logThirdPartyExchange(string $label, string $scene, int $userId, string $taskId, mixed $payload): void
    {
        $safe = HotspotLog::safe($payload);
        $text = HotspotLog::clip($safe, 3000);
        $line = sprintf('%s：场景=%s 用户=%d 任务=%s %s', $label, $scene, $userId, $taskId, $text);
        Log::channel('explosionVideoSynthesis')->write($line);
        HotspotLog::write($line);
    }


    /**
     * 按人设合成配置解析视频封面（人设自动合成的三条建单链路共用）。
     *
     * 封面能不能真下发只看 thumb_status：ShanjianVideoTaskLogic::compositeVideoCron
     * 的每个下发分支都是 `trim($pic) != '' && thumb_status == 2` 才带
     * processRules.firstFrameCover。手动封面只写 pic、thumb_status 停在默认的
     * 4(原图)，等于配了封面永远不提交——曾经的漏洞就在这里。
     *
     * @param mixed  $config      人设合成配置（AiPersonaSynthesisConfig）
     * @param string $fallbackPic 未配封面时的兜底缩略图（形象封面/首个素材缩略图），仅列表展示用
     * @return array{pic:string,thumb_status:int,cover_result_id:string}
     */
    public static function resolveCoverByConfig(
        $config,
        string $fallbackPic,
        string $coverKeywords,
        int $userId,
        string $taskId
    ): array {
        $pic = $fallbackPic;
        $thumbStatus = 4;   // 4=原图：不带封面下发
        $coverResultId = '';

        switch ((int)($config->video_cover_source ?? AiPersonaSynthesisConfig::VIDEO_COVER_TYPE_DEFAULT)) {
            case AiPersonaSynthesisConfig::VIDEO_COVER_TYPE_AI:
                // AI 自动：先提交生成，成功后由 covernotify 回填 pic 并置 thumb_status=2
                $coverResultId = self::getAiCover($pic, $coverKeywords, $userId, $taskId);
                $thumbStatus = !empty($coverResultId) ? 1 : 3;
                break;
            case AiPersonaSynthesisConfig::VIDEO_COVER_TYPE_MANUAL:
                $manual = self::resolveManualCoverByConfig($config, $fallbackPic);
                $pic = $manual['pic'];
                $thumbStatus = $manual['thumb_status'];
                break;
        }

        return [
            'pic' => (string)$pic,
            'thumb_status' => $thumbStatus,
            'cover_result_id' => (string)$coverResultId,
        ];
    }

    /**
     * 只解析「手动封面」，不触发 AI 封面生成（AI 封面要扣算力，没接的链路不擅自开）。
     * 朋友圈/旧设备链路建单时共用。
     *
     * @return array{pic:string,thumb_status:int}
     */
    public static function resolveManualCoverByConfig($config, string $fallbackPic): array
    {
        $noCover = ['pic' => $fallbackPic, 'thumb_status' => 4];
        if (empty($config)
            || (int)($config->video_cover_source ?? 0) !== AiPersonaSynthesisConfig::VIDEO_COVER_TYPE_MANUAL
        ) {
            return $noCover;
        }
        // 配了手动封面却没传图时保留兜底缩略图，仍按无封面下发
        $manualPic = trim((string)($config->pic ?? ''));
        return $manualPic !== ''
            ? ['pic' => $manualPic, 'thumb_status' => 2]
            : $noCover;
    }


     public static function getAiCover($pic, $rewrittenText,$userId,string $taskId='')
    {
        try {
            
            if(empty($pic)){
                $pic = config('app.app_host') . '/static/images/cover/1.jpg';
            }else{
              $pic = FileService::getFileUrl($pic);
            }
            Log::channel('explosionVideoSynthesis')->write("封面图底图：" . $pic);
            $coze['sn'] = 9;
            $coze['number'] = 1;
            $coze['length'] = 1;
            $coze['keywords'] = $rewrittenText;
            $copywritingResult = AutoDeviceSettingLogic::copywriting($coze, $userId, 4);
            Log::channel('explosionVideoSynthesis')->write("获取封面图提示词" . json_encode($copywritingResult, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $content = $copywritingResult['content'] ?? '';
            $result = [];
            if (!empty($content)) {
                if (is_string($content)) {
                    $result = json_decode($content, true) ?: [];
                } elseif (is_array($content)) {
                    $result = $content;
                }
            }else{
               throw new \Exception('获取AI封面图文案失败');
            }
            // 闪剪主标题、副标题必须是 1～50 个字符，超长会整张封面失败。
            $result = self::fitAiCoverRules(is_array($result) ? $result : []);
     
            $templateIds = [
                '691d283098bce90037c0c16f',
                '691d259de31e7b003134ad0b',
                '691d2133b44bf900329274ff',
                '691464bb404d7d0032ccf269',
                '68b6bcb47d86fd0030f8faa5',
                '68b18d4f1fc68f0030bb1471',
                '68b1838fabb02a00329c96f4',
                '68b181935fd04a002fff3df3',
                '68b178a88cb1b40031e33a70',
                '68b174b2abb02a00329c815c',
                '68b1722e5fd04a002fff23c2',
            ];
            $templateId = $templateIds[array_rand($templateIds)];
            $aiCoverParams = [
                "imageUrl"=> $pic,
                "templateId"=> $templateId,
                "processRules"=> $result,
            ];
         
            $response = self::requestUrl($aiCoverParams,self::SHANJIAN_AI_COVER,$userId,$taskId);
            Log::channel('explosionVideoSynthesis')->write("封面图生成成功：" . json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $taskId = $response['data']['taskId'] ?? '';
            if (empty($taskId) && $response['code'] != 10000) {
                $msg = $response['message'] ?? '封面图生成失败';
                throw new \Exception($msg);
            }
            return $taskId;
        } catch (\Throwable $e) {
            $msg = '封面图生成失败：' . $e->getMessage();
            Log::channel('explosionVideoSynthesis')->write($msg);
        }
        return "";
    }

    /**
     * 闪剪 AI 封面主标题、副标题长度必须在 1～50 个字符。
     * 英文按词截断，避免截在单词中间；中文按字符截断。
     *
     * @param array<string, mixed> $rules
     * @return array<string, mixed>
     */
    private static function fitAiCoverRules(array $rules): array
    {
        foreach (['coverMainTitle', 'coverSubtitle'] as $field) {
            if (!isset($rules[$field]) || !is_string($rules[$field])) {
                continue;
            }
            $fitted = self::fitAiCoverField($rules[$field]);
            if ($fitted !== $rules[$field]) {
                Log::channel('explosionVideoSynthesis')->write(
                    'AI封面文案超长已截断 ' . $field . '：' . $rules[$field] . ' => ' . $fitted
                );
            }
            $rules[$field] = $fitted;
        }
        return $rules;
    }

    private static function fitAiCoverField(string $text, int $max = 50): string
    {
        $text = trim((string)preg_replace('/\s+/u', ' ', $text));
        if ($text === '' || mb_strlen($text, 'UTF-8') <= $max) {
            return $text;
        }
        if (preg_match('/\p{Han}/u', $text)) {
            return mb_substr($text, 0, $max, 'UTF-8');
        }
        $cut = mb_substr($text, 0, $max, 'UTF-8');
        $space = mb_strrpos($cut, ' ', 0, 'UTF-8');
        if ($space !== false && $space > 0) {
            $cut = mb_substr($cut, 0, $space, 'UTF-8');
        }
        $cut = rtrim($cut, " \t,.;:-");
        if ($cut === '') {
            $cut = mb_substr($text, 0, $max, 'UTF-8');
        }
        return $cut;
    }

    public static function refundGrabTokens($task_id,string $type,int $userId=0,string $reason='抓取失败退费'): bool
    {
        if (self::$testHooks !== []) {
            self::$testHooks['refundCalls'][] = [
                'task_id' => $task_id,
                'type' => $type,
                'user_id' => $userId,
                'reason' => $reason,
            ];
            self::emitLogEvent('refund_grab_attempt', [
                'refund_task_id' => (string)($task_id ?? ''),
                'type' => $type,
                'reason' => $reason,
                'skip_refund' => !empty(self::$testHooks['skipRefund']) ? 1 : 0,
            ]);
            if (!empty(self::$testHooks['skipRefund'])) {
                return true;
            }
        }
        try {
            $taskId = $task_id ?? '';
            $type = $type ?? '';
            $userId = $userId ?? 0;

            if (empty($taskId)) {
                self::setError('任务ID不能为空');
                return false;
            }

            if ($type !== 'image' && $type !== 'video') {
                self::setError('类型只能是 image 或 video');
                return false;
            }
            $user = User::find($userId);
            if (!$user) {
                self::setError('用户不存在');
                return false;
            }

            $grab = \app\common\service\ToolsService::Grab();
            $middleResponse = $type === 'image'
                ? $grab->refundImage($taskId, $userId)
                : $grab->refundVideo($taskId, $userId);
            $middleCode = $middleResponse['code'] ?? null;
            $middleTaskStatus = $middleResponse['data']['task_status'] ?? null;
            $middleRefund = [
                'code' => $middleCode,
                'task_status' => $middleTaskStatus,
                'message' => $middleResponse['message'] ?? '',
            ];

            if ((int)$middleCode !== 10000) {
                self::emitLogEvent('refund_grab_middle_failed', [
                    'refund_task_id' => (string)$taskId,
                    'type' => $type,
                    'user_id' => $userId,
                    'reason' => $reason,
                    'middle_refund' => $middleRefund,
                ]);
                self::setError($middleResponse['message'] ?? '中台退费失败');
                return false;
            }

            $typeID = $type === 'image' ? AccountLogEnum::TOKENS_DEC_GRAB_IMAGE : AccountLogEnum::TOKENS_DEC_GRAB_VIDEO;
            $decTotal = (float)UserTokensLog::where('user_id', $userId)
                ->where('change_type', $typeID)
                ->where('action', 2)
                ->where('task_id', $taskId)
                ->sum('change_amount');
            $refundTotal = (float)UserTokensLog::where('user_id', $userId)
                ->where('change_type', $typeID)
                ->where('action', 1)
                ->where('task_id', $taskId)
                ->sum('change_amount');
            $pendingRefund = round($decTotal - $refundTotal, 4);

            if ($pendingRefund <= 0) {
                self::emitLogEvent('refund_grab_skip', [
                    'refund_task_id' => (string)$taskId,
                    'type' => $type,
                    'user_id' => $userId,
                    'pending_refund' => $pendingRefund,
                    'reason' => '无可退金额或已退费',
                    'middle_refund' => $middleRefund,
                ]);
                return true;
            }

            AccountLogLogic::recordUserTokensLog(false, $userId, $typeID, $pendingRefund, $taskId, [
                '扣费项目' => $reason
            ]);
            self::emitLogEvent('refund_grab_success', [
                'refund_task_id' => (string)$taskId,
                'type' => $type,
                'user_id' => $userId,
                'refund_points' => $pendingRefund,
                'reason' => $reason,
                'middle_refund' => $middleRefund,
            ]);

            self::$returnData = [
                'task_id' => $taskId,
                'user_id' => $user->id,
            ];
            return true;
        } catch (\Throwable $th) {
            self::setError($th->getMessage());
            return false;
        }
    }
}
