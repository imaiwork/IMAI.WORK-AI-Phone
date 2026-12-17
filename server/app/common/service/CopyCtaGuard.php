<?php

namespace app\common\service;

/**
 * 口播/发布文案：弱化硬导流结尾（私信、关注、购物车、加微等），降低平台审核风险。
 * 生成前写入约束，生成后替换漏网话术；不删除整条口播，尽量改成自然收尾。
 */
class CopyCtaGuard
{
    public const PROMPT = '【硬性禁止·硬导流结尾】口播与发布文案结尾须自然收束，禁止硬导流套话：禁止「私信我」「有问题私信我」「点关注」「关注我」「下期不迷路」「戳购物车」「小黄车」「评论区有链接」「点赞收藏转发」「三连」「加微信」「加我微信」「扫码」「领资料」「点击下方」「赶紧下单」「立即购买」。结尾可写欢迎交流想法、持续更新、欢迎到店了解、按需选购等中性说法，不要诱导站外导流或强关注。';

    private const MARKER = '【硬性禁止·硬导流结尾】';

    /** 人设/热点配置的固定引导句 → 合规软化版（用于拼接或入库前） */
    private const EXACT_CTA_MAP = [
        '有问题私信我' => '欢迎把你的问题留在评论区，一起讨论。',
        '点关注，下期不迷路' => '觉得有帮助的话，常来看看就好。',
        '戳购物车' => '想了解更多的，可以看看主页介绍。',
        '评论区有链接' => '更多说明可以看看主页介绍。',
        '附近的朋友来店里找我' => '同城的朋友欢迎到店看看环境。',
        '点赞收藏转发' => '觉得有用的话，欢迎支持一下。',
    ];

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
     * 人设「看完后做什么」进 prompt 时软化，避免模型照抄「咨询我」写成「私信我」。
     *
     * @param mixed $value
     */
    public static function softenDesiredActionField($value): string
    {
        if (is_array($value)) {
            $items = [];
            foreach ($value as $item) {
                $text = self::softenDesiredActionLabel(trim((string)$item));
                if ($text !== '') {
                    $items[] = $text;
                }
            }
            return implode('、', $items);
        }
        return self::softenDesiredActionLabel(trim((string)$value));
    }

    public static function softenDesiredActionLabel(string $label): string
    {
        if ($label === '') {
            return '';
        }
        $map = [
            '关注我' => '希望观众觉得内容值得持续观看（勿写点关注/关注我话术）',
            '咨询我' => '希望观众产生进一步了解的兴趣（勿写私信我，可写欢迎交流或评论区聊）',
            '买产品' => '希望观众理解产品价值（勿写购物车/下单话术，可写按需了解）',
            '到店' => '希望同城用户了解门店（勿写强硬导流，可写欢迎到店体验）',
            '先涨粉' => '希望内容获得互动（勿写点赞收藏转发三连话术）',
            '品牌曝光' => '希望留下品牌印象（结尾软收束，勿硬广）',
        ];
        return $map[$label] ?? ($label . '（结尾软收束，禁止硬导流套话）');
    }

    /** 热点/手动结尾引导句入库或拼接前软化 */
    public static function sanitizeCtaLine(string $cta): string
    {
        $cta = trim($cta);
        if ($cta === '') {
            return '';
        }
        if (isset(self::EXACT_CTA_MAP[$cta])) {
            return self::EXACT_CTA_MAP[$cta];
        }
        foreach (self::EXACT_CTA_MAP as $from => $to) {
            if (str_contains($cta, $from)) {
                $cta = str_replace($from, $to, $cta);
            }
        }
        return self::sanitizeText($cta);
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
        if ($text === '' || !self::looksLikeHardCta($text)) {
            return $text;
        }

        $cleaned = $text;
        foreach (self::replacements() as $pattern => $replace) {
            $cleaned = preg_replace($pattern, $replace, $cleaned) ?? $cleaned;
        }
        $cleaned = preg_replace('/[，,]{2,}/u', '，', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/[。.]{2,}/u', '。', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\s{2,}/u', ' ', $cleaned) ?? $cleaned;
        $cleaned = trim($cleaned, " \t\n\r\0\x0B，,。；;：:");

        if ($cleaned === '' || self::looksLikeHardCta($cleaned)) {
            return '以上内容供你参考，欢迎理性选择。';
        }
        return $cleaned;
    }

    public static function looksLikeHardCta(string $text): bool
    {
        if ($text === '') {
            return false;
        }
        return (bool)preg_match(self::detectPattern(), $text);
    }

    private static function detectPattern(): string
    {
        return '/私信我|有问题私信|赶紧私信|快来私信|点关注|点个关注|关注我|关注不迷路|下期不迷路|戳购物车|点小黄车|小黄车|购物车链接|评论区有链接|评论区链接|点赞收藏转发|点赞转发|一键三连|三连走起|加微信|加我微信|加个微信|扫码加|扫码领取|领资料|点击链接|点击下方|立即下单|赶紧下单|马上购买|立即购买/u';
    }

    /**
     * @return array<string,string>
     */
    private static function replacements(): array
    {
        return [
            '/有问题私信我|赶紧私信我|快来私信我|欢迎私信我/u' => '欢迎交流你的想法',
            '/私信我/u' => '欢迎交流',
            '/点关注|点个关注/u' => '常来看看',
            '/关注我/u' => '持续更新',
            '/下期不迷路|关注不迷路/u' => '内容会持续更新',
            '/戳购物车|点小黄车|戳小黄车/u' => '详情可进一步了解',
            '/小黄车/u' => '商品说明',
            '/评论区有链接|评论区链接/u' => '更多说明见主页介绍',
            '/点赞收藏转发/u' => '觉得有用欢迎支持',
            '/点赞转发/u' => '欢迎互动',
            '/一键三连|三连走起/u' => '欢迎互动',
            '/加微信|加我微信|加个微信/u' => '欢迎进一步了解',
            '/扫码加|扫码领取/u' => '了解更多',
            '/领资料/u' => '获取更多信息',
            '/点击下方/u' => '进一步了解',
            '/点击链接/u' => '查看介绍',
            '/赶紧下单|立即下单|马上购买|立即购买/u' => '按需了解',
        ];
    }
}