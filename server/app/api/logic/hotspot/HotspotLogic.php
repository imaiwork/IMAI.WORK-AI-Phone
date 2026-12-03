<?php

namespace app\api\logic\hotspot;

use app\common\exception\ChatModelUnavailableException;
use app\common\logic\BaseLogic;
use app\common\model\hotspot\HotspotPool;
use app\common\model\hotspot\HotspotTask;
use app\common\service\hotspot\AnalyzeService;
use app\common\service\hotspot\HistoryService;
use app\common\service\hotspot\HotListService;
use app\common\service\hotspot\HotspotLog;
use app\common\service\hotspot\HotspotUpstreamException;
use app\common\service\hotspot\InsightService;
use app\common\service\hotspot\ManualAssetService;
use app\common\service\hotspot\PersonaService;
use app\common\service\hotspot\PoolService;
use app\common\service\hotspot\RecordService;
use app\common\service\hotspot\ResearchService;
use app\common\service\hotspot\ScriptService;
use app\common\service\hotspot\TaskService;
use app\common\service\hotspot\VideoService;

class HotspotLogic extends BaseLogic
{
    public static function health(): array
    {
        // 免登录接口，不对外暴露内部密钥配置状态（配置详情记日志即可）
        HotspotLog::write(sprintf(
            '健康检查：tikhub_key=%s ark_key=%s',
            (string)config('hotspot.tikhub_api_key', '') !== '' ? '已配置' : '未配置',
            (string)config('hotspot.ark_api_key', '') !== '' ? '已配置' : '未配置'
        ));
        return [
            'ok' => true,
            'video_provider' => 'shanjian',
        ];
    }

    public static function platforms(): array
    {
        return HotListService::PLATFORMS;
    }

    public static function hot(array $params, int $userId = 0): array|false
    {
        $platform = (string)($params['platform'] ?? '');
        $period = (string)($params['period'] ?? 'day');
        $day = (string)($params['day'] ?? '');
        $limit = (int)($params['limit'] ?? 30);
        HotspotLog::write(sprintf(
            '热榜请求：平台=%s 周期=%s 日期=%s 条数=%d 用户=%d 不扣算力',
            $platform,
            $period,
            $day !== '' ? $day : '当天',
            $limit,
            $userId
        ));
        try {
            $result = HotListService::getHot($platform, $period, $day, $limit);
            $topics = is_array($result['topics'] ?? null) ? $result['topics'] : [];
            $result['topics'] = RecordService::attachAnalyzed(
                $topics,
                $userId,
                $platform,
                (int)($params['persona_id'] ?? 0)
            );
            HotspotLog::write(sprintf(
                '热榜成功：平台=%s 周期=%s 日期=%s 条数=%d 缓存=%s 实时=%s 不扣算力',
                $result['platform'] ?? $platform,
                $result['period'] ?? $period,
                $result['date'] ?? $day,
                count($result['topics'] ?? []),
                !empty($result['cached']) ? '是' : '否',
                !empty($result['live']) ? '是' : '否'
            ));
            return $result;
        } catch (HotspotUpstreamException $e) {
            HotspotLog::write('热榜业务失败：' . $e->getMessage());
            return self::fail($e->getMessage());
        } catch (\Throwable $e) {
            return self::failChargeOrGeneric('热点热榜异常', $e);
        }
    }

    public static function historyDates(array $params): array|false
    {
        $platform = (string)($params['platform'] ?? '');
        $dates = HistoryService::availableDates($platform);
        HotspotLog::write(sprintf('历史日期查询：平台=%s 数量=%d', $platform, count($dates)));
        return [
            'platform' => $platform,
            'dates' => $dates,
            'note' => $dates === []
                ? '还没有历史快照。上游不提供往期热榜，历史从本服务开始运行后逐日累积。'
                : '',
        ];
    }

    public static function insight(array $params, int $userId = 0): array|false
    {
        $topic = (string)($params['topic'] ?? '');
        HotspotLog::write('洞察请求：话题=' . $topic . ' 用户=' . $userId);
        try {
            $result = InsightService::getInsight($topic, $userId);
            HotspotLog::write(sprintf(
                '洞察成功：话题=%s 命中=%s 趋势点数=%d 视频数=%d',
                $result['topic'] ?? $topic,
                !empty($result['found']) ? '是' : '否',
                count($result['trend'] ?? []),
                count($result['videos'] ?? [])
            ));
            return $result;
        } catch (HotspotUpstreamException $e) {
            HotspotLog::write('洞察业务失败：' . $e->getMessage());
            return self::fail($e->getMessage());
        } catch (\Throwable $e) {
            return self::failChargeOrGeneric('热点洞察异常', $e);
        }
    }

