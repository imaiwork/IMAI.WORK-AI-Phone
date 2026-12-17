<?php

namespace app\common\service\aiPersona;

/**
 * 小红书 CDN 配图 URL：HEIF/HEIC 改请求 JPG/WebP，供 GD 解码。
 */
class XhsNoteImageUrlHelper
{
    /**
     * 单链扩展：优先可栅格化格式，保留原链兜底。
     *
     * @return list<string>
     */
    public static function expandRasterDownloadCandidates(string $url): array
    {
        $url = self::normalizeImageUrl($url);
        if ($url === '') {
            return [];
        }
        if (!preg_match('/hei[cf]/i', $url)) {
            return [$url];
        }

        $ordered = [];
        foreach (['jpg', 'webp'] as $format) {
            $variant = preg_replace('/format\/hei[cf]/i', 'format/' . $format, $url);
            if (is_string($variant) && $variant !== '' && $variant !== $url && !in_array($variant, $ordered, true)) {
                $ordered[] = $variant;
            }
        }
        if (!in_array($url, $ordered, true)) {
            $ordered[] = $url;
        }

        return $ordered;
    }

    /**
     * 合并 TikHub 多字段 URL，去重并保持「JPG/WebP 先于 HEIF」尝试顺序。
     *
     * @param list<string> $urls
     * @return list<string>
     */
    public static function mergeDownloadCandidates(array $urls): array
    {
        $merged = [];
        foreach ($urls as $url) {
            if (!is_scalar($url)) {
                continue;
            }
            foreach (self::expandRasterDownloadCandidates((string)$url) as $variant) {
                if (!in_array($variant, $merged, true)) {
                    $merged[] = $variant;
                }
            }
        }

        return $merged;
    }

    public static function normalizeImageUrl(string $url): string
    {
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $url = rtrim($url, " \t\n\r\0\x0B,，.。;；!！?？)）]】}\"'");

        return preg_match('/^https?:\/\//i', $url) ? $url : '';
    }
}