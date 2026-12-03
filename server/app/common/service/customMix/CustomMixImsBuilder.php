<?php

namespace app\common\service\customMix;

use app\common\service\UploadService;

/**
 * 新闻体一镜到底。
 *
 * 一条视频整段做背景，用户写的标题按行叠在画面上。
 * 模板只决定样式和默认行数，成片行数按用户实际填写的内容重排。
 */
class CustomMixImsBuilder
{
    public const MAX_TITLE_LINES = 20;
    public const MAX_SUBTITLES = 19;
    /** @deprecated 兼容旧提示，校验用主标题/副标题分列上限 */
    public const MAX_TITLE_CHARS = 20;
    public const MAX_MAIN_TITLE_CHARS = 12;
    public const MAX_SUBTITLE_CHARS = 15;
    /** 版面上一行约容纳的视觉宽度（中文 1，半角 0.5）；成片不换行，仅用于高度估算兜底 */
    public const LINE_WRAP_VISUAL_WIDTH = 99;

    private const TITLE_FONT = 'Alibaba PuHuiTi 2.0 95 ExtraBold';
    private const SUBTITLE_FONT = 'Alibaba PuHuiTi 2.0 65 Medium';

    /**
     * @param array $template 已上架模板行（含 style_patch、titles 等）
     * @param array $input materials、speech_texts、count
     * @param callable|null $overlay function(int $w, int $h, array $rects): string 返回贴纸 URL
     */
    public static function build(array $template, array $input, string $mediaUrl, ?callable $overlay = null, string $seed = 'custom-mix'): array
    {
        $style = self::baseStyle();
        $patch = self::asArray($template['style_patch'] ?? []);
        foreach ($patch as $key => $value) {
            $style[$key] = $value;
        }
        $builder = self::asArray($template['builder'] ?? []);
        self::applyBuilderLineLayout($style, $builder);
        $titleStyle = self::asArray($builder['titleStyle'] ?? []);
        $boxKey = (string)($titleStyle['box'] ?? '');
        if (($style['titleLineMode'] ?? '') === '' && $boxKey === 'alt') {
            $style['titleLineMode'] = 'alt';
        }
        if (($style['titleBoxKey'] ?? '') === '' && $boxKey !== '') {
            $style['titleBoxKey'] = $boxKey;
        }

        $horizontal = !empty($template['horizontal']);
        $resolution = (string)($template['resolution'] ?? '1080p');
        if (!in_array($resolution, CustomMixCatalog::RESOLUTIONS, true)) {
            $resolution = '1080p';
        }
        $bgm = self::strings($template['bgm'] ?? []);
        $backgrounds = self::strings($template['background_images'] ?? []);
        $materials = self::strings($input['materials'] ?? []);
        $materialVolume = self::materialVolume($input, $style);
        $titleLines = self::titleLineSlots($input['title_lines'] ?? []);
        $count = max(1, min(20, (int)($input['count'] ?? ($template['default_count'] ?? 1))));
        $durationSec = max(0, (int)($input['duration_sec'] ?? 0));

        if (count($materials) !== 1) {
            throw new \InvalidArgumentException('一镜到底请上传 1 条视频');
        }
        if (!array_filter($titleLines, static fn($text) => $text !== '')) {
            throw new \InvalidArgumentException('请填写标题');
        }
        if (count($titleLines) > self::MAX_TITLE_LINES) {
            throw new \InvalidArgumentException('标题最多 ' . self::MAX_TITLE_LINES . ' 行');
        }
        foreach ($titleLines as $index => $text) {
            $max = $index === 0 ? self::MAX_MAIN_TITLE_CHARS : self::MAX_SUBTITLE_CHARS;
            if (self::titleCountWidth($text) > $max + 0.01) {
                $label = $index === 0 ? '主标题' : '副标题';
                throw new \InvalidArgumentException($label . '最多 ' . $max . ' 个字（英文按半角计，空格不占字数）');
            }
        }
        if ($durationSec > 180) {
            throw new \InvalidArgumentException('一镜到底的视频请控制在 180 秒以内');
        }
        foreach ($materials as $url) {
            self::assertUrl($url, '视频素材');
        }
        foreach ($bgm as $url) {
            self::assertUrl($url, '背景音乐');
        }
        foreach ($backgrounds as $url) {
            self::assertUrl($url, '背景图');
        }
        $clash = array_intersect($bgm, $materials);
        if ($clash !== []) {
            throw new \InvalidArgumentException('同一个素材不能既做背景音乐又做画面');
        }

        $posterLines = self::layoutTitleLines($titleLines, $style, $horizontal);
        // keep build() sticker path; sync 成片阶段用 renderStickerForTitles() 按最新坐标重绘
        // 分组里带上 Duration，才会走「无口播」成片。DurationAutoAdapt 让这一条视频按原速整段播完。
        $clipDuration = $durationSec > 0 ? (float)$durationSec : 30.0;
        $readTitlesEarly = array_key_exists('read_titles', $input)
            ? (int)$input['read_titles'] === 1
            : !empty($style['readTitles']);
        $groups = [[
            'GroupName' => '背景视频',
            'MediaArray' => array_values($materials),
            'SplitMode' => 'NoSplit',
            'Volume' => $materialVolume,
        ]];
        if ($readTitlesEarly) {
            // 口播决定分组结束点；禁止 DurationAutoAdapt 把整段原片倍速塞进几分钟口播
            $groups[0]['DurationAutoAdapt'] = false;
        } else {
            $groups[0]['Duration'] = $clipDuration;
            $groups[0]['DurationAutoAdapt'] = true;
        }
        $inputConfig = [];
        if ($backgrounds !== []) {
            $inputConfig['BackgroundImageArray'] = array_values($backgrounds);
        }

        $editing = [
            'MediaConfig' => ['Volume' => $materialVolume],
        ];

        $bgmVolume = (float)($style['bgmVolume'] ?? 0.2);
        $bgmStyle = (string)($style['bgmStyle'] ?? '');
        $originalOnly = !$readTitlesEarly && $materialVolume > 0.5;
        $useBgm = !$originalOnly && $bgm !== [] && $bgmVolume > 0;
        if ($useBgm) {
            $inputConfig['BackgroundMusicArray'] = array_values($bgm);
            $editing['BackgroundMusicConfig'] = ['Volume' => max(0.0, min(1.0, $bgmVolume))];
            if ($bgmStyle !== '') {
                $editing['BackgroundMusicConfig']['Style'] = $bgmStyle;
            }
        } else {
            // 关掉口播、打开原声时不要叠模板配乐，也不要让成片接口自动配乐。
            $editing['BackgroundMusicConfig'] = ['Volume' => 0];
        }
        $fill = $style['backgroundFill'] ?? ['type' => 'Blur', 'radius' => 0.1];
        if (($fill['type'] ?? 'Blur') === 'Color') {
            $editing['BackgroundImageConfig'] = ['SubType' => 'Color', 'Color' => (string)($fill['color'] ?? '#000000')];
        } else {
            $editing['BackgroundImageConfig'] = ['SubType' => 'Blur', 'Radius' => (float)($fill['radius'] ?? 0.1)];
        }

        $editing['ProcessConfig'] = [
            'SingleShotDuration' => max($clipDuration, 5),
            'AllowTransition' => false,
            'AllowVfxEffect' => false,
            'AllowFilter' => false,
        ];

        $baseW = $horizontal ? 1920 : 1080;
        $baseH = $horizontal ? 1080 : 1920;
        $shortMap = ['720p' => 720, '1080p' => 1080, '2k' => 1440, '4k' => 2160];
        $short = $shortMap[$resolution];
        $ratio = $short / min($baseW, $baseH);
        $outW = (int)round($baseW * $ratio);
        $outH = (int)round($baseH * $ratio);
        $refH = $horizontal ? 1080 : 1920;
        $scale = $outH / $refH;
        $drawLines = [];
        foreach ($posterLines as $line) {
            $line['size'] = max(16, (int)round($line['size'] * $scale));
            $line['outline'] = max(0, (int)round($line['outline'] * $scale));
            $drawLines[] = $line;
        }
        $pad = (int)round(((int)($style['titleBoxPadding'] ?? 14)) * $scale);
        $radius = (int)round(((int)($style['titleBoxRadius'] ?? 0)) * $scale);
        $readTitles = array_key_exists('read_titles', $input)
            ? (int)$input['read_titles'] === 1
            : !empty($style['readTitles']);
        $speechRate = (int)($style['readSpeechRate'] ?? $style['ttsSpeechRate'] ?? 0);
        $speechRate = max(-200, min(200, $speechRate));
        if ($speechRate > 20) {
            $speechRate = 0;
        }
        if ($readTitles) {
            $voice = self::resolveImsVoice((string)($template['voice'] ?? ''));
            // 口播挂在背景分组（纯文案）。成片时长以读完标题+副标题为准，不做服务端拉长。
            $groups[0]['SpeechTextArray'] = [self::plainTitleSpeechForTts($titleLines)];
            $groups[0]['DurationAutoAdapt'] = false;
            unset($groups[0]['Duration']);
            $speechSec = self::estimateTitleSpeechSecFloat($titleLines, $speechRate);
            // 入出点必须和口播一样长：取得比口播长，阿里云会把原片加速压进 TTS
            $playHeadSec = min($clipDuration, max(4.0, $speechSec));
            $editing['ProcessConfig']['SingleShotDuration'] = $playHeadSec;
            $editing['MediaConfig']['MediaMetaDataArray'] = [[
                'Media' => $materials[0],
                'GroupName' => '背景视频',
                'TimeRangeList' => [
                    ['In' => 0.0, 'Out' => round($playHeadSec, 3)],
                ],
            ]];
            $speechVolume = (float)($style['speechVolume'] ?? 1);
            if ($materialVolume > 0) {
                $speechVolume = max($speechVolume, 1.2);
            }
            $editing['SpeechConfig'] = [
                'Volume' => max(0.0, min(10.0, $speechVolume)),
                'Voice' => $voice,
                'SpeechRate' => $speechRate,
                'AsrConfig' => ['FontSize' => 0],
            ];
        } elseif ($clipDuration > 0) {
            $editing['MediaConfig']['MediaMetaDataArray'] = [[
                'Media' => $materials[0],
                'GroupName' => '背景视频',
                'TimeRangeList' => [
                    ['In' => 0.0, 'Out' => round($clipDuration, 3)],
                ],
            ]];
        }
        $inputConfig['MediaGroupArray'] = $groups;

        // 贴纸宽高：≤1 为相对成片画幅。横版 1920px 会被部分成片接口当成非法尺寸直接拒。
        $inputConfig['StickerArray'] = [[
            'MediaURL' => self::renderTitleSticker($outW, $outH, $drawLines, $pad, $radius, $overlay, $seed),
            'X' => 0,
            'Y' => 0,
            'Width' => 1,
            'Height' => 1,
            'Opacity' => 1,
        ]];

        if ($readTitles) {
            $clipEstimateSec = self::estimateTitleSpeechSec($titleLines, $speechRate);
        } else {
            $clipEstimateSec = $durationSec > 0 ? min(180, max(5, $durationSec)) : 30;
        }
        $maxDuration = min(180, max(5, $clipEstimateSec));

        $outputConfig = [
            'MediaURL' => $mediaUrl,
            'Count' => $count,
            'Width' => $outW,
            'Height' => $outH,
            'Video' => ['Crf' => 27],
            'MaxDuration' => $maxDuration,
        ];

        return [
            'inputConfig' => $inputConfig,
            'editingConfig' => $editing,
            'outputConfig' => $outputConfig,
            'estimatedDurationSec' => $clipEstimateSec * $count,
            'read_titles' => $readTitles ? 1 : 0,
            'width' => $outW,
            'height' => $outH,
        ];
    }

