<?php

declare(strict_types=1);

namespace app\common\service\ai;

/**
 * 口播空行会在闪剪「醒目/大字」类模板里变成额外行，把字号挤没。
 * 生成落库和下发闪剪都压成一段；JSON（封面/分镜）原样保留。
 */
class OralCopySanitizer
{
    public static function flattenForClip(string $raw): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $raw);
        $text = str_replace('\\n', "\n", $text);
        $text = (string)preg_replace('/[ \t]*\n+[ \t]*/u', '', $text);
        return trim($text);
    }

    /**
     * @param mixed $content
     * @return mixed
     */
    public static function flattenOralContent($content)
    {
        if (is_string($content)) {
            $trimmed = ltrim($content);
            if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
                return $content;
            }
            return self::flattenForClip($content);
        }
        if (!is_array($content)) {
            return $content;
        }
        foreach ($content as $k => $v) {
            if (is_string($v)) {
                $content[$k] = self::flattenForClip($v);
            }
        }
        return $content;
    }
}