    public static function hotWords(array $params, int $userId = 0): array|false
    {
        $appName = (string)($params['app_name'] ?? 'aweme');
        HotspotLog::write('热搜词请求：应用=' . $appName . ' 用户=' . $userId);
        try {
            $words = InsightService::hotWords($appName, $userId);
            $words = is_array($words) ? $words : [];
            HotspotLog::write('热搜词成功：应用=' . $appName . ' 数量=' . count($words));
            return $words;
        } catch (HotspotUpstreamException $e) {
            HotspotLog::write('热搜词业务失败：' . $e->getMessage());
            return self::fail($e->getMessage());
        } catch (\Throwable $e) {
            return self::failChargeOrGeneric('热点热搜词异常', $e);
        }
    }

    public static function research(array $params, int $userId = 0): array|false
    {
        $topic = (string)($params['topic'] ?? '');
        $platform = (string)($params['platform'] ?? 'douyin');
        $category = (string)($params['category'] ?? '');
        HotspotLog::write(sprintf('联网核清请求：用户=%d 话题=%s 平台=%s 分类=%s', $userId, $topic, $platform, $category));
        try {
            $result = ResearchService::research($topic, $platform, $category, $userId);
            HotspotLog::write(sprintf(
                '联网核清成功：话题=%s 摘要长度=%d 要点数=%d 引用数=%d 检索词数=%d',
                $result['topic'] ?? $topic,
                mb_strlen((string)($result['summary'] ?? '')),
                count($result['core_points'] ?? []),
                count($result['citations'] ?? []),
                count($result['search_queries'] ?? [])
            ));
            return $result;
        } catch (ChatModelUnavailableException) {
            HotspotLog::write('联网核清模型计费配置不可用：模型=' . (string)config('hotspot.ark_search_model'));
            return self::fail('联网搜索模型未配置或已停用，请联系站长');
        } catch (HotspotUpstreamException $e) {
            HotspotLog::write('联网核清业务失败：' . $e->getMessage());
            return self::fail($e->getMessage());
        } catch (\Throwable $e) {
            return self::failChargeOrGeneric('热点联网核清异常', $e);
        }
    }

    public static function analyze(array $params, int $userId): array|false
    {
        $topic = (string)($params['topic'] ?? '');
        $platform = (string)($params['platform'] ?? 'douyin');
        $persona = PersonaService::fromRequest($params);
        HotspotLog::write(sprintf(
            '人设契合请求：用户=%d 话题=%s 平台=%s 人设id=%s 人设名=%s',
            $userId,
            $topic,
            $platform,
            (string)($persona['id'] ?? ''),
            (string)($persona['name'] ?? '')
        ));
        try {
            if (!PersonaService::hasIdentity($persona)) {
                HotspotLog::write('人设契合失败：人设不能为空');
                return self::fail('人设不能为空');
            }
            $resolved = PersonaService::resolve($userId, $persona);
            $result = AnalyzeService::analyze(
                $topic,
                $platform,
                (string)($params['summary'] ?? ''),
                is_array($params['core_points'] ?? null) ? $params['core_points'] : [],
                $resolved,
                (string)($params['portrait'] ?? ''),
                $userId
            );
            HotspotLog::write(sprintf(
                '人设契合成功：话题=%s 人设=%s 分数=%d 目标=%s 方向=%s',
                $result['topic'] ?? $topic,
                $result['persona_name'] ?? '',
                (int)($result['fit_score'] ?? 0),
                (string)($result['recommended_goal'] ?? ''),
                (string)($result['recommended_direction'] ?? '')
            ));
            RecordService::recordAnalysis($userId, array_merge($params, ['persona' => $resolved]), $result);
            return $result;
        } catch (HotspotUpstreamException $e) {
            $msg = $e->getMessage();
            HotspotLog::write('人设契合业务失败：' . $msg);
            if (str_contains($msg, '人设不存在')) {
                return self::fail('人设不存在');
            }
            return self::fail($msg);
        } catch (\Throwable $e) {
            return self::failChargeOrGeneric('热点人设契合异常', $e);
        }
    }

