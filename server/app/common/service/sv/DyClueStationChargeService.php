<?php

declare(strict_types=1);

namespace app\common\service\sv;

use app\common\service\ToolsService;

/**
 * 抖音获客入库后同步扣中台。独立类避免 Workerman 已加载的旧 IngestService 没有 chargeStation。
 */
class DyClueStationChargeService
{
    /**
     * @param array<string, mixed> $extra
     */
    public static function charge(int $userId, float $points, string $source, array $extra = []): void
    {
        if ($points <= 0) {
            return;
        }
        $response = ToolsService::Automation()->dySearchClue(array_merge([
            'user_id' => $userId,
            'now' => time(),
            'source' => $source,
            'points' => $points,
        ], $extra));
        if (!isset($response['code']) || (int)$response['code'] !== 10000) {
            throw new \Exception((string)($response['message'] ?? '中台抖音获客扣费失败'));
        }
    }
}
