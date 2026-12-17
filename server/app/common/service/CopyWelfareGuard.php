<?php

namespace app\common\service;

/**
 * 人设报告、门店获客等 Coze 文案禁止「免费领赠品 / 自动送攻略 / 到店福利」。
 * 生成前写入硬性约束，生成后再清一遍漏网句子。
 */
class CopyWelfareGuard
{
    public const PROMPT = '【硬性禁止·获客福利】生成报告、漏斗、口播、门店获客文案和智能体设定时，一律禁止：免费送、免费领、免费赠、到店领礼、到店福利、看样就送、赠品兑换；禁止写 AI 自动送出/自动发送/自动派发/自动推送攻略、资料或福利文件；禁止把指南、手册、避坑手册、攻略手册、《xx攻略》《xx指南》当评论/私信钩子，也不要承诺发给对方。获客只写到店看样、产品介绍、专业咨询和信任沟通，不承诺任何赠品或自动派发资料。';

    public const FALLBACK_FUNNEL = '在评论和私信中介绍产品和到店看样体验，用专业讲解建立信任。';

    public const FALLBACK_COPY = '欢迎到店看样、了解产品和咨询方案，用专业服务建立信任。';

    private const MARKER = '【硬性禁止·获客福利】';

    /**
     * 生成前追加到 Coze keywords，已带过则不再重复。
     */
    public static function appendToKeywords(string $keywords): string
    {
        $keywords = trim($keywords);
        if ($keywords !== '' && str_contains($keywords, self::MARKER)) {
            return $keywords;
        }
        if ($keywords === '') {
            return self::PROMPT;
        }
        return $keywords . "\n" . self::PROMPT;
    }

