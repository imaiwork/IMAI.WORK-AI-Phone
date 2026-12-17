<?php

declare(strict_types=1);

namespace app\common\service\display;

/**
 * 意向客户里抖音评论区获客的映射。拆号、公域口径复用搜寻获客。
 */
class DyCommentLeadsIntentionMapper
{
    public const SOURCE_KEY = 'dy_comment_leads';
    public const SOURCE_NAME = '抖音评论区获客';
    public const SOURCE_PILL_NAME = '抖音评论区获客';
    public const ADD_CHANNEL = 4;
    public const LIST_RESULTS = [1];

    /**
     * @param list<array<string, mixed>> $items
     * @return array{key: string, name: string, count: int, contact_count: int, unit: string}
     */
    public static function summarize(array $items): array
    {
        $contactCount = 0;
        foreach ($items as $item) {
            if (trim((string)($item['wechat_no'] ?? $item['contact'] ?? '')) !== '') {
                $contactCount++;
            }
        }

        return [
            'key' => self::SOURCE_KEY,
            'name' => self::SOURCE_PILL_NAME,
            'count' => count($items),
            'contact_count' => $contactCount,
            'unit' => '人',
        ];
    }

    public static function sourceText(string $keyword = ''): string
    {
        $base = '通过【' . self::SOURCE_NAME . '】流入';
        $keyword = trim($keyword);
        return $keyword === '' ? $base : $base . '，视频搜索词「' . $keyword . '」';
    }
}
