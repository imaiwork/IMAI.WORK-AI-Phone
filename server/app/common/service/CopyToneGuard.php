<?php

namespace app\common\service;

/**
 * 人设「账号感觉 / 语气」是写作风格，不能当口播词念出来。
 * 生成前写入硬性约束，生成后再清「活泼开朗的55」这类标签直出。
 */
class CopyToneGuard
{
    public const PROMPT = '【硬性禁止·风格标签直出】人设里的账号感觉、语气、风格（如活泼开朗、温柔亲切、专业可靠、幽默风趣、知性优雅）只用来控制说话方式，禁止把这些标签原词写进口播、标题或自我介绍。错误：「活泼开朗的55」「用温柔亲切的方式」「活泼开朗家装博主」。正确：把轻快、亲切写进节奏和用词里，观众听不出标签本身。';

    private const MARKER = '【硬性禁止·风格标签直出】';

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
     * 24h/朋友圈 keywords 开头：IP 名 + 语气约束，避免写成「希望以活泼开朗的语气」。
     */
    public static function ipLead(string $ipName, string $style): string
    {
        $ipName = trim($ipName);
        $lead = $ipName === '' ? '' : ('我的IP是' . $ipName . '。');
        $clause = self::styleClause($style);
        if ($clause === '') {
            return $lead;
        }
        return $lead === '' ? $clause : ($lead . $clause);
    }

    public static function styleClause(string $style): string
    {
        $style = trim($style);
        if ($style === '') {
            return '';
        }
        return '写作语气要体现「' . $style . '」，禁止把「' . $style . '」这些字写进口播或标题。';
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

    public static function sanitizeText(string $text): string
    {
        if ($text === '') {
            return $text;
        }
        $trimmed = ltrim($text);
        if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
            return $text;
        }
        if (!self::looksLikeToneLeak($text)) {
            return $text;
        }

        $alt = self::labelAlternation();
        $cleaned = $text;
        $cleaned = preg_replace('/用(?:' . $alt . ')的方式/u', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/走(?:' . $alt . ')的路子/u', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/(?:' . $alt . ')的(?:语气|风格)/u', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/(?:' . $alt . ')的/u', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/(?:' . $alt . ')(?=家装博主|装修博主|博主)/u', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/[，,]{2,}/u', '，', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/[。.]{2,}/u', '。', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\s{2,}/u', ' ', $cleaned) ?? $cleaned;
        $cleaned = trim($cleaned);

        if ($cleaned === '') {
            return $text;
        }
        return $cleaned;
    }

    public static function looksLikeToneLeak(string $text): bool
    {
        if ($text === '') {
            return false;
        }
        return (bool)preg_match('/(?:' . self::labelAlternation() . ')(?:的|家装博主|装修博主|博主)/u', $text)
            || (bool)preg_match('/用(?:' . self::labelAlternation() . ')的方式/u', $text)
            || (bool)preg_match('/走(?:' . self::labelAlternation() . ')的路子/u', $text);
    }

    private static function labelAlternation(): string
    {
        $labels = self::labels();
        usort($labels, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $quoted = [];
        foreach ($labels as $label) {
            $quoted[] = preg_quote($label, '/');
        }
        return implode('|', $quoted);
    }

    /**
     * 人设选项里的风格标签。不含「接地气」：口语里太常见，不能当漏词删。
     *
     * @return list<string>
     */
    private static function labels(): array
    {
        return [
            '活泼开朗',
            '温柔亲切',
            '专业可靠',
            '幽默风趣',
            '知性优雅',
            '热情开朗',
            '专业严谨',
            '成熟稳重',
            '靠谱放心',
            '创新进取',
            '亲切务实',
        ];
    }
}