    /**
     * 按模板 + 用户行文案重绘标题贴纸（成片同步时调用，保证与后台坐标一致）。
     */
    public static function renderStickerForTitles(array $template, array $titleLines, string $seed): string
    {
        $style = self::baseStyle();
        foreach (self::asArray($template['style_patch'] ?? []) as $key => $value) {
            $style[$key] = $value;
        }
        $builder = self::asArray($template['builder'] ?? []);
        self::applyBuilderLineLayout($style, $builder);
        $titleStyle = self::asArray($builder['titleStyle'] ?? []);
        $boxKey = (string)($titleStyle['box'] ?? '');
        if (($style['titleLineMode'] ?? '') === '' && $boxKey === 'alt') {
            $style['titleLineMode'] = 'alt';
        }
        if (($style['titleBoxKey'] ?? '') === '' && $boxKey !== '') {
            $style['titleBoxKey'] = $boxKey;
        }
        $horizontal = !empty($template['horizontal']);
        $resolution = (string)($template['resolution'] ?? '1080p');
        if (!in_array($resolution, CustomMixCatalog::RESOLUTIONS, true)) {
            $resolution = '1080p';
        }
        $baseW = $horizontal ? 1920 : 1080;
        $baseH = $horizontal ? 1080 : 1920;
        $shortMap = ['720p' => 720, '1080p' => 1080, '2k' => 1440, '4k' => 2160];
        $short = $shortMap[$resolution];
        $ratio = $short / min($baseW, $baseH);
        $outW = (int)round($baseW * $ratio);
        $outH = (int)round($baseH * $ratio);
        $refH = $horizontal ? 1080 : 1920;
        $scale = $outH / $refH;
        $posterLines = self::layoutTitleLines($titleLines, $style, $horizontal);
        $drawLines = [];
        foreach ($posterLines as $line) {
            $line['size'] = max(16, (int)round($line['size'] * $scale));
            $line['outline'] = max(0, (int)round(($line['outline'] ?? 0) * $scale));
            $drawLines[] = $line;
        }
        $pad = (int)round(((int)($style['titleBoxPadding'] ?? 14)) * $scale);
        $radius = (int)round(((int)($style['titleBoxRadius'] ?? 0)) * $scale);
        return self::renderTitleSticker($outW, $outH, $drawLines, $pad, $radius, null, $seed);
    }

