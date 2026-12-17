<?php

namespace app\common\service;

/**
 * 口播、发布和系统文案禁止医疗功效承诺、广告绝对化用语和虚假权威。
 * 生成前写入硬性约束，生成后再把漏网词替换成中性说法，尽量保住原文结构。
 */
class CopyViolationGuard
{
    public const PROMPT = '【硬性禁止·平台违规词】生成口播、标题、发布文案时，必须规避微信/小红书/快手/抖音审核风险：禁止医疗功效承诺、绝对化用语、虚假权威、贬低竞品和诱导点击。禁止：治疗、治愈、根治、疗效、药效、消炎、杀菌、抗癌、药到病除、标本兼治、包治、特效药、立即见效、永不复发、无副作用、祖传秘方、医院推荐、专家推荐、临床验证、国家级、世界级、最高级、第一品牌、销量第一、最佳、最好的、顶级、100%有效、绝对有效、永久有效、全网最低、零甲醛、无毒无害、稳赚不赔、吊打、碾压同行、完爆竞品、不看后悔、永久脱毛、躺着瘦。不要承诺治病、药效或第一名。只写护理、调理、改善、日常保养、真实体验和专业服务。';

    private const MARKER = '【硬性禁止·平台违规词】';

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
     * 追加到报告 Content.generation_rule，不覆盖已有规则。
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
        if ($text === '' || !self::looksLikeViolation($text)) {
            return $text;
        }

        $cleaned = $text;
        foreach (self::replacements() as $pattern => $replace) {
            $cleaned = preg_replace($pattern, $replace, $cleaned) ?? $cleaned;
        }
        $cleaned = preg_replace('/\s{2,}/u', ' ', $cleaned) ?? $cleaned;
        $cleaned = trim($cleaned);

        return $cleaned;
    }

    public static function looksLikeViolation(string $text): bool
    {
        if ($text === '') {
            return false;
        }
        return (bool)preg_match(self::detectPattern(), $text);
    }

    private static function detectPattern(): string
    {
        return '/药到病除|标本兼治|包治百病|永不复发|永不反弹|无副作用|无依赖|特效药|处方药|祖传秘方|祖传配方|纯中药|立即见效|马上见效|立刻见效|快速见效|三天见效|七天见效|一周见效|当天见效|立竿见影|临床试验证明|临床验证|医学证明|医院推荐|专家推荐|医生推荐|药监局批准|食药监批准|权威机构认证|权威认证|保证治愈|保证有效|保证根治|国家级|世界级|最高级|第一品牌|全国第一|行业第一|销量第一|全网第一|全国唯一|全球唯一|行业唯一|独一无二|唯一正品|最佳选择|最佳方案|最佳效果|最佳产品|最佳品牌|最好的|效果最好|质量最好|服务最好|100%有效|百分之百有效|绝对有效|永久有效|终身有效|100%纯天然|纯天然|全网最低价|全市最低价|全场最低价|史上最低价|史无前例|填补空白|驰名商标|稳赚不赔|保本保息|零风险|零甲醛|无毒无害|安全无毒|消炎止痛|抗病毒|防癌|抗癌|治癌|包治|根治|治愈|根除|断根|疗效|药效|治疗|抗炎|消炎|杀菌|抗菌|灭菌|吊打|碾压同行|完爆竞品|完爆同行|不看后悔|错过再等一年|永久脱毛|躺着瘦|丰胸|逆龄|顶级|极品|终极|速效/u';
    }

    /**
     * 长词先替换，保住口播整段，不改「第一」「保证」「最好先」这类日常说法。
     *
     * @return array<string,string>
     */
    private static function replacements(): array
    {
        return [
            '/临床试验证明|临床验证|医学证明/u' => '实际体验',
            '/医院推荐|专家推荐|医生推荐/u' => '专业建议',
            '/药监局批准|食药监批准/u' => '正规产品',
            '/权威机构认证|权威认证/u' => '正规资质',
            '/药到病除|标本兼治|包治百病|包治/u' => '日常养护',
            '/永不复发|永不反弹/u' => '日常坚持',
            '/无副作用/u' => '温和舒适',
            '/无依赖/u' => '日常护理',
            '/特效药|处方药/u' => '护理方案',
            '/祖传秘方|祖传配方/u' => '传统配方',
            '/纯中药/u' => '草本护理',
            '/立即见效|马上见效|立刻见效|快速见效|三天见效|七天见效|一周见效|当天见效|立竿见影/u' => '逐步改善',
            '/保证治愈|保证有效|保证根治/u' => '用心服务',
            '/根治|治愈|根除|断根/u' => '改善',
            '/疗效|药效/u' => '效果',
            '/治疗/u' => '调理',
            '/消炎止痛/u' => '舒缓不适',
            '/抗炎|消炎/u' => '舒缓',
            '/杀菌|抗菌|灭菌/u' => '清洁护理',
            '/抗病毒/u' => '日常防护',
            '/防癌|抗癌|治癌/u' => '日常保养',
            '/国家级(?:品牌|工艺|奖项|认证|标准|产品)?/u' => '专业',
            '/世界级(?:品牌|工艺|水平)?/u' => '专业',
            '/最高级/u' => '高品质',
            '/第一品牌|全国第一|行业第一|销量第一|全网第一/u' => '口碑之选',
            '/全国唯一|全球唯一|行业唯一|独一无二|唯一正品/u' => '有特色',
            '/最佳(?:选择|方案|效果|产品|品牌)/u' => '更适合',
            '/最好的/u' => '更合适的',
            '/效果最好|质量最好|服务最好/u' => '体验更好',
            '/100%有效|百分之百有效|绝对有效/u' => '值得体验',
            '/永久有效|终身有效/u' => '日常养护',
            '/100%纯天然|纯天然/u' => '天然成分',
            '/全网最低价|全市最低价|全场最低价|史上最低价/u' => '优惠价格',
            '/史无前例|填补空白/u' => '新选择',
            '/驰名商标/u' => '知名品牌',
            '/稳赚不赔|保本保息|零风险/u' => '理性选择',
            '/零甲醛/u' => '关注环保',
            '/无毒无害|安全无毒/u' => '日常安心',
            '/吊打/u' => '对比了解',
            '/碾压同行|完爆竞品|完爆同行/u' => '值得比较',
            '/不看后悔|错过再等一年/u' => '建议了解',
            '/永久脱毛/u' => '日常护理',
            '/躺着瘦/u' => '日常管理',
            '/丰胸/u' => '身形护理',
            '/逆龄/u' => '日常保养',
            '/顶级/u' => '优质',
            '/极品/u' => '精选',
            '/终极/u' => '优选',
            '/速效/u' => '日常',
        ];
    }
}