    public static function script(array $params, int $userId): array|false
    {
        $topic = (string)($params['topic'] ?? '');
        $platform = (string)($params['platform'] ?? 'douyin');
        $manualMode = self::isManualPersonaMode($params);
        $persona = $manualMode ? [] : PersonaService::fromRequest($params);
        $options = is_array($params['options'] ?? null) ? $params['options'] : [];
        HotspotLog::write(sprintf(
            '口播文案请求：用户=%d 话题=%s 平台=%s 人设模式=%s 人设id=%s 选项=%s',
            $userId,
            $topic,
            $platform,
            $manualMode ? '不选人设' : '人设',
            (string)($persona['id'] ?? ''),
            HotspotLog::clip($options, 300)
        ));
        try {
            $resolved = [];
            if (PersonaService::hasIdentity($persona)) {
                $resolved = PersonaService::resolve($userId, $persona);
            }
            $result = ScriptService::generate(
                $topic,
                $platform,
                is_array($params['core_points'] ?? null) ? $params['core_points'] : [],
                (string)($params['summary'] ?? ''),
                $resolved,
                is_array($params['analysis'] ?? null) ? $params['analysis'] : [],
                $options,
                $userId
            );
            HotspotLog::write(sprintf(
                '口播文案成功：话题=%s 标题=%s 字数=%d 预估秒数=%d',
                $result['topic'] ?? $topic,
                (string)($result['title'] ?? ''),
                (int)($result['word_count'] ?? 0),
                (int)($result['est_duration_sec'] ?? 0)
            ));
            RecordService::recordCreation($userId, array_merge($params, ['persona' => $resolved]), $result);
            return $result;
        } catch (HotspotUpstreamException $e) {
            $msg = $e->getMessage();
            HotspotLog::write('口播文案业务失败：' . $msg);
            if (str_contains($msg, '人设不存在')) {
                return self::fail('人设不存在');
            }
            return self::fail($msg);
        } catch (\Throwable $e) {
            return self::failChargeOrGeneric('热点口播文案异常', $e);
        }
    }

    public static function options(): array
    {
        return ScriptService::options();
    }

    public static function personas(int $userId): array
    {
        HotspotLog::write('人设列表请求：用户=' . $userId);
        $list = PersonaService::lists($userId);
        HotspotLog::write('人设列表成功：用户=' . $userId . ' 数量=' . count($list));
        return $list;
    }

    /**
     * 不选人设模式的自选形象与音色（与爆款复刻洗稿模式同源：用户自有数字人 + 自有克隆音色）
     */
    public static function generationOptions(int $userId): array|false
    {
        HotspotLog::write('自选形象音色列表请求：用户=' . $userId);
        try {
            return ManualAssetService::options($userId);
        } catch (HotspotUpstreamException $e) {
            HotspotLog::write('自选形象音色列表失败：' . $e->getMessage());
            return self::fail($e->getMessage());
        } catch (\Throwable $e) {
            HotspotLog::exception('热点自选形象音色列表异常', $e);
            return self::fail('服务异常，请稍后再试');
        }
    }

    public static function avatars(array $params, int $userId): array|false
    {
        $personaId = (int)($params['persona_id'] ?? 0);
        HotspotLog::write(sprintf('数字人形象列表请求：用户=%d 人设id=%d', $userId, $personaId));
        try {
            $list = PersonaService::avatars($userId, $personaId);
            HotspotLog::write(sprintf('数字人形象列表成功：用户=%d 人设id=%d 数量=%d', $userId, $personaId, count($list)));
            return $list;
        } catch (HotspotUpstreamException $e) {
            HotspotLog::write('数字人形象列表失败：' . $e->getMessage());
            return self::fail($e->getMessage());
        } catch (\Throwable $e) {
            HotspotLog::exception('热点数字人形象列表异常', $e);
            return self::fail('服务异常，请稍后再试');
        }
    }

