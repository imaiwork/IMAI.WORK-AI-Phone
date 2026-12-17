<?php

declare(strict_types=1);

namespace app\common\service\sv;

/**
 * 从自由文本中提取微信号。
 * 先剔除 URL / 邮箱 / 裸域名，避免把域名片段（hebeihuiyouke、okayraas）误判为微信号。
 */
final class WechatContactExtractor
{
    private const URL_RE    = '~(?i)\b(?:https?://|ftp://|www\.)\S+~iu';
    private const EMAIL_RE  = '~(?i)[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}~iu';
    private const DOMAIN_RE = '~(?i)(?<![a-z0-9@._\-])(?:[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?\.)+[a-z]{2,}(?::\d+)?(?:/\S*)?~iu';
    private const WECHAT_RE = '~(?i)(?<![a-z0-9@._\-])([a-z][a-z0-9_\-]{5,19})(?![a-z0-9@_\-])(?!\.[a-z])~iu';

    private const BLACKLIST = [
        'workbuddy', 'deepseek', 'chatgpt', 'openai', 'gemini', 'claude', 'doubao',
        'moonshot', 'feishu', 'github', 'google', 'wechat', 'iphone', 'android',
    ];

    /**
     * 先去掉链接/邮箱/域名，再按规则取微信号、手机号。
     * $regType：0 全部，1 仅微信号，2 仅手机号。
     *
     * @return list<string>
     */
    public static function contacts(string $text, int $regType = 0): array
    {
        $contacts = [];
        if ($regType === 0 || $regType === 1) {
            $contacts = array_merge($contacts, self::wechats($text));
        }
        if ($regType === 0 || $regType === 2) {
            $contacts = array_merge($contacts, self::phones($text));
        }
        return array_values(array_unique($contacts));
    }

    /**
     * 去掉换行/零宽字符，避免微信号被拆成两段后两边都不够 6 位。
     */
    public static function normalizeText(string $text): string
    {
        if ($text === '') {
            return '';
        }
        $text = str_replace(["\r\n", "\r", "\n"], '', $text);
        $text = preg_replace('/[\x{2028}\x{2029}\x{0085}\x{200B}-\x{200D}\x{FEFF}\x{2060}]/u', '', $text) ?? $text;
        return $text;
    }

    public static function wechats(string $text): array
    {
        $text = self::stripNoise($text);
        if ($text === '') {
            return [];
        }
        preg_match_all(self::WECHAT_RE, $text, $matches);

        $contacts = [];
        foreach ($matches[1] ?? [] as $match) {
            $contact = trim((string)$match);
            if ($contact === '' || in_array(strtolower($contact), self::BLACKLIST, true)) {
                continue;
            }
            $contacts[] = $contact;
        }

        return array_values(array_unique($contacts));
    }

    /**
     * @return list<string>
     */
    public static function phones(string $text): array
    {
        $text = self::stripNoise($text);
        if ($text === '') {
            return [];
        }
        preg_match_all('/(?<!\d)(1[3-9]\d{9})(?!\d)/', $text, $matches);
        $phones = [];
        foreach ($matches[1] ?? [] as $phone) {
            $phone = trim((string)$phone);
            if ($phone !== '') {
                $phones[] = $phone;
            }
        }
        return array_values(array_unique($phones));
    }

    private static function stripNoise(string $text): string
    {
        if ($text === '') {
            return '';
        }
        $text = self::normalizeText($text);
        return trim((string)(preg_replace([self::URL_RE, self::EMAIL_RE, self::DOMAIN_RE], ' ', $text) ?? $text));
    }
}