    /** 从模板 builder 槽位补全每行 x/y，避免仅预览接口才有坐标。 */
    private static function applyBuilderLineLayout(array &$style, array $builder): void
    {
        $titleStyle = is_array($builder['titleStyle'] ?? null) ? $builder['titleStyle'] : [];
        if (!empty($titleStyle['color'])) {
            $style['titleColor'] = (string)$titleStyle['color'];
        }
        $subtitle = is_array($builder['subtitle'] ?? null) ? $builder['subtitle'] : [];
        if (!empty($subtitle['color'])) {
            $style['subtitleColor'] = (string)$subtitle['color'];
        }
        $heads = is_array($builder['subHeads'] ?? null) ? array_values($builder['subHeads']) : [];
        if ($heads === []) {
            return;
        }
        if (!is_array($style['subHeadingFontSizes'] ?? null) || count($style['subHeadingFontSizes']) < count($heads)) {
            $style['subHeadingFontSizes'] = array_map(static function ($head) {
                return (int)(is_array($head) ? ($head['fontSize'] ?? 48) : 48);
            }, $heads);
        }
        $titleY = (float)($builder['titleY'] ?? ($style['titleY'] ?? 0.08));
        $titleX = (float)($builder['titleX'] ?? ($style['titleX'] ?? 0.5));
        $ys = [$titleY];
        $xs = [$titleX];
        foreach ($heads as $head) {
            $ys[] = (float)(is_array($head) ? ($head['y'] ?? 0.2) : 0.2);
            $xs[] = (float)(is_array($head) ? ($head['x'] ?? 0.5) : 0.5);
        }
        $style['lineYs'] = $ys;
        $style['lineXs'] = $xs;
        if (!empty($builder['titleFontSize'])) {
            $style['titleFontSize'] = (int)$builder['titleFontSize'];
        }
        if (!empty($builder['titleStyle']['fontSize'])) {
            $style['titleFontSize'] = (int)$builder['titleStyle']['fontSize'];
        }
        $style['subHeadingFontSizes'] = array_map(static function ($head) {
            return max(24, (int)(is_array($head) ? ($head['fontSize'] ?? 48) : 48));
        }, $heads);
        if (($style['titleLineMode'] ?? '') === '' && (string)($titleStyle['box'] ?? '') === 'alt') {
            $style['titleLineMode'] = 'alt';
        }
    }

    /** 口播模式预估计费/展示时长（秒），与 plainTitleSpeechForTts 文案一致。 */
    private static function estimateTitleSpeechSec(array $lines, int $speechRate): int
    {
        return (int)min(180, max(5, (int)ceil(self::estimateTitleSpeechSecFloat($lines, $speechRate))));
    }

    /** 口播秒数（浮点），用于截取原片入出点，需尽量接近真实 TTS，避免画面加速。 */
    private static function estimateTitleSpeechSecFloat(array $lines, int $speechRate): float
    {
        $plain = self::plainTitleSpeechForTts($lines);
        $chars = mb_strlen(preg_replace('/\s+/u', '', $plain) ?: $plain);
        if ($chars <= 0) {
            return 5.0;
        }
        $baseCps = 4.6;
        $rateFactor = max(0.5, 1.0 + $speechRate / 200.0);
        $sec = ($chars / $baseCps) / $rateFactor;
        return max(4.0, min(180.0, $sec));
    }

    /** 提交给 IMS 的口播：纯文本，用句号连接各行，避免 SSML 改口播驱动成片时长。 */
    private static function plainTitleSpeechForTts(array $lines): string
    {
        $parts = [];
        foreach ($lines as $line) {
            $line = trim((string)$line);
            $line = preg_replace('/[\x{1F000}-\x{1FFFF}\x{2600}-\x{27BF}\x{FE0F}\x{200D}]+/u', '', $line) ?? $line;
            $line = trim($line);
            if ($line !== '') {
                $parts[] = $line;
            }
        }
        if ($parts === []) {
            return '';
        }
        return implode('。', $parts) . '。';
    }

