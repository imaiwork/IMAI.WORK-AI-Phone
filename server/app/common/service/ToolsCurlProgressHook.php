<?php

namespace app\common\service;

/**
 * curl 阻塞期间的可选进度钩子。
 * RPA 进程同步调模时会占住事件循环，10s 心跳定时器无法触发，
 * App 约 50s 收不到心跳即重连，重连后原连接的待回复任务作废。
 * 通过 curl 进度回调（约 1s 一次）补发设备心跳，保证长请求期间连接不断。
 */
class ToolsCurlProgressHook
{
    private static $callback = null;

    public static function set(?callable $callback): void
    {
        self::$callback = $callback;
    }

    public static function has(): bool
    {
        return self::$callback !== null;
    }

    public static function run(): void
    {
        if (self::$callback === null) {
            return;
        }
        try {
            (self::$callback)();
        } catch (\Throwable $e) {
            // 心跳失败不允许影响主请求
        }
    }
}
