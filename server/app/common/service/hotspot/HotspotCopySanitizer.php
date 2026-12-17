<?php

declare(strict_types=1);

namespace app\common\service\hotspot;

use app\common\service\ai\OralCopySanitizer;

/**
 * 本地热点模型常按提示词模板吐出「热点标题 / 热点文案」Markdown，
 * 下游口播只认 title2 + script。这里剥栏目名并压掉空行。
 */
class HotspotCopySanitizer
{
    /**
     * @return array{title:string,script:string}|null
     */
    public static function parseLabeled(string $raw): ?array
    {
        $text = self::stripMarkdown($raw);
        if (!preg_match('/热点标题\s*[：:]\s*(.+?)\s*[①②③12]?\s*热点文案\s*[：:]\s*(.+)\s*$/us', $text, $m)) {
            return null;
        }
        $title = self::cleanTitle((string)$m[1]);
        $script = self::cleanScript((string)$m[2], false);
        if ($title === '' || $script === '') {
            return null;
        }
        return ['title' => $title, 'script' => $script];
    }

    public static function cleanTitle(string $title): string
    {
        $title = self::stripMarkdown($title);
        $title = preg_replace('/^[①②③\s]+/u', '', $title) ?? $title;
        $title = preg_replace('/[①②③]+\s*$/u', '', $title) ?? $title;
        $title = preg_replace('/^\s*热点标题\s*[：:]\s*/u', '', $title) ?? $title;
        $title = str_replace(["\r\n", "\r", "\n"], '', $title);
        return trim($title);
    }

    public static function cleanScript(string $script, bool $tryLabeled = true): string
    {
        if ($tryLabeled) {
            $labeled = self::parseLabeled($script);
            if ($labeled !== null) {
                return $labeled['script'];
            }
        }
        $text = self::stripMarkdown($script);
        $text = preg_replace('/^\s*[①②12]?\s*热点标题\s*[：:].*$/mu', '', $text) ?? $text;
        $text = preg_replace('/^\s*[①②12]?\s*热点文案\s*[：:]\s*/mu', '', $text) ?? $text;
        return OralCopySanitizer::flattenForClip($text);
    }

    private static function stripMarkdown(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        return (string)preg_replace('/\*+/u', '', $text);
    }
}
