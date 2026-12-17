<?php

declare(strict_types=1);

namespace app\common\service\sv;

/**
 * 小红书私信入站过滤：只对 type 1 真实文本走 AI。
 * 正文格式「文案 && 类型」，type 3 为未知/卡片/表情解析失败。
 */
class XhsPrivateMessageInboundFilter
{
    public const TYPE_TEXT = 1;
    public const TYPE_IMAGE = 2;
    public const TYPE_UNKNOWN = 3;
    public const TYPE_VOICE = 4;

    /**
     * @return array{0: string, 1: int}
     */
    public static function parse(string $raw): array
    {
        $parts = explode(' && ', $raw, 2);
        $text = trim((string)($parts[0] ?? ''));
        $type = isset($parts[1]) && is_numeric(trim($parts[1])) ? (int)trim($parts[1]) : self::TYPE_TEXT;
        if ($type <= 0) {
            $type = self::TYPE_TEXT;
        }
        return [$text, $type];
    }

    public static function isSystemPrompt(string $text): bool
    {
        $text = trim($text);
        if ($text === '') {
            return false;
        }
        if (in_array($text, ['未知', '系统消息', '系统提示', '开始聊天吧'], true)) {
            return true;
        }
        $needles = [
            '我们已相互关注',
            '相互关注，开始聊天',
            '已相互关注',
            '对方关注了你',
            '你已关注对方',
            '以上是打招呼',
            '这是一条打招呼',
        ];
        foreach ($needles as $needle) {
            if (mb_strpos($text, $needle) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * 不可作为用户提问：type 3、空正文、占位「未知」、系统提示。
     */
    public static function skipReason(string $text, int $type): ?string
    {
        if ($type === self::TYPE_UNKNOWN) {
            return 'type 3 未知消息';
        }
        $text = trim($text);
        if ($text === '') {
            return '空正文';
        }
        if ($text === '未知') {
            return '正文为未知';
        }
        if (self::isSystemPrompt($text)) {
            return '系统提示';
        }
        return null;
    }

    public static function isType1Text(string $text, int $type): bool
    {
        return $type === self::TYPE_TEXT && self::skipReason($text, $type) === null;
    }

    /**
     * 去掉空串和连续重复回复，避免系统提示+未知各生成同一句开场白。
     *
     * @param list<mixed> $items
     * @return list<string>
     */
    public static function dedupeConsecutive(array $items): array
    {
        $out = [];
        $prev = null;
        foreach ($items as $item) {
            if (!is_string($item) && !is_int($item) && !is_float($item)) {
                continue;
            }
            $text = trim((string)$item);
            if ($text === '') {
                continue;
            }
            if ($prev !== null && $text === $prev) {
                continue;
            }
            $out[] = $text;
            $prev = $text;
        }
        return $out;
    }
}
