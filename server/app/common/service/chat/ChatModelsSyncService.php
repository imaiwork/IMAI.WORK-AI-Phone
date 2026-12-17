<?php

namespace app\common\service\chat;

use app\common\enum\ChatEnum;
use app\common\model\chat\Models;
use app\common\model\chat\ModelsCost;
use app\common\model\kb\KbKnow;
use app\common\model\kb\KbRobot;
use app\common\service\FileService;
use app\common\service\ToolsService;
use Exception;
use think\facade\Db;
use think\facade\Log;

class ChatModelsSyncService
{
    public static function sync(): array
    {
        $response = ToolsService::DataCenter()->chatModelsLists();
        $models = $response['data']['models'] ?? [];
        if (!is_array($models)) {
            throw new Exception($response['message'] ?? '中台对话模型列表返回异常');
        }

        $stats = [
            'created' => 0,
            'updated' => 0,
            'delisted' => 0,
            'skipped' => 0,
            'filtered' => 0,
            'fallback' => ['repaired' => 0],
            'secondary' => ['kb_know' => 0],
        ];

        Db::startTrans();
        try {
            // speech 音色模型属数字人(type=4)，历史误记为对话(type=1)时在此纠正
            self::fixSpeechModelsCostType();

            $remoteAliases = [];
            foreach ($models as $item) {
                $alias = self::getAlias($item);
                if ($alias === '') {
                    $stats['skipped']++;
                    continue;
                }
                if (!ChatModelSyncFilter::shouldSync($alias)) {
                    $stats['filtered']++;
                    continue;
                }
                $remoteAliases[] = $alias;
                self::syncItem($item, $alias, $stats);
            }

            // 业务默认对话模型按 alias 保持启用，并设为默认
            self::ensureDefaultChatModelEnabled();

            // 远端已下架：本地只软下架（status=0 / is_enable=0），保留行以便回滚与追溯
            if ($remoteAliases) {
                $stats['delisted'] = self::removeStale($remoteAliases);
                // 智能体引用了已下架/已删除的模型时，回落到默认模型，避免历史脏数据阻断对话
                $stats['fallback'] = self::repairDirtyRobotModels();
                // 知识库文档/问答拆分模型等次级引用同样兜底到默认模型
                $stats['secondary'] = self::repairDirtySecondaryRefs();
            }

            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        // GEO 监测计价模型检查:缺计价行监测会免费放行,同步后给出友善提示
        $stats['geo_monitor'] = self::geoMonitorNotice($remoteAliases);

        return $stats;
    }

    /**
     * 检查 GEO 监测必备计价模型(GeoChargeService::MONITOR_PRICE_MODELS):
     * - 本地 models_cost 无启用行 → 监测免费放行,强提示 + 告警日志;
     * - 本地有兜底行但中台未下发 → 弱提示,说明成本价不随同步更新。
     * @return array{missing_remote: string[], missing_local: string[], notice: string}
     */
    private static function geoMonitorNotice(array $remoteAliases): array
    {
        $required = \app\common\service\geo\GeoChargeService::MONITOR_PRICE_MODELS;
        $missingRemote = [];
        foreach ($required as $alias => $name) {
            if (!in_array($alias, $remoteAliases, true)) {
                $missingRemote[$alias] = $name;
            }
        }
        $missingLocal = \app\common\service\geo\GeoChargeService::missingMonitorPriceRows();

        $notice = '';
        if ($missingLocal) {
            $notice = '注意:GEO监测计价模型缺失(' . implode('、', $missingLocal)
                . '),相关监测将免费放行;请在中台添加该模型后重新同步,或在数据库补计价行';
            \think\facade\Log::warning('GEO监测计价模型缺失: ' . implode(',', array_keys($missingLocal)));
        } elseif ($missingRemote) {
            $notice = '提示:GEO监测模型未随中台下发(' . implode('、', $missingRemote)
                . '),当前使用本地兜底计价行,成本价不随同步更新';
        }

        return [
            'missing_remote' => array_keys($missingRemote),
            'missing_local' => array_keys($missingLocal),
            'notice' => $notice,
        ];
    }

    /**
     * 纠正 speech-2.8-hd / speech-2.8-turbo 误记为对话模型(type=1) 的计费行，改为数字人(type=4)。
     */
    private static function fixSpeechModelsCostType(): void
    {
        ModelsCost::whereIn('alias', ['speech-2.8-hd', 'speech-2.8-turbo'])
            ->where('type', ChatEnum::MODEL_TYPE_CHAT)
            ->update(['type' => ChatEnum::MODEL_TYPE_HUMAN]);
    }

    /**
     * 业务默认对话模型按 alias 保持启用，并设为同 type 唯一默认。
     * 本地尚无该行时跳过，等下次中台同步创建后再保证。
     */
    private static function ensureDefaultChatModelEnabled(): void
    {
        $cost = ModelsCost::where('type', ChatEnum::MODEL_TYPE_CHAT)
            ->where('alias', ChatEnum::DEFAULT_CHAT_MODEL_ALIAS)
            ->findOrEmpty();
        if ($cost->isEmpty()) {
            return;
        }

        ModelsCost::where('id', $cost['id'])->where('status', 0)->update(['status' => 1]);

        $modelId = (int)$cost['model_id'];
        if ($modelId <= 0) {
            return;
        }

        Models::where('id', $modelId)->update(['is_enable' => 1, 'is_default' => 1]);
        Models::where('type', ChatEnum::MODEL_TYPE_CHAT)
            ->where('id', '<>', $modelId)
            ->update(['is_default' => 0]);
    }

    /**
     * 远端已下架的本地系统对话模型：只软下架，不物理删除。
     *
     * 物理删除会让仍引用该模型的智能体变成脏数据，且无法回滚；这里保留行，
     * 仅把计费行 status 置 0、主模型无启用计费行时 is_enable 置 0，
     * 目录、下拉与运行时校验都会将其视为已下架。
     *
     * @return int 本次下架的计费行数量
     */
    private static function removeStale(array $remoteAliases): int
    {
        $uniqueAliases = array_values(array_unique($remoteAliases));

        $staleRows = ModelsCost::alias('c')
            ->join('models m', 'm.id = c.model_id')
            ->where('c.type', ChatEnum::MODEL_TYPE_CHAT)
            ->where('m.type', ChatEnum::MODEL_TYPE_CHAT)
            ->where('m.is_system', 1)
            ->where('c.status', 1)
            ->whereNotIn('c.alias', $uniqueAliases)
            ->where('c.alias', '<>', ChatEnum::DEFAULT_CHAT_MODEL_ALIAS)
            ->field('c.id, c.model_id')
            ->select()
            ->toArray();

        if (!$staleRows) {
            return 0;
        }

        $staleCostIds = array_column($staleRows, 'id');
        $staleModelIds = array_values(array_unique(array_map('intval', array_column($staleRows, 'model_id'))));

        ModelsCost::whereIn('id', $staleCostIds)->update(['status' => 0]);

        foreach ($staleModelIds as $modelId) {
            if ($modelId <= 0) {
                continue;
            }
            // 主模型下仍有其它启用计费行时保留，避免误下架
            if (ModelsCost::where('model_id', $modelId)->where('status', 1)->count() > 0) {
                continue;
            }
            Models::where('id', $modelId)->update(['is_enable' => 0]);
        }

        return count($staleCostIds);
    }

    /**
     * 智能体引用的对话模型缺失/软下架/主模型禁用时，统一切换到业务默认模型。
     * 覆盖历史版本物理删除模型留下的脏引用，避免站点逐个手工修数据。
     *
     * @return array{repaired: int, model_id: int, model_sub_id: int}
     */
    private static function repairDirtyRobotModels(): array
    {
        $default = ChatModelsService::resolveDefaultChatModelPair();
        $result = [
            'repaired' => 0,
            'model_id' => (int)($default['model_id'] ?? 0),
            'model_sub_id' => (int)($default['model_sub_id'] ?? 0),
        ];
        if (!$default) {
            return $result;
        }

        $robots = KbRobot::field('id, model_id, model_sub_id')
            ->where('model_sub_id', '>', 0)
            ->select()
            ->toArray();
        if (!$robots) {
            return $result;
        }

        $costRows = ModelsCost::where('type', ChatEnum::MODEL_TYPE_CHAT)
            ->column('model_id, status', 'id');
        $enabledMainIds = array_flip(array_map(
            'intval',
            Models::where('type', ChatEnum::MODEL_TYPE_CHAT)->where('is_enable', 1)->column('id')
        ));

        $repairIds = [];
        $oldSubIds = [];
        foreach ($robots as $robot) {
            $subId = (int)$robot['model_sub_id'];
            if ($subId === (int)$default['model_sub_id'] && (int)$robot['model_id'] === (int)$default['model_id']) {
                continue;
            }

            $cost = $costRows[$subId] ?? null;
            $usable = $cost
                && (int)$cost['status'] === 1
                && (int)$cost['model_id'] === (int)$robot['model_id']
                && isset($enabledMainIds[(int)$cost['model_id']]);
            if ($usable) {
                continue;
            }

            $repairIds[] = (int)$robot['id'];
            $oldSubIds[] = $subId;
        }

        if (!$repairIds) {
            return $result;
        }

        KbRobot::whereIn('id', $repairIds)->update([
            'model_id' => (int)$default['model_id'],
            'model_sub_id' => (int)$default['model_sub_id'],
            'model' => $default['name'],
        ]);

        $result['repaired'] = count($repairIds);
        Log::warning('智能体对话模型已下架，自动切换默认模型', [
            'count' => count($repairIds),
            'robot_ids' => $repairIds,
            'old_model_sub_ids' => array_values(array_unique($oldSubIds)),
            'new_model_sub_id' => (int)$default['model_sub_id'],
        ]);

        return $result;
    }

    /**
     * 知识库文档/问答拆分模型等次级引用失效时，回落到默认模型。
     * 覆盖历史版本物理删除或下架模型后残留的 kb_know.documents_model_id/sub_id。
     *
     * @return array{kb_know: int}
     */
    private static function repairDirtySecondaryRefs(): array
    {
        $result = ['kb_know' => 0];
        $default = ChatModelsService::resolveDefaultChatModelPair();
        if (!$default) {
            return $result;
        }

        $knows = KbKnow::field('id, documents_model_id, documents_model_sub_id')
            ->where('documents_model_sub_id', '>', 0)
            ->select()
            ->toArray();
        if (!$knows) {
            return $result;
        }

        $usablePairs = ChatModelsService::enabledChatModelPairMap();
        $repairIds = [];
        $oldSubIds = [];
        foreach ($knows as $know) {
            $subId = (int)$know['documents_model_sub_id'];
            if ($subId === (int)$default['model_sub_id'] && (int)$know['documents_model_id'] === (int)$default['model_id']) {
                continue;
            }
            if (($usablePairs[$subId] ?? null) === (int)$know['documents_model_id']) {
                continue;
            }
            $repairIds[] = (int)$know['id'];
            $oldSubIds[] = $subId;
        }

        if (!$repairIds) {
            return $result;
        }

        KbKnow::whereIn('id', $repairIds)->update([
            'documents_model_id' => (int)$default['model_id'],
            'documents_model_sub_id' => (int)$default['model_sub_id'],
        ]);

        $result['kb_know'] = count($repairIds);
        Log::warning('知识库文档模型已下架，自动切换默认模型', [
            'count' => count($repairIds),
            'know_ids' => $repairIds,
            'old_model_sub_ids' => array_values(array_unique($oldSubIds)),
            'new_model_sub_id' => (int)$default['model_sub_id'],
        ]);

        return $result;
    }

    private static function syncItem(array $item, string $alias, array &$stats): void
    {
        $inputPrice = self::formatPrice($item['input_cost_price'] ?? $item['cost_price'] ?? 0);
        $outputPrice = self::formatPrice($item['output_cost_price'] ?? 0);
        $quotaType = (int)($item['quota_type'] ?? 0);
        $modelPrice = self::formatPrice($item['model_price'] ?? 0);

        $costModel = ModelsCost::where([
            'type' => ChatEnum::MODEL_TYPE_CHAT,
            'alias' => $alias,
        ])->findOrEmpty();

        if ($costModel->isEmpty()) {
            $display = ChatModelDisplayNameResolver::resolve($alias);

            $mainModel = Models::create([
                'type' => ChatEnum::MODEL_TYPE_CHAT,
                'channel' => $display['channel'],
                'logo' => self::resolveSyncLogo($item, $alias, $display),
                'name' => $display['model_name'],
                'configs' => self::getDefaultConfigs(),
                'is_system' => 1,
                'is_enable' => 1,
            ]);

            ModelsCost::create([
                'model_id' => $mainModel['id'],
                'type' => ChatEnum::MODEL_TYPE_CHAT,
                'channel' => $display['channel'],
                'name' => $display['cost_name'],
                'alias' => $alias,
                'price' => self::normalizeSellPrice($inputPrice),
                'cost_price' => $inputPrice,
                'output_price' => self::normalizeOutputPrice($outputPrice > 0 ? $outputPrice : $inputPrice),
                'quota_type' => $quotaType,
                'model_price' => $modelPrice,
                'status' => 1,
                'sort' => 0,
            ]);
            $stats['created']++;
            return;
        }

        $oldCostPrice = (float)($costModel['cost_price'] ?? 0);
        $wasDelisted = (int)$costModel['status'] === 0;
        $oldPrice = (float)($costModel['price'] ?? 0);
        $oldPriceFormatted = self::formatPrice($costModel['price'] ?? 0);
        $oldOutputPrice = (float)($costModel['output_price'] ?? 0);
        $oldOutputPriceFormatted = self::formatPrice($costModel['output_price'] ?? 0);
        $update = [
            'cost_price' => $inputPrice,
            'quota_type' => $quotaType,
            'model_price' => $modelPrice,
            'status' => 1,
        ];

        $nextPrice = $oldPriceFormatted;
        if ($oldPriceFormatted === '50.8687') {
            $nextPrice = '1.0000';
        } elseif ($oldCostPrice <= 0 && $oldPrice <= 0) {
            $nextPrice = self::normalizeSellPrice($inputPrice);
        }
        if ((float)$nextPrice < (float)$inputPrice) {
            $nextPrice = $inputPrice;
        }
        if ($nextPrice !== $oldPriceFormatted) {
            $update['price'] = $nextPrice;
        }

        $nextOutputPrice = $oldOutputPriceFormatted;
        if ($oldOutputPriceFormatted === '50.8687') {
            $nextOutputPrice = '2.0000';
        } elseif ($oldOutputPrice <= 0 && $outputPrice > 0) {
            $nextOutputPrice = self::normalizeOutputPrice($outputPrice);
        } elseif ($oldOutputPrice <= 0 && $inputPrice > 0) {
            $nextOutputPrice = self::normalizeOutputPrice($inputPrice);
        }
        if ((float)$outputPrice > 0 && (float)$nextOutputPrice < (float)$outputPrice) {
            $nextOutputPrice = self::normalizeOutputPrice($outputPrice);
        }
        if ($nextOutputPrice !== $oldOutputPriceFormatted) {
            $update['output_price'] = $nextOutputPrice;
        }

        ModelsCost::update($update, ['id' => $costModel['id']]);
        $mainModelId = (int)$costModel['model_id'];
        if ($wasDelisted && $mainModelId > 0) {
            // 软下架的计费行重新下发时恢复主模型启用；运营手动禁用主模型的情况不受影响
            Models::where('id', $mainModelId)->where('is_enable', 0)->update(['is_enable' => 1]);
        }
        self::maybeBackfillMainModelLogo($mainModelId, $item, $alias);

        $stats['updated']++;
    }

    /**
     * 中台未返回 logo 时，按 channel/alias 复用内置默认图标。
     *
     * @param array<string, mixed> $item
     * @param array{model_name: string, cost_name: string, channel: string} $display
     */
    private static function resolveSyncLogo(array $item, string $alias, array $display): string
    {
        $logo = trim((string)($item['logo'] ?? ''));
        if ($logo === '') {
            $logo = ChatModelDisplayNameResolver::resolveLogo($display['channel'], $alias);
        }

        return FileService::setFileUrl($logo);
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function maybeBackfillMainModelLogo(int $modelId, array $item, string $alias): void
    {
        if ($modelId <= 0) {
            return;
        }

        $mainModel = Models::find($modelId);
        if (!$mainModel || trim((string)($mainModel['logo'] ?? '')) !== '') {
            return;
        }

        $display = ChatModelDisplayNameResolver::resolve($alias);
        $logo = self::resolveSyncLogo($item, $alias, $display);
        if ($logo === '') {
            return;
        }

        Models::update(['logo' => $logo], ['id' => $modelId]);
    }

    private static function getAlias(array $item): string
    {
        return trim((string)($item['alias'] ?? $item['model_name'] ?? ''));
    }

    private static function formatPrice(mixed $price): string
    {
        return number_format(max((float)$price, 0), 4, '.', '');
    }

    /**
     * 同步写入本地售价：无价格默认 1；错误售价 50.8687 纠正为 1。
     */
    private static function normalizeSellPrice(mixed $price): string
    {
        $formatted = self::formatPrice($price);
        if ((float)$formatted <= 0) {
            return '1.0000';
        }
        if ($formatted === '50.8687') {
            return '1.0000';
        }
        return $formatted;
    }

    /**
     * 同步写入本地输出价：错误价格 50.8687 纠正为 2。
     */
    private static function normalizeOutputPrice(mixed $price): string
    {
        $formatted = self::formatPrice($price);
        if ($formatted === '50.8687') {
            return '2.0000';
        }
        return $formatted;
    }

    private static function getDefaultConfigs(): string
    {
        $configs = Models::where([
                'type' => ChatEnum::MODEL_TYPE_CHAT,
            ])
            ->where('configs', '<>', '')
            ->order('id asc')
            ->value('configs');

        return $configs ?: '{}';
    }
}