    public static function clipMaterials(array $params, int $userId): array|false
    {
        $personaId = (int)($params['persona_id'] ?? 0);
        $pageNo = (int)($params['page_no'] ?? 1);
        $pageSize = (int)($params['page_size'] ?? 10);
        $ids = self::parseIdParam($params['ids'] ?? null);
        HotspotLog::write(sprintf(
            '混剪素材列表请求：用户=%d 人设id=%d 页=%d 每页=%d 回捞id=%s',
            $userId,
            $personaId,
            $pageNo,
            $pageSize,
            implode(',', $ids)
        ));
        try {
            $list = PersonaService::clipMaterials($userId, $personaId, $pageNo, $pageSize, $ids);
            HotspotLog::write(sprintf(
                '混剪素材列表成功：用户=%d 人设id=%d 数量=%d',
                $userId,
                $personaId,
                count($list)
            ));
            return $list;
        } catch (HotspotUpstreamException $e) {
            HotspotLog::write('混剪素材列表失败：' . $e->getMessage());
            return self::fail($e->getMessage());
        } catch (\Throwable $e) {
            HotspotLog::exception('热点混剪素材列表异常', $e);
            return self::fail('服务异常，请稍后再试');
        }
    }

    /**
     * GET 参数里的 id 集合：小程序端逗号串更稳，数组也一并认。
     *
     * @return list<int>
     */
    private static function parseIdParam(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = $raw === '' ? [] : explode(',', $raw);
        }
        return is_array($raw) ? ScriptService::normalizePositiveIdList($raw) : [];
    }

    public static function tasks(int $userId, array $params = []): array
    {
        $pageNo = (int)($params['page_no'] ?? 1);
        $pageSize = (int)($params['page_size'] ?? 25);
        $status = trim((string)($params['status'] ?? ''));
        if ($pageSize <= 0) {
            $pageSize = 25;
        }
        HotspotLog::write(sprintf(
            '任务列表请求：用户=%d 页=%d 每页=%d 状态=%s',
            $userId,
            $pageNo,
            $pageSize,
            $status === '' ? '全部' : $status
        ));
        $result = TaskService::lists($userId, $pageNo, $pageSize, $status);
        HotspotLog::write(sprintf(
            '任务列表成功：用户=%d 状态=%s 数量=%d 总数=%d',
            $userId,
            $status === '' ? '全部' : $status,
            count($result['lists'] ?? []),
            (int)($result['count'] ?? 0)
        ));
        return $result;
    }

    public static function add(array $params, int $userId): array|false
    {
        $manualMode = self::isManualPersonaMode($params);
        HotspotLog::write(sprintf(
            '任务创建请求：用户=%d 话题=%s 平台=%s 标题=%s 人设模式=%s',
            $userId,
            (string)($params['topic'] ?? ''),
            (string)($params['platform'] ?? ''),
            (string)($params['title'] ?? ''),
            $manualMode ? '不选人设' : '人设'
        ));
        if ($userId <= 0) {
            HotspotLog::write('任务创建失败：未登录');
            return self::fail('请先登录后再生成视频');
        }
        $taskNo = '';
        try {
            if ($manualMode) {
                // 不选人设：丢掉客户端可能带上来的人设，避免落库出现「有人设但按自选形象合成」的错位快照
                $params['persona'] = [];
                unset($params['persona_id'], $params['personaId']);
            } elseif (PersonaService::hasIdentity(PersonaService::fromRequest($params))) {
                $params['persona'] = PersonaService::resolve($userId, PersonaService::fromRequest($params));
                if ((int)($params['persona']['id'] ?? 0) <= 0) {
                    HotspotLog::write('任务创建失败：人设不能为空');
                    return self::fail('人设不能为空');
                }
            } else {
                HotspotLog::write('任务创建失败：人设不能为空');
                return self::fail('人设不能为空');
            }
            $result = TaskService::create($params, $userId);
            $taskNo = (string)($result['id'] ?? '');
            HotspotLog::write('任务入库成功：用户=' . $userId . ' 任务号=' . $taskNo);
            $result['user_id'] = $userId;
            RecordService::attachTask($result);
            unset($result['user_id']);
            // 创建时素材预检（锚点前置）：只读建议，失败不阻塞创建
            $result['material_precheck'] = VideoService::precheckMaterials($result, $userId);
            VideoService::enqueue($result, $userId);
            $precheck = $result['material_precheck'];
            HotspotLog::write(sprintf(
                '创建素材预检：任务号=%s 模式=%s 预估口播=%d秒 素材可承载=%.1f秒 缺口=%.1f秒 AI补视频=%d条 图片=%d条 池可补=%.1f秒 提示=%s',
                $taskNo,
                (string)($result['options']['material_mode'] ?? ''),
                (int)($precheck['est_duration_sec'] ?? 0),
                (float)($precheck['available_sec'] ?? 0),
                (float)($precheck['gap_sec'] ?? 0),
                (int)($precheck['ai_fill_video'] ?? 0),
                (int)($precheck['ai_fill_image'] ?? 0),
                (float)($precheck['pool_fill_sec'] ?? 0),
                (string)($precheck['warning'] ?? '') !== '' ? '有' : '无'
            ));
            HotspotLog::write('任务已入库待后台下发：任务号=' . $taskNo);
            return $result;
        } catch (HotspotUpstreamException $e) {
            $msg = $e->getMessage();
            HotspotLog::write('任务创建失败：' . $msg);
            if ($taskNo !== '') {
                TaskService::markFailed($taskNo, $msg);
            }
            if (str_contains($msg, '人设不存在')) {
                return self::fail('人设不存在');
            }
            return self::fail($msg);
        } catch (\Throwable $e) {
            HotspotLog::exception('热点任务创建异常', $e);
            if ($taskNo !== '') {
                TaskService::markFailed($taskNo, '服务异常，请稍后再试');
            }
            return self::fail('服务异常，请稍后再试');
        }
    }

    /**
     * 按话题取该用户最近一次任务的完整现场（要点/引用/分析/人设/设置/文案），
     * 供前端把「已分析」热点还原到上次步骤，避免重复扣费重跑搜索与分析
     */
    public static function lastFlow(array $params, int $userId): array
    {
        $topic = RecordService::normalizeTopic($params['topic'] ?? '');
        $platform = (string)($params['platform'] ?? 'douyin');
        if ($platform === '') {
            $platform = 'douyin';
        }
        $personaId = (int)($params['persona_id'] ?? 0);
        HotspotLog::write(sprintf(
            '上次现场请求：用户=%d 人设id=%d 话题=%s 平台=%s',
            $userId,
            $personaId,
            $topic,
            $platform
        ));
        if ($userId <= 0 || $topic === '') {
            return ['found' => false];
        }
        $candidates = HotspotTask::where('user_id', $userId)
            ->where('topic', $topic)
            ->where('platform', $platform)
            ->order('id', 'desc')
            ->limit(50)
            ->select();
        $hit = null;
        foreach ($candidates as $candidate) {
            $pid = RecordService::personaIdFromJson($candidate->persona_json ?? []);
            // 热榜入口不传人设：取该话题最近一次任务即可，否则清缓存后会漏还原、重新扣搜索费
            if ($personaId <= 0 || $pid === $personaId) {
                $hit = $candidate;
                break;
            }
        }
        if ($hit !== null) {
            $task = TaskService::detail((string)$hit->task_no, $userId);
            if ($task !== null) {
                $task['options'] = self::pruneRestoredMaterials(
                    is_array($task['options'] ?? null) ? $task['options'] : [],
                    is_array($task['persona'] ?? null) ? $task['persona'] : [],
                    $userId
                );
                HotspotLog::write(sprintf('上次现场命中任务：话题=%s 任务号=%s', $topic, $task['id'] ?? ''));
                return ['found' => true] + $task;
            }
        }

        $poolQuery = HotspotPool::where('user_id', $userId)
            ->where('topic', $topic)
            ->where('platform', $platform)
            ->order('id', 'desc');
        if ($personaId > 0) {
            $poolQuery->where('persona_id', $personaId);
        }
        $pool = $poolQuery->findOrEmpty();
        if (!$pool->isEmpty()) {
            $flow = PoolService::toLastFlow($pool);
            if (($flow['core_points'] ?? []) !== [] || trim((string)($flow['script'] ?? '')) !== ''
                || trim((string)($flow['summary'] ?? '')) !== '') {
                HotspotLog::write(sprintf('上次现场命中入库：话题=%s 编号=%d', $topic, (int)$pool->id));
                return $flow;
            }
        }

        HotspotLog::write(sprintf(
            '上次现场未命中：话题=%s 人设id=%d',
            $topic,
            $personaId
        ));
        return ['found' => false];
    }

    /**
     * 还原现场时剔除已不可选的混剪素材：上次任务之后素材可能被删/禁用，
     * 人设也可能换了素材模式，原样带回去会让用户提交时被整单打回。
     */
    private static function pruneRestoredMaterials(array $options, array $persona, int $userId): array
    {
        $selected = ScriptService::normalizePositiveIdList(
            is_array($options['materials'] ?? null) ? $options['materials'] : []
        );
        if ($selected === []) {
            return $options;
        }
        $personaId = (int)($persona['id'] ?? $persona['persona_id'] ?? 0);
        // 人设已不在（换了人设/被删）时不留旧选择，素材本来就跟着人设走
        $usable = $personaId > 0 ? PersonaService::selectableMaterialIds($userId, $personaId, $selected) : [];
        if (count($usable) !== count($selected)) {
            HotspotLog::write(sprintf(
                '上次现场剔除失效混剪素材：用户=%d 人设id=%d 原=%s 保留=%s',
                $userId,
                $personaId,
                implode(',', $selected),
                implode(',', $usable)
            ));
        }
        $options['materials'] = $usable;
        return $options;
    }

    public static function detail(array $params, int $userId = 0): array|false
    {
        $taskNo = (string)($params['id'] ?? '');
        HotspotLog::write('任务详情请求：任务号=' . $taskNo . ' 用户=' . $userId);
        $task = TaskService::detail($taskNo, $userId);
        if ($task === null) {
            HotspotLog::write('任务详情失败：任务不存在 任务号=' . $taskNo);
            return self::fail('任务不存在');
        }
        $task = VideoService::compensate($task);
        HotspotLog::write(sprintf(
            '任务详情成功：任务号=%s 状态=%s',
            $task['id'] ?? $taskNo,
            $task['status'] ?? ''
        ));
        return $task;
    }

    public static function delete(array $params, int $userId = 0): bool
    {
        $taskNo = (string)($params['id'] ?? '');
        HotspotLog::write('任务删除请求：任务号=' . $taskNo . ' 用户=' . $userId);
        try {
            if (!TaskService::delete($taskNo, $userId)) {
                HotspotLog::write('任务删除失败：任务不存在 任务号=' . $taskNo);
                return self::fail('任务不存在');
            }
        } catch (HotspotUpstreamException $e) {
            HotspotLog::write('任务删除失败：' . $e->getMessage() . ' 任务号=' . $taskNo);
            return self::fail($e->getMessage());
        }
        HotspotLog::write('任务删除成功：任务号=' . $taskNo);
        return true;
    }

    public static function stock(array $params, int $userId): array|false
    {
        $encoded = json_encode(HotspotLog::safe($params), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        HotspotLog::write('热点库入库请求：用户=' . $userId . ' 参数=' . ($encoded === false ? '' : $encoded));
        if ($userId <= 0) {
            HotspotLog::write('热点库入库失败：未登录');
            return self::fail('请先登录后再入库');
        }
        try {
            $result = PoolService::stock($userId, $params);
            HotspotLog::write(sprintf(
                '热点库入库成功：用户=%d 编号=%d 仅标题=%s',
                $userId,
                (int)($result['id'] ?? 0),
                empty($result['has_script']) ? '是' : '否'
            ));
            return $result;
        } catch (HotspotUpstreamException $e) {
            $msg = $e->getMessage();
            HotspotLog::write('热点库入库失败：' . $msg);
            return self::fail($msg);
        } catch (\Throwable $e) {
            return self::failChargeOrGeneric('热点库入库异常', $e);
        }
    }

    public static function stockDetail(array $params, int $userId): array|false
    {
        HotspotLog::write(sprintf(
            '热点库详情请求：用户=%d 人设id=%d 话题=%s 平台=%s',
            $userId,
            (int)($params['persona_id'] ?? 0),
            (string)($params['topic'] ?? ''),
            (string)($params['platform'] ?? '')
        ));
        if ($userId <= 0) {
            HotspotLog::write('热点库详情失败：未登录');
            return self::fail('请先登录后再查看热点库');
        }
        try {
            $result = PoolService::stockDetail($userId, $params);
            HotspotLog::write(sprintf(
                '热点库详情成功：用户=%d 命中=%s 编号=%d',
                $userId,
                empty($result['found']) ? '否' : '是',
                (int)($result['id'] ?? 0)
            ));
            return $result;
        } catch (HotspotUpstreamException $e) {
            HotspotLog::write('热点库详情失败：' . $e->getMessage());
            return self::fail($e->getMessage());
        } catch (\Throwable $e) {
            return self::failChargeOrGeneric('热点库详情异常', $e);
        }
    }

    public static function stockLists(array $params, int $userId): array|false
    {
        $personaId = (int)($params['persona_id'] ?? 0);
        HotspotLog::write(sprintf('热点库列表请求：用户=%d 人设id=%d', $userId, $personaId));
        if ($userId <= 0) {
            HotspotLog::write('热点库列表失败：未登录');
            return self::fail('请先登录后再查看热点库');
        }
        try {
            $result = PoolService::lists($userId, $personaId);
            HotspotLog::write(sprintf(
                '热点库列表成功：用户=%d 人设id=%d 待使用=%d 已使用=%d',
                $userId,
                $personaId,
                (int)($result['pending_count'] ?? 0),
                (int)($result['used_count'] ?? 0)
            ));
            return $result;
        } catch (HotspotUpstreamException $e) {
            HotspotLog::write('热点库列表失败：' . $e->getMessage());
            return self::fail($e->getMessage());
        } catch (\Throwable $e) {
            return self::failChargeOrGeneric('热点库列表异常', $e);
        }
    }

    public static function stockDelete(array $params, int $userId): bool
    {
        $id = (int)($params['pool_id'] ?? $params['id'] ?? 0);
        HotspotLog::write(sprintf('热点库移出请求：用户=%d 编号=%d', $userId, $id));
        if ($userId <= 0) {
            HotspotLog::write('热点库移出失败：未登录');
            return self::fail('请先登录后再移出热点库');
        }
        try {
            PoolService::delete($userId, $id);
            return true;
        } catch (HotspotUpstreamException $e) {
            HotspotLog::write('热点库移出失败：' . $e->getMessage());
            return self::fail($e->getMessage());
        } catch (\Throwable $e) {
            return self::failChargeOrGeneric('热点库移出异常', $e);
        }
    }

    public static function retry(array $params, int $userId): array|false
    {
        $taskNo = (string)($params['id'] ?? '');
        HotspotLog::write('任务重试请求：任务号=' . $taskNo . ' 用户=' . $userId);
        if ($userId <= 0) {
            HotspotLog::write('任务重试失败：未登录');
            return self::fail('请先登录后再生成视频');
        }
        try {
            $result = TaskService::resetForRetry($taskNo, $userId);
            $result = VideoService::retryOrEnqueue($result, $userId);
            HotspotLog::write(sprintf(
                '任务已重新入队：任务号=%s 状态=%s 重试序号=%d',
                $result['id'] ?? $taskNo,
                $result['status'] ?? '',
                (int)(($result['options']['retry_seq'] ?? 0))
            ));
            return $result;
        } catch (HotspotUpstreamException $e) {
            $msg = $e->getMessage();
            HotspotLog::write('任务重试失败：' . $msg);
            return self::fail($msg);
        } catch (\Throwable $e) {
            HotspotLog::exception('热点任务重试异常', $e);
            return self::fail('服务异常，请稍后再试');
        }
    }

    /** 请求是否走「不选人设」模式（标记落在 options.persona_mode，与落库口径一致） */
    private static function isManualPersonaMode(array $params): bool
    {
        $options = $params['options'] ?? [];
        if (!is_array($options)) {
            return false;
        }
        return (int)($options['persona_mode'] ?? 0) === ScriptService::PERSONA_MODE_MANUAL;
    }

    private static function failChargeOrGeneric(string $logPrefix, \Throwable $e): bool
    {
        $code = (int)$e->getCode();
        $msg = $e->getMessage();
        if ($code === 4059 || str_contains($msg, '请先登录') || str_contains($msg, '算力不足') || str_contains($msg, '对话模型')) {
            HotspotLog::write($logPrefix . '：' . $msg);
            return self::fail($msg);
        }
        HotspotLog::exception($logPrefix, $e);
        return self::fail('服务异常，请稍后再试');
    }

    private static function fail(string $msg): bool
    {
        self::setError($msg);
        return false;
    }
}
