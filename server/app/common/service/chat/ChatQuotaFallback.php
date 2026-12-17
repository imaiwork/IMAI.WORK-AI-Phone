<?php

declare(strict_types=1);

namespace app\common\service\chat;

/**
 * 站长后台（中台）算力耗尽时，给终端用户看的统一兜底话术。
 * 仅用于对话/聊天回复；站长后台的任务备注、接口报错等场景不要套用。
 */
class ChatQuotaFallback
{
    public const REPLY = '当前服务异常，请稍后再试或联系管理员。';

    /** 中台欠费/额度相关文案特征 */
    private const QUOTA_KEYWORDS = [
        '无可用资源包',
        '预扣费额度失败',
        '用户剩余额度',
        '需要预扣费额度',
        '用户额度不足',
        '平台算力余额不足',
    ];

    public static function isQuotaMessage($message): bool
    {
        if (is_array($message)) {
            return self::isQuotaResponse($message);
        }
        if (!is_string($message)) {
            $message = is_scalar($message) ? (string)$message : '';
        }
        if ($message === '') {
            return false;
        }
        foreach (self::QUOTA_KEYWORDS as $keyword) {
            if (str_contains($message, $keyword)) {
                return true;
            }
        }
        return false;
    }

    public static function isQuotaResponse($response): bool
    {
        if (!is_array($response)) {
            return self::isQuotaMessage($response);
        }
        if ((int)($response['code'] ?? 0) === 10005) {
            return true;
        }
        $candidates = [];
        if (isset($response['error'])) {
            $candidates[] = is_array($response['error'])
                ? (string)($response['error']['message'] ?? '')
                : (string)$response['error'];
        }
        foreach (['message', 'msg'] as $key) {
            if (isset($response[$key]) && is_scalar($response[$key])) {
                $candidates[] = (string)$response[$key];
            }
        }
        foreach ($candidates as $candidate) {
            if (self::isQuotaMessage($candidate)) {
                return true;
            }
        }
        return false;
    }
}
