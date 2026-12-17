<?php

declare(strict_types=1);

namespace app\common\service\device;

use app\common\workerman\rpa\Support\ConnectionRepository;
use think\cache\driver\Redis;

/**
 * 设备任务下发确认（ACK）状态。
 *
 * App 收到任务消息后会回一条 type=2000 的消息并原样回显收到的 payload，
 * 这里据 task_id 记录确认结果，供调度器判断任务是否真正送达设备。
 * 状态存放在 WS 连接使用的 Redis 库（redis.WS_SELECT），与 xhs:* 键同库。
 */
class TaskAckStore
{
    private const PREFIX = 'xhs:task:ack:';
    private const TTL = 21600; // 6 小时，覆盖单任务最长执行窗口

    private static ?Redis $redis = null;

    /**
     * 记录一次下发，返回累计下发次数；Redis 异常返回 -1。
     */
    public static function recordDispatch(string $deviceCode, int $taskType, int $taskId): int
    {
        try {
            $handler = self::redis()->handler();
            $key = self::key($deviceCode, $taskType, $taskId);
            $attempts = (int)$handler->incr($key);
            $handler->expire($key, self::TTL);
            return $attempts;
        } catch (\Throwable $e) {
            return -1;
        }
    }

    public static function getAttempts(string $deviceCode, int $taskType, int $taskId): int
    {
        try {
            $value = self::redis()->handler()->get(self::key($deviceCode, $taskType, $taskId));
            return $value === false || $value === null ? 0 : (int)$value;
        } catch (\Throwable $e) {
            return -1;
        }
    }

    public static function markAcked(string $deviceCode, int $taskType, int $taskId): void
    {
        try {
            self::redis()->handler()->setex(
                self::key($deviceCode, $taskType, $taskId) . ':done',
                self::TTL,
                '1'
            );
        } catch (\Throwable $e) {
            // ACK 只是辅助判断，写失败不能影响消息处理主流程
        }
    }

    public static function isAcked(string $deviceCode, int $taskType, int $taskId): bool
    {
        try {
            return (string)self::redis()->handler()->get(self::key($deviceCode, $taskType, $taskId) . ':done') === '1';
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function isDeviceOnline(string $deviceCode): bool
    {
        try {
            // 状态键由 ConnectionRepository 经 think Redis 驱动 set() 写入，字符串会被序列化。
            $raw = (string)self::redis()->handler()->get("xhs:device:{$deviceCode}:status");
            return ConnectionRepository::unwrapSerialized($raw) === 'online';
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function forget(string $deviceCode, int $taskType, int $taskId): void
    {
        try {
            $key = self::key($deviceCode, $taskType, $taskId);
            self::redis()->handler()->del($key, $key . ':done');
        } catch (\Throwable $e) {
        }
    }

    private static function key(string $deviceCode, int $taskType, int $taskId): string
    {
        return self::PREFIX . "{$deviceCode}:{$taskType}:{$taskId}";
    }

    private static function redis(): Redis
    {
        if (self::$redis === null) {
            self::$redis = new Redis([
                'host' => env('redis.HOST', '127.0.0.1'),
                'port' => (int)env('redis.PORT', 6379),
                'password' => env('redis.PASSWORD', '123456'),
                'select' => (int)env('redis.WS_SELECT', 8),
                'timeout' => (float)env('WORKERMAN.REDIS_TIMEOUT', 2),
                'persistent' => false,
            ]);
        }
        return self::$redis;
    }
}