    /**
     * 把约束写进人设报告工作流的 Content JSON，不改用户表单字段。
     *
     * @param mixed $contents
     */
    public static function attachToContents($contents): array
    {
        if (is_string($contents)) {
            $decoded = json_decode($contents, true);
            $contents = is_array($decoded) ? $decoded : ['payload' => $contents];
        }
        if (!is_array($contents)) {
            $contents = [];
        }
        $existing = trim((string)($contents['generation_rule'] ?? ''));
        if ($existing !== '' && str_contains($existing, self::MARKER)) {
            return $contents;
        }
        $contents['generation_rule'] = $existing === '' ? self::PROMPT : ($existing . "\n" . self::PROMPT);
        return $contents;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    public static function sanitizeValue($value)
    {
        if (is_string($value)) {
            return self::sanitizeText($value);
        }
        if (!is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $key => $item) {
            $out[$key] = self::sanitizeValue($item);
        }
        return $out;
    }

    public static function sanitizeReportJson(string $json): string
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return self::sanitizeText($json);
        }
        return json_encode(self::sanitizeValue($decoded), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function sanitizeText(string $text): string
    {
        if ($text === '' || (!self::looksLikeWelfare($text) && !self::looksLikeGuideHook($text))) {
            return $text;
        }

        $cleaned = $text;
        foreach (self::stripPatterns() as $pattern) {
            $cleaned = preg_replace($pattern, '', $cleaned) ?? $cleaned;
        }
        $cleaned = preg_replace('/[。.][，,]+/u', '。', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/[，,]+[。.]/u', '。', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/[，,]{2,}/u', '，', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/[。.]{2,}/u', '。', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\s{2,}/u', ' ', $cleaned) ?? $cleaned;
        $cleaned = trim($cleaned, " \t\n\r\0\x0B，,。；;：:");

        $stillHook = self::looksLikeWelfare($cleaned) || self::looksLikeGuideHook($cleaned);
        // 智能体提示词是长文，漏网时只保留已删钩子的正文，不能整段换成兜底话术。
        if ($stillHook && mb_strlen($text) < 80) {
            return self::fallbackFor($text);
        }
        if ($cleaned === '' || mb_strlen($cleaned) < 8) {
            return self::fallbackFor($text);
        }
        return $cleaned;
    }

    /**
     * 截流评论/私信/加好友禁止虚构指南、赠送福利当钩子。
     *
     * @param mixed $value
     * @return array<int, string>
     */
    public static function dropGuideScripts($value): array
    {
        $items = [];
        if (is_string($value)) {
            $text = trim($value);
            if ($text !== '') {
                $items = [$text];
            }
        } elseif (is_array($value)) {
            foreach ($value as $item) {
                if (!is_string($item)) {
                    continue;
                }
                $text = trim($item);
                if ($text !== '') {
                    $items[] = $text;
                }
            }
        }
        $out = [];
        foreach ($items as $item) {
            if (self::looksLikeGuideScript($item)) {
                continue;
            }
            $out[] = $item;
        }
        return $out;
    }

    /**
     * 截流评论必须是公开短留言，不能像私信那样打招呼、约聊天。
     *
     * @param mixed $value
     * @return array<int, string>
     */
    public static function dropCommentScripts($value): array
    {
        $out = [];
        foreach (self::dropGuideScripts($value) as $item) {
            if (self::looksLikePrivateMessageScript($item)) {
                continue;
            }
            $out[] = $item;
        }
        return $out;
    }

    public static function looksLikePrivateMessageScript(string $text): bool
    {
        if ($text === '') {
            return false;
        }
        return (bool)preg_match('/可以聊聊|方便交流|私我交流|方便回我|你好呀|刚看到你|老板你好|哈喽/u', $text);
    }

    public static function looksLikeGuideScript(string $text): bool
    {
        if ($text === '') {
            return false;
        }
        if (self::looksLikeWelfare($text) || self::looksLikeGuideHook($text)) {
            return true;
        }
        return (bool)preg_match('/指南|手册|整理了一份|免费发你|免费发给|免费发您|免费领|免费送|免费赠|送你一份|赠送|送礼|福利|小贴士|领取|《/u', $text);
    }

    /**
     * 智能体提示词/长文用的钩子判定：只打「指南手册」这类组合，避免单独一个「手册」把整段提示词作废。
     */
    public static function looksLikeGuideHook(string $text): bool
    {
        if ($text === '') {
            return false;
        }
        return (bool)preg_match(
            '/指南手册|避坑手册|攻略手册|避坑指南|专属指南|专属手册|选品手册|《[^》]*(指南|手册|攻略)[^》]*》|(?:送你一份|送给你|赠送|免费发你|免费发给|整理了一份|发送|派发|推送)[^。！!？?\n]{0,30}(指南|手册|攻略)/u',
            $text
        );
    }

    public static function looksLikeWelfare(string $text): bool
    {
        if ($text === '') {
            return false;
        }
        return (bool)preg_match(
            '/免费领|免费送|免费赠|到店领|到店免费|到店福利|领取福利|免费福利|看样就送|到店送礼|自动送出|自动发送|自动派发|自动送攻略|自动推送攻略|自动推送资料|专属攻略|插排福利|送出《|指南手册|避坑手册|攻略手册|避坑指南/u',
            $text
        );
    }

    /**
     * @return array<int,string>
     */
    private static function stripPatterns(): array
    {
        return [
            '/AI?\s*自动(送出|发送|派发|推送)《[^》]*》[^。！!？?，,\n]*/u',
            '/AI?\s*自动(送出|发送|派发|推送)[^。！!？?，,\n]*/u',
            '/现在到店[^。！!？?，,\n]{0,30}免费(领取|领)[^。！!？?，,\n]*/u',
            '/到店(看样|体验)?[就能可以]{0,6}免费(领取|领)[^。！!？?，,\n]*/u',
            '/到店免费(领取|领)[^。！!？?，,\n]*/u',
            '/免费(领取|领|送出|送|赠送|赠)[^。！!？?，,；;]{0,40}/u',
            '/到店福利[^。！!？?，,；;]{0,40}/u',
            '/自动送攻略[^。！!？?，,；;]{0,40}/u',
            '/《[^》]*(攻略|福利|指南|手册)[^》]*》/u',
            '/(送你一份|送给你|赠送|免费发你|免费发给|整理了一份)[^。！!？?\n]{0,40}(指南|手册|攻略)[^。！!？?\n]*/u',
            '/(发送|派发|推送|领取)[^。！!？?\n]{0,20}(指南|手册|攻略)[^。！!？?\n]*/u',
            '/[^。！!？?\n]{0,40}(指南手册|避坑手册|攻略手册|避坑指南)[^。！!？?\n]*/u',
            '/[，,]?\s*建立初步信任链/u',
        ];
    }

    private static function fallbackFor(string $text): string
    {
        if (preg_match('/漏斗|私信截流|评论私信|信任链|自动送出/u', $text)) {
            return self::FALLBACK_FUNNEL;
        }
        return self::FALLBACK_COPY;
    }
}
