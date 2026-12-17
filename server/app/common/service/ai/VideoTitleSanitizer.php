<?php

declare(strict_types=1);

namespace app\common\service\ai;

/**
 * sn=8 视频标题清洗：模型常把「主题视频标题（15-25字）」和编号列表整段塞进标题。
 */
class VideoTitleSanitizer
{
    public static function one(string $raw): string
    {
        $text = trim($raw);
        if ($text === '') {
            return '';
        }
        $text = (string)preg_replace('/^[^\n]{0,40}(?:主题)?视频标题[^\n]{0,24}[:：]?\s*/u', '', $text);
        $text = (string)preg_replace('/^[^\n]{0,40}15\s*[-~～至到]?\s*25\s*字[^\n]{0,16}[:：]?\s*/u', '', $text);
        $parts = preg_split('/(?:^|[\n\r]+)\s*\d{1,2}[\.、．]\)?\s*/u', $text) ?: [];
        foreach ($parts as $part) {
            $part = trim($part, " \t\n\r\0\x0B\"“”");
            if ($part === '' || self::isHeading($part)) {
                continue;
            }
            $line = preg_split('/\R/u', $part)[0] ?? $part;
            $line = trim((string)$line, " \t\n\r\0\x0B\"“”");
            if ($line !== '') {
                return $line;
            }
        }
        $first = preg_split('/\R/u', $text)[0] ?? $text;
        return trim((string)$first);
    }

    public static function list(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if (!is_string($item)) {
                $out[] = $item;
                continue;
            }
            $clean = self::one($item);
            if ($clean !== '') {
                $out[] = $clean;
            }
        }
        return $out;
    }

    private static function isHeading(string $line): bool
    {
        if (str_contains($line, '15-25') || str_contains($line, '15～25')) {
            return true;
        }
        if (str_contains($line, '视频标题') && mb_strlen($line) <= 24) {
            return true;
        }
        return str_starts_with($line, '需要生成');
    }
}