    /**
     * 标题行 SSML 口播：行间短停顿，不用句号硬切；末尾静音撑满视频，避免多段 10s break 发涩。
     */
    private static function paddedTitleSpeechFromLines(array $lines, int $durationSec): string
    {
        $parts = [];
        $plainPieces = [];
        foreach ($lines as $line) {
            $line = trim((string)$line);
            if ($line === '') {
                continue;
            }
            $parts[] = htmlspecialchars($line, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $plainPieces[] = $line;
        }
        if ($parts === []) {
            return '';
        }
        $lineGapMs = 450;
        $body = $parts[0];
        for ($i = 1, $n = count($parts); $i < $n; $i++) {
            $body .= '<break time="' . $lineGapMs . 'ms"/>' . $parts[$i];
        }
        $plain = implode('，', $plainPieces);
        if ($durationSec <= 0) {
            $ssml = '<speak>' . $body . '</speak>';
            return mb_strlen($ssml) <= 1000 ? $ssml : $plain;
        }
        $chars = mb_strlen(preg_replace('/\s+/u', '', $plain) ?: $plain);
        $gapSec = max(0, count($parts) - 1) * ($lineGapMs / 1000);
        $speechSec = max(1, (int)ceil($chars / 4.2) + 1 + (int)ceil($gapSec));
        $pad = $durationSec - $speechSec;
        if ($pad > 1) {
            $left = min($pad, 170);
            $body .= self::ssmlTailBreaks($left);
        }
        $ssml = '<speak>' . $body . '</speak>';
        if (mb_strlen($ssml) > 1000) {
            return $plain;
        }
        return $ssml;
    }

    /** 尾部静音：最多三段，比连续 10s break 更顺。 */
    private static function ssmlTailBreaks(int $padSec): string
    {
        if ($padSec <= 0) {
            return '';
        }
        $out = '';
        if ($padSec <= 12) {
            return '<break time="' . ($padSec * 1000) . 'ms"/>';
        }
        $chunks = min(3, (int)ceil($padSec / 12));
        $left = $padSec;
        for ($i = 0; $i < $chunks && $left > 0; $i++) {
            $chunk = (int)ceil($left / ($chunks - $i));
            $chunk = min(60, max(1, $chunk));
            $out .= '<break time="' . ($chunk * 1000) . 'ms"/>';
            $left -= $chunk;
        }
        return $out;
    }

    public static function baseStyle(): array
    {
        return [
            'singleShotDuration' => 2.5,
            'allowTransition' => true,
            'transitionDuration' => 0.4,
            'transitionList' => [],
            'useUniformTransition' => false,
            'allowVfxEffect' => true,
            'vfxProbability' => 0.6,
            'vfxFirstList' => CustomMixCatalog::VFX_SAFE_FIRST,
            'vfxOtherList' => CustomMixCatalog::VFX_SAFE_OTHER,
            'allowFilter' => false,
            'filterList' => [],
            'alignmentMode' => 'AutoSpeed',
            'imageDuration' => 2,
            'ambientVolume' => 0.12,
            'titleFont' => self::TITLE_FONT,
            'titleFontSize' => 62,
            'titleY' => 0.1,
            'titleColor' => '#FFFFFF',
            'titleOutline' => 4,
            'titleOutlineColour' => '#000000',
            'subtitleFont' => self::SUBTITLE_FONT,
            'subtitleFontSize' => 48,
            'subtitleColor' => '#FFFFFF',
            'subtitleOutline' => 3,
            'subtitleOutlineColour' => '#000000',
            'subtitleY' => 0.82,
            'highlightColor' => '#FFE24B',
            'ttsSpeechRate' => 40,
            'speechVolume' => 1,
            'bgmVolume' => 0.2,
            'backgroundFill' => ['type' => 'Blur', 'radius' => 0.1],
        ];
    }

    /**
     * 有模板坐标时，有字的行停在各自槽位，间距跟创建模板一致；多出来的行接在最后一行下面。
     * 没有模板坐标时，中间空行不留空洞。
     *
     * @return array<int, array{text:string,y:float,size:int,color:string,box:?array,outline:int,outlineColor:string,wordArt:string}>
     */
    public static function layoutTitleLines(array $texts, array $style, bool $horizontal): array
    {
        $clean = self::titleLineSlots($texts);
        $n = count($clean);
        if ($n === 0 || !array_filter($clean, static fn($text) => $text !== '')) {
            return [];
        }
        $main = max(28, (int)($style['titleFontSize'] ?? 72));
        $subSizes = is_array($style['subHeadingFontSizes'] ?? null) ? array_values($style['subHeadingFontSizes']) : [];
        $lastSub = $subSizes !== [] ? (int)end($subSizes) : (int)round($main * 0.72);
        $fallbackSub = max(24, $subSizes !== [] ? (int)$subSizes[0] : $lastSub);
        $lineYs = is_array($style['lineYs'] ?? null) ? array_values($style['lineYs']) : [];
        $lineXs = is_array($style['lineXs'] ?? null) ? array_values($style['lineXs']) : [];
        $fixedLayout = $lineYs !== [];
        $filledMap = self::compactFilledSlots($clean);
        $maxIndex = $n;
        if (!$fixedLayout && $filledMap !== []) {
            $maxIndex = max($maxIndex, max($filledMap) + 1);
        }
        $sizes = [];
        for ($i = 0; $i < $maxIndex; $i++) {
            if ($i === 0) {
                $sizes[] = $main;
                continue;
            }
            $fromTemplate = (int)($subSizes[$i - 1] ?? $lastSub);
            $sizes[] = max(24, $fromTemplate > 0 ? $fromTemplate : $fallbackSub);
        }
        $start = min(0.8, max(0.02, (float)($style['titleY'] ?? 0.08)));
        $band = 0.9 - $start;
        $refH = $horizontal ? 1080 : 1920;
        $slotN = count($sizes);
        $measure = static function (float $scale) use ($sizes, $refH, $slotN): array {
            $heights = [];
            $gaps = [];
            foreach ($sizes as $size) {
                $heights[] = $size * $scale * 1.45 / $refH;
                $gaps[] = $size * $scale * 0.35 / $refH;
            }
            $total = array_sum($heights);
            for ($i = 0; $i < $slotN - 1; $i++) {
                $total += $gaps[$i];
            }
            return [$heights, $gaps, $total];
        };
        $scale = 1.0;
        [$heights, $gaps, $total] = $measure($scale);
        if ($lineYs === [] && $total > $band && $total > 0) {
            $scale = max(28 / max($sizes), $band / $total);
            [$heights, $gaps, $total] = $measure($scale);
            if ($total > $band && $slotN > 1) {
                $share = max(0.0, ($band - array_sum($heights)) / ($slotN - 1));
                $gaps = array_fill(0, $slotN, $share);
            }
        }
        $mode = (string)($style['titleLineMode'] ?? 'solid');
        $resolvedYs = $fixedLayout
            ? self::resolveLineYPositions($n, $lineYs, $sizes, $main, $refH)
            : [];
        $slotCount = count($lineYs);
        $cursor = $start;
        $out = [];
        foreach ($clean as $i => $text) {
            if ($text === '') {
                continue;
            }
            $display = $fixedLayout ? $i : (int)($filledMap[$i] ?? $i);
            $slot = $slotCount > 0 ? min($display, $slotCount - 1) : $display;
            $look = self::lineLook($display, $mode, $style);
            $useFixedY = $fixedLayout && isset($resolvedYs[$display]);
            $size = (int)($sizes[$slot] ?? ($slot === 0 ? $main : $fallbackSub));
            $size = self::latinOpticalSize($size, $text, $main);
            if ($useFixedY) {
                $y = max(0.02, (float)$resolvedYs[$display]);
            } else {
                $size = max(24, (int)round($size * $scale));
                $y = max($cursor, $start);
            }
            if ($lineXs !== [] && isset($lineXs[$slot]) && is_numeric($lineXs[$slot])) {
                $x = (float)$lineXs[$slot];
            } elseif ($lineXs !== []) {
                $lastX = end($lineXs);
                $x = is_numeric($lastX) ? (float)$lastX : 0.5;
            } else {
                $x = 0.5;
            }
            $blockH = $fixedLayout
                ? ($size * 1.45) / $refH
                : self::lineBlockHeightNorm($text, $size, $refH, self::LINE_WRAP_VISUAL_WIDTH);
            $out[] = [
                'text' => $text,
                'x' => round(min(0.94, max(0.06, $x)), 4),
                'y' => round($y, 4),
                'size' => $size,
                'color' => $look['color'],
                'box' => $look['box'],
                'outline' => $look['outline'],
                'outlineColor' => $look['outlineColor'],
                'wordArt' => $look['wordArt'],
                'layoutFixed' => $useFixedY,
            ];
            $gap = max($gaps[$display] ?? 0, $size * 0.22 / $refH);
            $cursor = max($cursor, $y + $blockH + $gap);
            if (!$useFixedY && $cursor > 0.92) {
                break;
            }
        }
        return $out;
    }

    /**
     * 按模板槽位原 y 排布；多出来的行接在最后一行下面，间距跟模板最后两档一致。
     *
     * @param list<float|int|string> $lineYs
     * @param list<int> $sizes
     * @return list<float>
     */
    private static function resolveLineYPositions(int $lineCount, array $lineYs, array $sizes, int $main, int $refH): array
    {
        $lineCount = max(0, $lineCount);
        if ($lineCount === 0) {
            return [];
        }
        $norm = [];
        foreach ($lineYs as $y) {
            if (is_numeric($y)) {
                $norm[] = min(0.92, max(0.02, (float)$y));
            }
        }
        if ($norm === []) {
            if ($lineCount === 1) {
                return [0.08];
            }
            $step = self::subtitleStep([], $sizes, $main, $refH);
            $out = [];
            for ($i = 0; $i < $lineCount; $i++) {
                $out[] = round(0.08 + $i * $step, 4);
            }
            return $out;
        }
        $step = self::subtitleStep($norm, $sizes, $main, $refH);
        $out = [];
        $slotN = count($norm);
        for ($i = 0; $i < $lineCount; $i++) {
            if ($i < $slotN) {
                $out[] = round($norm[$i], 4);
                continue;
            }
            $out[] = round($out[$i - 1] + $step, 4);
        }
        return $out;
    }

    /**
     * 副标题之间的顶距。多出来的行按这个间距继续排，避免横版挤在一起。
     *
     * @param list<float> $norm
     * @param list<int> $sizes
     */
    private static function subtitleStep(array $norm, array $sizes, int $main, int $refH): float
    {
        $height = max(1, $refH);
        $refSize = max(24, (int)($sizes[max(0, count($sizes) - 1)] ?? ($sizes[1] ?? $main)));
        $minStep = max(0.09, ($refSize * 1.9) / $height);
        $slotN = count($norm);
        if ($slotN >= 3) {
            $subGaps = [];
            for ($g = 1; $g < $slotN - 1; $g++) {
                $subGaps[] = $norm[$g + 1] - $norm[$g];
            }
            if ($subGaps !== []) {
                return max(0.04, array_sum($subGaps) / count($subGaps));
            }
        }
        if ($slotN >= 2) {
            return max(0.04, $norm[$slotN - 1] - $norm[$slotN - 2]);
        }
        return $minStep;
    }

    /**
     * 第 N 行对第 N 个槽位；多出来的行沿用最后一个槽位的 x/字号。
     *
     * @return list<int>
     */
    private static function mapFixedLayoutSlots(int $lineCount, int $slotCount): array
    {
        if ($lineCount <= 0 || $slotCount <= 0) {
            return [];
        }
        $out = [];
        for ($i = 0; $i < $lineCount; $i++) {
            $out[] = min($i, $slotCount - 1);
        }
        return $out;
    }

    /**
     * @param list<string> $lines
     * @return array<int,int> 原下行号 => 连续展示槽位
     */
    private static function compactFilledSlots(array $lines): array
    {
        $filled = [];
        foreach ($lines as $i => $text) {
            if (trim((string)$text) !== '') {
                $filled[] = (int)$i;
            }
        }
        if ($filled === []) {
            return [];
        }
        $start = $filled[0];
        $map = [];
        foreach ($filled as $order => $i) {
            $map[$i] = $start + $order;
        }
        return $map;
    }

    private static function lineBlockHeightNorm(string $text, int $size, int $refH, float $wrapWidth): float
    {
        $rows = max(1, count(self::splitToWidth($text, $wrapWidth > 0 ? $wrapWidth : self::LINE_WRAP_VISUAL_WIDTH)));
        $lineH = $size * 1.32 / $refH;
        $inner = $size * 0.14 / $refH;
        return $rows * $lineH + max(0, $rows - 1) * $inner + ($size * 0.45 / $refH);
    }

    private static function lineLook(int $index, string $mode, array $style): array
    {
        if ($mode === 'alt') {
            $even = $index % 2 === 0;
            return [
                'color' => $even ? '#111111' : '#FFFFFF',
                'box' => ['bg' => $even ? '#FFFFFF' : '#000000', 'fg' => $even ? '#111111' : '#FFFFFF'],
                'outline' => 0,
                'outlineColor' => '#000000',
                'wordArt' => '',
            ];
        }
        $boxKey = (string)($style['titleBoxKey'] ?? '');
        $preset = CustomMixCatalog::BOX_PRESETS[$boxKey] ?? null;
        $titleColor = (string)($style['titleColor'] ?? '#FFFFFF');
        $subColor = (string)($style['subtitleColor'] ?? '');
        $color = $index === 0 ? $titleColor : ($subColor !== '' ? $subColor : $titleColor);
        if (is_array($preset)) {
            $fg = strcasecmp($color, '#FFFFFF') === 0 ? (string)$preset['fg'] : $color;
            return [
                'color' => $fg,
                'box' => ['bg' => (string)$preset['bg'], 'fg' => $fg],
                'outline' => 0,
                'outlineColor' => '#000000',
                'wordArt' => '',
            ];
        }
        return [
            'color' => $color,
            'box' => null,
            'outline' => max(0, (int)($style['titleOutline'] ?? 0)),
            'outlineColor' => (string)($style['titleOutlineColour'] ?? '#000000'),
            'wordArt' => (string)($style['titleEffectColorStyle'] ?? ''),
        ];
    }

    private static function renderTitleSticker(int $w, int $h, array $lines, int $pad, int $radius, ?callable $overlay, string $seed): string
    {
        unset($overlay, $radius);
        $file = self::drawTitlePng($w, $h, $lines, $pad, $seed);
        $relative = 'uploads/custom_mix/' . date('Ymd') . '/' . basename($file);
        $uploaded = UploadService::uploadFileToOSS($file, $relative);
        if (empty($uploaded['result'])) {
            throw new \RuntimeException($uploaded['error'] ?? '标题叠层上传失败');
        }
        $url = (string)($uploaded['url'] ?? '');
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            throw new \RuntimeException('标题叠层地址无效');
        }
        return $url;
    }

    public static function drawTitlePng(int $w, int $h, array $lines, int $pad, string $seed): string
    {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagettftext')) {
            throw new \RuntimeException('标题叠层需要图片和字体扩展');
        }
        $font = self::fontFile();
        $img = imagecreatetruecolor($w, $h);
        imagesavealpha($img, true);
        imagealphablending($img, false);
        $clear = imagecolorallocatealpha($img, 0, 0, 0, 127);
        imagefilledrectangle($img, 0, 0, $w, $h, $clear);
        imagealphablending($img, true);
        $art = [
            'white_grad' => '#FFFFFF',
            'red_grad' => '#E02020',
            'blue_grad' => '#2A62F6',
            'yellow_grad' => '#FFB000',
            'random_grad' => '#5B4BFF',
        ];
        $margin = (int)round($w * 0.04);
        $maxBlockW = max(80, $w - $margin * 2);
        $innerPadX = max(10, (int)round($pad * 1.1));
        $innerPadY = max(6, (int)round($pad * 0.55));
        $maxTextW = $maxBlockW - $innerPadX * 2;
        $minScale = 1.0;
        $planned = [];
        foreach ($lines as $line) {
            $text = (string)($line['text'] ?? '');
            if ($text === '') {
                continue;
            }
            $baseSize = max(16, (int)($line['size'] ?? 48));
            $fit = self::fitTitleRows($font, [$text], $baseSize, $maxTextW);
            $scale = $baseSize > 0 ? $fit['size'] / $baseSize : 1.0;
            if ($scale < $minScale) {
                $minScale = $scale;
            }
            $planned[] = $line + ['text' => $text, 'baseSize' => $baseSize];
        }
        foreach ($planned as $line) {
            $text = (string)$line['text'];
            $size = max(16, (int)round((int)$line['baseSize'] * $minScale));
            $rows = [$text];
            $box = is_array($line['box'] ?? null) ? $line['box'] : null;
            $fill = (string)($line['color'] ?? '#FFFFFF');
            if ($box && !empty($box['fg'])) {
                $fill = (string)$box['fg'];
            } elseif (!empty($line['wordArt']) && isset($art[$line['wordArt']])) {
                $fill = $art[$line['wordArt']];
            }
            $top = (int)round(((float)($line['y'] ?? 0)) * $h);
            $cx = min(0.94, max(0.06, (float)($line['x'] ?? 0.5)));
            $rowWidths = [];
            foreach ($rows as $row) {
                $rowWidths[] = self::measureRowWidth($font, $row, $size);
            }
            $sampleBox = imagettfbbox($size, 0, $font, '字');
            $ascent = is_array($sampleBox) ? max((int)$size, -(int)$sampleBox[7]) : $size;
            $descent = is_array($sampleBox) ? max(0, (int)$sampleBox[1]) : (int)round($size * 0.18);
            $emojiBox = self::emojiBoxSize($size);
            $glyphH = max($size, $ascent + $descent, $emojiBox);
            $lineGap = max(2, (int)round($size * 0.12));
            $textW = (int)max($rowWidths ?: [0]);
            $blockW = min($maxBlockW, $textW + $innerPadX * 2);
            $blockH = $innerPadY * 2 + count($rows) * $glyphH + max(0, count($rows) - 1) * $lineGap;
            $bx = self::clampBlockLeft((int)round($cx * $w), $blockW, $w, $margin);
            if ($top >= $h) {
                continue;
            }
            $by = $top;
            if ($box && !empty($box['bg'])) {
                [$r, $g, $b] = self::hexRgb((string)$box['bg']);
                imagefilledrectangle($img, $bx, $by, $bx + $blockW, $by + $blockH, imagecolorallocate($img, $r, $g, $b));
            }
            [$fr, $fgc, $fb] = self::hexRgb($fill);
            $fillColor = imagecolorallocate($img, $fr, $fgc, $fb);
            $outline = (int)($line['outline'] ?? 0);
            $outlineColor = null;
            if ($outline > 0 && $box === null) {
                [$or, $og, $ob] = self::hexRgb((string)($line['outlineColor'] ?? '#000000'));
                $outlineColor = imagecolorallocate($img, $or, $og, $ob);
            }
            $step = max(1, (int)round($outline / 3));
            foreach ($rows as $ri => $row) {
                $thisW = (int)($rowWidths[$ri] ?? $textW);
                $x = $bx + (int)round(($blockW - $thisW) / 2);
                $rowTop = $by + $innerPadY + $ri * ($glyphH + $lineGap);
                self::paintTitleRow($img, $font, $row, $size, $x, $rowTop, $glyphH, $ascent, $fillColor, $outlineColor, $step);
            }
        }
        $dir = runtime_path() . 'custom_mix';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $file = $dir . DIRECTORY_SEPARATOR . md5($seed . json_encode($lines, JSON_UNESCAPED_UNICODE)) . '.png';
        imagepng($img, $file);
        imagedestroy($img);
        return $file;
    }

    /**
     * 量字宽：GD 对部分中文 TTC 会偏短，和估算取较大值，避免色块比字窄。
     *
     * @param array<int,int>|false $bbox
     */
    private static function measureGlyphWidth($bbox, string $text, int $size): int
    {
        $fromBox = 0;
        if (is_array($bbox)) {
            $fromBox = (int)abs($bbox[2] - $bbox[0]);
        }
        $visual = self::visualWidth($text);
        $fromChars = (int)ceil($visual * $size * 1.08);
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $count = count($chars);
        $mostlyLatin = $count > 0 && $visual <= $count * 0.65;
        if ($mostlyLatin && $fromBox > 0) {
            return $fromBox;
        }
        return max($fromBox, $fromChars);
    }

    /**
     * 始终单行：过长只缩字，不换行，色块跟着字宽走。
     *
     * @param list<string> $rows
     * @return array{rows:list<string>,size:int,widths:list<int>}
     */
    private static function fitTitleRows(string $font, array $rows, int $size, int $maxTextW): array
    {
        $maxTextW = max(40, $maxTextW);
        $size = max(14, $size);
        $text = trim(implode('', $rows));
        $rows = [$text !== '' ? $text : implode('', $rows)];
        $measure = static function (int $sz, array $lines) use ($font): array {
            $widths = [];
            foreach ($lines as $row) {
                $widths[] = self::measureRowWidth($font, $row, $sz);
            }
            return $widths;
        };
        $widths = $measure($size, $rows);
        while (max($widths ?: [0]) > $maxTextW && $size > 14) {
            $size -= 2;
            $widths = $measure($size, $rows);
        }
        return ['rows' => array_values($rows), 'size' => $size, 'widths' => $widths];
    }

    private static function clampBlockLeft(int $centerX, int $blockW, int $canvasW, int $margin): int
    {
        $left = (int)round($centerX - $blockW / 2);
        $maxLeft = $canvasW - $margin - $blockW;
        if ($maxLeft < $margin) {
            return max(0, $margin);
        }
        return max($margin, min($left, $maxLeft));
    }

    private static function emojiBoxSize(int $size): int
    {
        return max(16, (int)round($size * 1.12));
    }

    private static function measureRowWidth(string $font, string $text, int $size): int
    {
        $emojiBox = self::emojiBoxSize($size);
        $width = 0;
        foreach (self::tokenizeTitleRun($text) as $token) {
            if (($token['type'] ?? '') === 'emoji') {
                $width += $emojiBox;
                continue;
            }
            $piece = (string)($token['text'] ?? '');
            if ($piece === '') {
                continue;
            }
            $bbox = imagettfbbox($size, 0, $font, $piece);
            $width += self::measureGlyphWidth($bbox, $piece, $size);
        }
        return max(1, $width);
    }

    /**
     * @param \GdImage|resource $img
     */
    private static function paintTitleRow($img, string $font, string $text, int $size, int $x, int $rowTop, int $glyphH, int $ascent, $fillColor, $outlineColor, int $step): void
    {
        $emojiBox = self::emojiBoxSize($size);
        $cursor = $x;
        foreach (self::tokenizeTitleRun($text) as $token) {
            if (($token['type'] ?? '') === 'emoji') {
                $png = self::emojiPngFile((string)($token['text'] ?? ''));
                if ($png !== null) {
                    $ey = $rowTop + (int)round(($glyphH - $emojiBox) / 2);
                    self::blitEmojiPng($img, $png, $cursor, $ey, $emojiBox);
                }
                $cursor += $emojiBox;
                continue;
            }
            $piece = (string)($token['text'] ?? '');
            if ($piece === '') {
                continue;
            }
            $bbox = imagettfbbox($size, 0, $font, $piece);
            $thisW = self::measureGlyphWidth($bbox, $piece, $size);
            $bboxLeft = is_array($bbox) ? (int)$bbox[0] : 0;
            $rowAscent = is_array($bbox) ? max(1, -(int)$bbox[7]) : $ascent;
            $baseline = $rowTop + $rowAscent;
            $drawX = $cursor - $bboxLeft;
            if ($outlineColor !== null) {
                foreach ([[-$step, 0], [$step, 0], [0, -$step], [0, $step]] as $delta) {
                    imagettftext($img, $size, 0, $drawX + $delta[0], $baseline + $delta[1], $outlineColor, $font, $piece);
                }
            }
            imagettftext($img, $size, 0, $drawX, $baseline, $fillColor, $font, $piece);
            $cursor += $thisW;
        }
    }

    /**
     * @return list<array{type:string,text:string}>
     */
    private static function tokenizeTitleRun(string $text): array
    {
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [];
        $buf = '';
        $n = count($chars);
        for ($i = 0; $i < $n; ) {
            $cp = mb_ord($chars[$i]);
            if (self::isEmojiCodepoint($cp)) {
                if ($buf !== '') {
                    $out[] = ['type' => 'text', 'text' => $buf];
                    $buf = '';
                }
                $emoji = $chars[$i];
                $i++;
                while ($i < $n) {
                    $next = mb_ord($chars[$i]);
                    if ($next === 0x200D || $next === 0xFE0F || $next === 0x20E3
                        || ($next >= 0x1F3FB && $next <= 0x1F3FF)
                        || ($next >= 0xE0020 && $next <= 0xE007F)
                        || self::isEmojiCodepoint($next)) {
                        $emoji .= $chars[$i];
                        $i++;
                        continue;
                    }
                    break;
                }
                $out[] = ['type' => 'emoji', 'text' => $emoji];
                continue;
            }
            $buf .= $chars[$i];
            $i++;
        }
        if ($buf !== '') {
            $out[] = ['type' => 'text', 'text' => $buf];
        }
        return $out;
    }

    private static function isEmojiCodepoint(int $cp): bool
    {
        return ($cp >= 0x1F300 && $cp <= 0x1FAFF)
            || ($cp >= 0x1F000 && $cp <= 0x1F0FF)
            || ($cp >= 0x1F1E6 && $cp <= 0x1F1FF)
            || ($cp >= 0x2600 && $cp <= 0x27BF)
            || ($cp >= 0x2300 && $cp <= 0x23FF)
            || ($cp >= 0x2B50 && $cp <= 0x2B55)
            || $cp === 0x00A9 || $cp === 0x00AE || $cp === 0x2122 || $cp === 0x2139;
    }

    private static function emojiPngFile(string $emoji): ?string
    {
        static $memo = [];
        $keys = self::twemojiKeys($emoji);
        if ($keys === []) {
            return null;
        }
        $memoKey = $keys[0];
        if (array_key_exists($memoKey, $memo)) {
            $hit = $memo[$memoKey];
            return $hit !== '' ? $hit : null;
        }
        $dir = rtrim((string)runtime_path(), '/\\') . DIRECTORY_SEPARATOR . 'custom_mix' . DIRECTORY_SEPARATOR . 'emoji';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        foreach ($keys as $key) {
            if (!preg_match('/^[0-9a-f][0-9a-f-]*$/', $key)) {
                continue;
            }
            $local = $dir . DIRECTORY_SEPARATOR . $key . '.png';
            if (is_file($local) && filesize($local) > 32) {
                $memo[$memoKey] = $local;
                return $local;
            }
            foreach ([
                'https://cdnjs.cloudflare.com/ajax/libs/twemoji/14.0.2/72x72/' . $key . '.png',
                'https://cdn.jsdelivr.net/gh/twitter/twemoji@14.0.2/assets/72x72/' . $key . '.png',
            ] as $url) {
                $bin = self::httpGetBinary($url);
                if ($bin !== null && strncmp($bin, "\x89PNG", 4) === 0) {
                    file_put_contents($local, $bin);
                    $memo[$memoKey] = $local;
                    return $local;
                }
            }
        }
        $memo[$memoKey] = '';
        return null;
    }

    /**
     * @return list<string>
     */
    private static function twemojiKeys(string $emoji): array
    {
        $full = [];
        $stripped = [];
        foreach (preg_split('//u', $emoji, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
            $cp = mb_ord($ch);
            $hex = strtolower(dechex($cp));
            $full[] = $hex;
            if ($cp !== 0xFE0F) {
                $stripped[] = $hex;
            }
        }
        $keys = [];
        if ($full !== []) {
            $keys[] = implode('-', $full);
        }
        $alt = implode('-', $stripped);
        if ($alt !== '' && $alt !== ($keys[0] ?? '')) {
            $keys[] = $alt;
        }
        return $keys;
    }

    private static function httpGetBinary(string $url): ?string
    {
        $header = "User-Agent: imai-custom-mix\r\n";
        $ctx = stream_context_create([
            'http' => ['timeout' => 5, 'follow_location' => 1, 'header' => $header],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $bin = @file_get_contents($url, false, $ctx);
        if (is_string($bin) && $bin !== '') {
            return $bin;
        }
        if (!function_exists('curl_init')) {
            return null;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_USERAGENT => 'imai-custom-mix',
        ]);
        $bin = curl_exec($ch);
        curl_close($ch);
        return is_string($bin) && $bin !== '' ? $bin : null;
    }

    /**
     * @param \GdImage|resource $canvas
     */
    private static function blitEmojiPng($canvas, string $png, int $x, int $y, int $box): void
    {
        $src = @imagecreatefrompng($png);
        if ($src === false) {
            return;
        }
        imagealphablending($canvas, true);
        imagesavealpha($canvas, true);
        imagecopyresampled($canvas, $src, $x, $y, 0, 0, $box, $box, imagesx($src), imagesy($src));
        imagedestroy($src);
    }

    private static function fontFile(): string
    {
        $root = rtrim(root_path(), '/\\');
        $candidates = [
            $root . DIRECTORY_SEPARATOR . 'extend' . DIRECTORY_SEPARATOR . 'font' . DIRECTORY_SEPARATOR . 'wqy-microhei.ttc',
        ];
        $windir = getenv('WINDIR') ?: '';
        if ($windir !== '') {
            $candidates[] = $windir . '\\Fonts\\msyhbd.ttc';
            $candidates[] = $windir . '\\Fonts\\msyh.ttc';
            $candidates[] = $windir . '\\Fonts\\simhei.ttf';
            $candidates[] = $windir . '\\Fonts\\simsun.ttc';
        }
        $candidates = array_merge($candidates, [
            '/usr/share/fonts/wqy-microhei/wqy-microhei.ttc',
            '/usr/share/fonts/opentype/noto/NotoSansCJK-Bold.ttc',
            '/usr/share/fonts/noto-cjk/NotoSansCJK-Bold.ttc',
            '/usr/share/fonts/truetype/noto/NotoSansCJK-Bold.ttc',
            '/usr/share/fonts/truetype/wqy/wqy-microhei.ttc',
            '/usr/share/fonts/truetype/droid/DroidSansFallbackFull.ttf',
        ]);
        foreach ($candidates as $path) {
            if (!self::pathAllowed($path) || !@is_file($path)) {
                continue;
            }
            return $path;
        }
        throw new \RuntimeException('服务器缺少中文字体，无法把标题叠到视频上');
    }

    private static function pathAllowed(string $path): bool
    {
        $basedir = (string)ini_get('open_basedir');
        if ($basedir === '') {
            return true;
        }
        $path = str_replace('\\', '/', $path);
        foreach (explode(PATH_SEPARATOR, $basedir) as $dir) {
            $dir = rtrim(str_replace('\\', '/', $dir), '/');
            if ($dir !== '' && ($path === $dir || str_starts_with($path, $dir . '/'))) {
                return true;
            }
        }
        return false;
    }

    private static function materialVolume(array $input, array $style): float
    {
        $keep = array_key_exists('keep_original_audio', $input)
            ? (int)$input['keep_original_audio'] === 1
            : null;
        if ($keep === false) {
            return 0.0;
        }
        $readTitles = array_key_exists('read_titles', $input)
            ? (int)$input['read_titles'] === 1
            : !empty($style['readTitles']);
        $ambient = max(0.0, min(1.0, (float)($style['ambientVolume'] ?? 0.2)));
        if ($readTitles) {
            return $ambient;
        }
        return $keep === true ? 1.0 : $ambient;
    }

    private static function overlayUrl(int $w, int $h, array $rects, ?callable $overlay, string $seed): string
    {
        if ($overlay) {
            return (string)$overlay($w, $h, $rects);
        }
        if (!function_exists('imagecreatetruecolor')) {
            throw new \RuntimeException('标题底色块需要图片扩展');
        }
        $img = imagecreatetruecolor($w, $h);
        imagesavealpha($img, true);
        imagealphablending($img, false);
        $clear = imagecolorallocatealpha($img, 0, 0, 0, 127);
        imagefilledrectangle($img, 0, 0, $w, $h, $clear);
        imagealphablending($img, true);
        foreach ($rects as $rect) {
            [$r, $g, $b] = self::hexRgb((string)$rect['color']);
            $color = imagecolorallocate($img, $r, $g, $b);
            imagefilledrectangle(
                $img,
                (int)$rect['x'],
                (int)$rect['y'],
                (int)$rect['x'] + (int)$rect['w'],
                (int)$rect['y'] + (int)$rect['h'],
                $color
            );
        }
        $dir = runtime_path() . 'custom_mix';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $file = $dir . DIRECTORY_SEPARATOR . md5($seed . json_encode($rects)) . '.png';
        imagepng($img, $file);
        imagedestroy($img);
        $relative = 'uploads/custom_mix/' . date('Ymd') . '/' . basename($file);
        $uploaded = UploadService::uploadFileToOSS($file, $relative);
        if (empty($uploaded['result'])) {
            throw new \RuntimeException($uploaded['error'] ?? '标题底色块上传失败');
        }
        $url = (string)($uploaded['url'] ?? '');
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            throw new \RuntimeException('标题底色块地址无效');
        }
        return $url;
    }

    private static function hexRgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) !== 6) {
            return [0, 0, 0];
        }
        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    }

    public static function visualWidth(string $text): float
    {
        $w = 0.0;
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($chars as $ch) {
            $code = mb_ord($ch);
            $w += $code < 0x2E80 ? 0.5 : 1;
        }
        return $w;
    }

    private static function isMostlyLatin(string $text): bool
    {
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $count = count($chars);
        if ($count === 0) {
            return false;
        }
        return self::visualWidth($text) <= $count * 0.65;
    }

    /** 中文黑体下英文字面偏小；副标题再按模板字号会看不清。 */
    private static function latinOpticalSize(int $size, string $text, int $titleSize): int
    {
        $size = max(16, $size);
        $titleSize = max($size, $titleSize);
        if (!self::isMostlyLatin($text) || $size >= $titleSize) {
            return $size;
        }
        $face = 1.55;
        try {
            $font = self::fontFile();
            if ($font !== '' && function_exists('imagettfbbox')) {
                $face = self::latinFaceScale($font);
            }
        } catch (\Throwable $e) {
            $face = 1.55;
        }
        $boosted = (int)round($size * $face);
        $floor = (int)round($titleSize * 0.72);
        return max($size, min($titleSize, max($boosted, $floor)));
    }

    private static function latinFaceScale(string $font): float
    {
        static $cached = null;
        if (is_float($cached)) {
            return $cached;
        }
        $probe = 48;
        $cjk = @imagettfbbox($probe, 0, $font, '字');
        $lat = @imagettfbbox($probe, 0, $font, 'Hg');
        $cjkH = is_array($cjk) ? abs((int)$cjk[7] - (int)$cjk[1]) : $probe;
        $latH = is_array($lat) ? abs((int)$lat[7] - (int)$lat[1]) : $probe;
        $cached = $latH > 0 ? min(1.8, max(1.0, $cjkH / $latH)) : 1.55;
        return $cached;
    }

    /** 标题字数：空格不占额度，英文按半角 0.5。 */
    public static function titleCountWidth(string $text): float
    {
        $w = 0.0;
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($chars as $ch) {
            if ($ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r") {
                continue;
            }
            $code = mb_ord($ch);
            $w += $code < 0x2E80 ? 0.5 : 1;
        }
        return $w;
    }

    public static function estimateSeconds(string $text): float
    {
        preg_match_all('/\p{Han}/u', $text, $cjk);
        $cjkCount = count($cjk[0]);
        $rest = preg_replace('/\p{Han}/u', ' ', $text) ?? '';
        preg_match_all("/[A-Za-z0-9']+/", $rest, $latin);
        $latinCount = count($latin[0]);
        if ($cjkCount === 0 && $latinCount === 0) {
            return 0;
        }
        return max(0.6, round($cjkCount / 5.5 + $latinCount / 2.6, 2));
    }

    public static function splitSentences(string $text, float $maxWidth): array
    {
        $max = $maxWidth > 0 ? $maxWidth : 60;
        $min = min(14, $max * 0.35);
        $text = str_replace("\r", '', $text);
        $parts = preg_split('/(?<=[。！？；!?])|(?<=\.)\s+/u', $text) ?: [];
        $raw = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part !== '') {
                $raw[] = $part;
            }
        }
        $sized = [];
        foreach ($raw as $sentence) {
            if (self::visualWidth($sentence) > $max) {
                foreach (self::splitToWidth($sentence, $max) as $piece) {
                    $sized[] = $piece;
                }
            } else {
                $sized[] = $sentence;
            }
        }
        $out = [];
        foreach ($sized as $piece) {
            $last = $out[count($out) - 1] ?? null;
            $sentenceEnd = $last !== null && preg_match('/[.。!！?？;；]$/u', $last);
            if ($last !== null && !$sentenceEnd && self::visualWidth($last) < $min && self::visualWidth($last) + self::visualWidth($piece) <= $max) {
                $out[count($out) - 1] = $last . $piece;
            } else {
                $out[] = $piece;
            }
        }
        return $out !== [] ? $out : [trim($text)];
    }

    private static function splitToWidth(string $text, float $maxWidth): array
    {
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $lines = [];
        $cur = '';
        foreach ($chars as $ch) {
            if ($cur !== '' && self::visualWidth($cur . $ch) > $maxWidth) {
                $lines[] = $cur;
                $cur = $ch;
            } else {
                $cur .= $ch;
            }
        }
        if ($cur !== '') {
            $lines[] = $cur;
        }
        return $lines;
    }

    private static function pickN(array $pool, int $n, callable $rng): array
    {
        $items = array_values($pool);
        $count = count($items);
        for ($i = $count - 1; $i > 0; $i--) {
            $j = (int)floor($rng() * ($i + 1));
            [$items[$i], $items[$j]] = [$items[$j], $items[$i]];
        }
        return array_slice($items, 0, min($n, $count));
    }

    private static function dropBrightening(array $list, array $fallback): array
    {
        $safe = array_values(array_filter($list, static function ($id) {
            return !in_array($id, CustomMixCatalog::VFX_BRIGHTENING, true);
        }));
        return $safe !== [] ? $safe : $fallback;
    }

    private static function groupsHaveSpeech(array $groups): bool
    {
        foreach ($groups as $group) {
            if (!empty($group['SpeechTextArray'])) {
                return true;
            }
        }
        return false;
    }

    private static function rng(string $seed): callable
    {
        $state = crc32($seed) ?: 1;
        return static function () use (&$state): float {
            $state = (1103515245 * $state + 12345) & 0x7fffffff;
            return $state / 2147483647;
        };
    }

    private static function clampY($y): float
    {
        $y = (float)$y;
        if ($y < 0 || $y > 0.95) {
            throw new \InvalidArgumentException('标题或字幕位置要在 0 到 0.95 之间');
        }
        return round($y, 4);
    }

    /**
     * 一键成片只认 CosyVoice / 智语音色（longcheng_v2、zhimiao_emo 等）。
     * Ethan、Cherry 等千问 TTS 不能进下拉，也不能提交成片。
     */
    public static function isImsVoice(string $voice): bool
    {
        return preg_match('/^(long|loong|zhi)[a-z0-9_]*$/i', trim($voice)) === 1;
    }

    private static function resolveImsVoice(string $voice): string
    {
        $voice = trim($voice);
        return self::isImsVoice($voice) ? $voice : 'longcheng_v2';
    }

    private static function assertUrl(string $url, string $label): void
    {
        if (!preg_match('#^https?://#i', $url)) {
            throw new \InvalidArgumentException($label . '地址不合法');
        }
    }

    /** 保留中间空行，只去掉末尾空白，避免副标题顶到主标题位置。 */
    private static function titleLineSlots($value): array
    {
        $list = self::asArray($value);
        $out = [];
        foreach ($list as $item) {
            $out[] = trim((string)$item);
        }
        while ($out !== [] && end($out) === '') {
            array_pop($out);
        }
        return array_slice($out, 0, self::MAX_TITLE_LINES);
    }

    private static function strings($value): array
    {
        $list = self::asArray($value);
        $out = [];
        foreach ($list as $item) {
            $item = trim((string)$item);
            if ($item !== '') {
                $out[] = $item;
            }
        }
        return $out;
    }

    private static function asArray($value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }
}
