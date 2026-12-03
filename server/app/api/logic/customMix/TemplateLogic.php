<?php

namespace app\api\logic\customMix;

use app\api\logic\ApiLogic;
use app\common\model\customMix\CustomMixTemplate;
use app\common\service\customMix\CustomMixImsBuilder;

class TemplateLogic extends ApiLogic
{
    public static function lists(): array
    {
        $rows = CustomMixTemplate::where('status', 1)
            ->order('sort', 'desc')
            ->order('id', 'desc')
            ->select()
            ->toArray();
        return array_map([self::class, 'summary'], $rows);
    }

    public static function detail(int $id): bool
    {
        $row = CustomMixTemplate::where('id', $id)->where('status', 1)->find();
        if ($row === null) {
            self::setError('模板不存在或已下架');
            return false;
        }
        self::$returnData = self::summary($row->toArray());
        return true;
    }

    public static function summary(array $row): array
    {
        return [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'horizontal' => (int)$row['horizontal'],
            'resolution' => (string)$row['resolution'],
            'titles' => array_values((array)($row['titles'] ?? [])),
            'sub_titles' => array_values((array)($row['sub_titles'] ?? [])),
            'default_count' => (int)$row['default_count'],
            'has_bgm' => !empty($row['bgm']),
            'read_titles' => self::templateReadsTitles($row) ? 1 : 0,
            'preview' => self::buildPreview($row),
        ];
    }

    public static function buildPreview(array $row): array
    {
        return self::previewFromTemplate($row);
    }

    private static function templateReadsTitles(array $row): bool
    {
        $builder = is_array($row['builder'] ?? null) ? $row['builder'] : [];
        if (array_key_exists('readTitles', $builder)) {
            return $builder['readTitles'] === true || (string)$builder['readTitles'] === '1';
        }
        $style = is_array($row['style_patch'] ?? null) ? $row['style_patch'] : [];
        return !empty($style['readTitles']);
    }

    /**
     * 小程序预览跟随后台当前模板，不使用旧的预览快照。
     * 样式以 builder 为准，没有 builder 时回退 style_patch。
     */
    private static function previewFromTemplate(array $row): array
    {
        $preview = is_array($row['preview'] ?? null) ? $row['preview'] : [];
        $builder = is_array($row['builder'] ?? null) ? $row['builder'] : [];
        $style = is_array($row['style_patch'] ?? null) ? $row['style_patch'] : [];
        $titleStyle = is_array($builder['titleStyle'] ?? null) ? $builder['titleStyle'] : [];
        $subtitle = is_array($builder['subtitle'] ?? null) ? $builder['subtitle'] : [];
        $alt = (string)($titleStyle['box'] ?? '') === 'alt';
        $titleBox = $alt
            ? ['bg' => '#FFFFFF', 'fg' => '#111111']
            : self::snapBox($titleStyle);
        if ($titleBox === null && !empty($style['titleBoxColor'])) {
            $titleBox = [
                'bg' => (string)$style['titleBoxColor'],
                'fg' => (string)($style['titleColor'] ?? '#FFFFFF'),
            ];
        }

        $titles = array_values(array_filter(array_map('strval', (array)($row['titles'] ?? [])), static function ($text) {
            return trim($text) !== '';
        }));
        $titleTexts = is_array($builder['titleTexts'] ?? null) ? $builder['titleTexts'] : [];
        $preview['titleText'] = $titles[0] ?? (trim((string)($titleTexts[0] ?? '')) !== '' ? (string)$titleTexts[0] : (string)($preview['titleText'] ?? '标题示例'));
        $preview['titleY'] = self::num($builder['titleY'] ?? ($style['titleY'] ?? ($preview['titleY'] ?? 0.09)), 0.09);
        $preview['titleSize'] = self::num($titleStyle['fontSize'] ?? ($style['titleFontSize'] ?? ($preview['titleSize'] ?? 72)), 72);
        $preview['titleColor'] = $alt
            ? '#111111'
            : (string)($titleStyle['color'] ?? ($style['titleColor'] ?? ($preview['titleColor'] ?? '#FFFFFF')));
        $preview['titleOutline'] = (int)self::num($titleStyle['outline'] ?? ($style['titleOutline'] ?? 0), 0);
        $preview['titleOutlineColor'] = (string)($titleStyle['outlineColor'] ?? ($style['titleOutlineColour'] ?? '#000000'));
        $preview['titleWordArt'] = (string)($titleStyle['wordArt'] ?? ($style['titleEffectColorStyle'] ?? ''));
        $preview['titleBox'] = $titleBox;

        $preview['subTitles'] = self::subTitles($row, $builder, $style, $titleStyle, $titleBox, $alt);

        $subtitleBox = self::snapBox($subtitle);
        if ($subtitleBox === null && !empty($style['subtitleBoxColor'])) {
            $subtitleBox = [
                'bg' => (string)$style['subtitleBoxColor'],
                'fg' => (string)($style['subtitleColor'] ?? '#FFFFFF'),
            ];
        }
        $preview['subtitleY'] = self::num($subtitle['y'] ?? ($style['subtitleY'] ?? ($preview['subtitleY'] ?? 0.82)), 0.82);
        $preview['subtitleSize'] = self::num($subtitle['fontSize'] ?? ($style['subtitleFontSize'] ?? ($preview['subtitleSize'] ?? 48)), 48);
        $preview['subtitleColor'] = (string)($subtitle['color'] ?? ($style['subtitleColor'] ?? ($preview['subtitleColor'] ?? '#FFFFFF')));
        $preview['subtitleOutline'] = (int)self::num($subtitle['outline'] ?? ($style['subtitleOutline'] ?? 0), 0);
        $preview['subtitleOutlineColor'] = (string)($subtitle['outlineColor'] ?? ($style['subtitleOutlineColour'] ?? '#000000'));
        $preview['subtitleWordArt'] = (string)($subtitle['wordArt'] ?? ($style['subtitleEffectColorStyle'] ?? ''));
        $preview['subtitleBox'] = $subtitleBox;
        $preview['bg'] = self::previewBg($row, $builder, $style, (string)($preview['bg'] ?? ''));
        $preview['horizontal'] = (int)($row['horizontal'] ?? 0) === 1;
        $lineStyle = $style;
        $lineStyle['titleLineMode'] = (string)($style['titleLineMode'] ?? ($alt ? 'alt' : 'solid'));
        $lineStyle['titleBoxKey'] = (string)($style['titleBoxKey'] ?? ($titleStyle['box'] ?? ''));
        $lineStyle['titleFontSize'] = $preview['titleSize'];
        $lineStyle['titleY'] = $preview['titleY'];
        $lineStyle['titleColor'] = (string)($titleStyle['color'] ?? ($style['titleColor'] ?? '#FFFFFF'));
        $lineStyle['subtitleColor'] = (string)($subtitle['color'] ?? ($style['subtitleColor'] ?? ($lineStyle['titleColor'] ?? '#FFFFFF')));
        $lineStyle['titleOutline'] = $preview['titleOutline'];
        $lineStyle['titleOutlineColour'] = $preview['titleOutlineColor'];
        $lineStyle['titleEffectColorStyle'] = $preview['titleWordArt'];
        $lineTexts = self::previewLineTexts($row, $builder, $titles, (string)$preview['titleText']);
        self::fillLineLayout($lineStyle, $builder, $preview);
        $preview['titleLineMode'] = $lineStyle['titleLineMode'];
        $preview['lineYs'] = $lineStyle['lineYs'] ?? ($preview['lineYs'] ?? null);
        $preview['lineXs'] = $lineStyle['lineXs'] ?? ($preview['lineXs'] ?? null);
        $preview['subHeadingFontSizes'] = $lineStyle['subHeadingFontSizes'] ?? ($preview['subHeadingFontSizes'] ?? null);
        $preview['titleLines'] = CustomMixImsBuilder::layoutTitleLines($lineTexts, $lineStyle, $preview['horizontal']);
        return $preview;
    }

    /**
     * 预览行数跟后台配置的标题槽位走。没填预览文案时仍保留「副标题N」，避免用户端只剩主标题。
     *
     * @param array<int, string> $titles
     * @return array<int, string>
     */
    private static function previewLineTexts(array $row, array $builder, array $titles, string $titleText): array
    {
        $lineTexts = $titles !== [] ? $titles : [$titleText !== '' ? $titleText : '标题示例'];
        if (count($lineTexts) > 1) {
            return $lineTexts;
        }
        $saved = array_values((array)($row['sub_titles'] ?? []));
        $drafts = is_array($builder['subTitleTexts'] ?? null) ? array_values($builder['subTitleTexts']) : [];
        $heads = is_array($builder['subHeads'] ?? null) ? array_values($builder['subHeads']) : [];
        $count = max(count($saved), count($drafts), count($heads));
        for ($i = 0; $i < $count && $i < CustomMixImsBuilder::MAX_SUBTITLES; $i++) {
            $text = trim((string)($saved[$i] ?? ''));
            if ($text === '') {
                $text = trim((string)($drafts[$i] ?? ''));
            }
            $lineTexts[] = $text !== '' ? $text : ('副标题' . ($i + 1));
        }
        return $lineTexts;
    }

    private static function fillLineLayout(array &$style, array $builder, array $preview): void
    {
        $heads = is_array($builder['subHeads'] ?? null) ? array_values($builder['subHeads']) : [];
        if ($heads === []) {
            return;
        }
        if (!is_array($style['subHeadingFontSizes'] ?? null) || count($style['subHeadingFontSizes']) < count($heads)) {
            $style['subHeadingFontSizes'] = array_map(static function ($head) {
                return (int)(is_array($head) ? ($head['fontSize'] ?? 48) : 48);
            }, $heads);
        }
        $ys = [(float)($builder['titleY'] ?? ($preview['titleY'] ?? 0.08))];
        $xs = [(float)($builder['titleX'] ?? 0.5)];
        foreach ($heads as $head) {
            $ys[] = (float)(is_array($head) ? ($head['y'] ?? 0.2) : 0.2);
            $xs[] = (float)(is_array($head) ? ($head['x'] ?? 0.5) : 0.5);
        }
        $style['lineYs'] = $ys;
        $style['lineXs'] = $xs;
    }

    private static function subTitles(array $row, array $builder, array $style, array $titleStyle, ?array $titleBox, bool $alt): array
    {
        $saved = array_values((array)($row['sub_titles'] ?? []));
        $texts = is_array($builder['subTitleTexts'] ?? null) ? $builder['subTitleTexts'] : [];
        $heads = is_array($builder['subHeads'] ?? null) ? array_values($builder['subHeads']) : [];
        if ($heads === [] && !empty($style['subHeadingYs']) && is_array($style['subHeadingYs'])) {
            $sizes = is_array($style['subHeadingFontSizes'] ?? null) ? $style['subHeadingFontSizes'] : [];
            foreach ($style['subHeadingYs'] as $index => $y) {
                $heads[] = ['y' => $y, 'fontSize' => $sizes[$index] ?? 48];
            }
        }
        $altBg = ['#000000', '#FFFFFF', '#000000'];
        $altFg = ['#FFFFFF', '#111111', '#FFFFFF'];
        $boxColors = is_array($style['subHeadingBoxColors'] ?? null) ? $style['subHeadingBoxColors'] : [];
        $fontColors = is_array($style['subHeadingColors'] ?? null) ? $style['subHeadingColors'] : [];
        $subtitle = is_array($builder['subtitle'] ?? null) ? $builder['subtitle'] : [];
        $subColor = (string)($subtitle['color'] ?? ($style['subtitleColor'] ?? ($titleStyle['color'] ?? '#FFFFFF')));
        $list = [];
        foreach ($heads as $index => $head) {
            if (!is_array($head)) {
                continue;
            }
            $text = trim((string)($saved[$index] ?? ($texts[$index] ?? '')));
            if ($text === '') {
                $text = '副标题' . ($index + 1);
            }
            if ($alt) {
                $box = ['bg' => $altBg[$index % 3], 'fg' => $altFg[$index % 3]];
            } elseif (!empty($boxColors[$index])) {
                $box = ['bg' => (string)$boxColors[$index], 'fg' => (string)($fontColors[$index] ?? $subColor)];
            } elseif (is_array($titleBox)) {
                $fg = strcasecmp($subColor, '#FFFFFF') === 0 ? (string)($titleBox['fg'] ?? $subColor) : $subColor;
                $box = ['bg' => (string)$titleBox['bg'], 'fg' => $fg];
            } else {
                $box = null;
            }
            $list[] = [
                'text' => $text,
                'y' => self::num($head['y'] ?? 0.2, 0.2),
                'size' => self::num($head['fontSize'] ?? 48, 48),
                'color' => is_array($box) ? (string)($box['fg'] ?? $subColor) : $subColor,
                'box' => $box,
                'outline' => $box ? 0 : (int)self::num($titleStyle['outline'] ?? ($style['titleOutline'] ?? 0), 0),
                'outlineColor' => (string)($titleStyle['outlineColor'] ?? ($style['titleOutlineColour'] ?? '#000000')),
                'wordArt' => $box ? '' : (string)($titleStyle['wordArt'] ?? ($style['titleEffectColorStyle'] ?? '')),
            ];
        }
        return $list;
    }

    private static function previewBg(array $row, array $builder, array $style, string $fallback): string
    {
        $bg = (string)($builder['bg'] ?? '');
        if ($bg === 'color' || (($style['backgroundFill']['type'] ?? '') === 'Color' && $bg === '')) {
            return '#000000';
        }
        if ($bg === 'image' || ($bg === '' && !empty($row['background_images']))) {
            $image = trim((string)($builder['bgImage'] ?? ''));
            if ($image === '' && !empty($row['background_images'][0])) {
                $image = (string)$row['background_images'][0];
            }
            return $image !== '' ? 'url("' . $image . '")' : '#4a5568';
        }
        if ($bg === 'blur') {
            return 'linear-gradient(160deg,#4a5568,#1a202c)';
        }
        return $fallback !== '' ? $fallback : 'linear-gradient(160deg,#4a5568,#1a202c)';
    }

    private static function snapBox(array $cfg): ?array
    {
        $boxes = [
            'white' => ['bg' => '#FFFFFF', 'fg' => '#111111'],
            'black' => ['bg' => '#000000', 'fg' => '#FFFFFF'],
            'red' => ['bg' => '#E02020', 'fg' => '#FFFFFF'],
            'yellow' => ['bg' => '#FFD400', 'fg' => '#111111'],
        ];
        $key = (string)($cfg['box'] ?? '');
        if (!isset($boxes[$key])) {
            return null;
        }
        $color = (string)($cfg['color'] ?? '#FFFFFF');
        return [
            'bg' => $boxes[$key]['bg'],
            'fg' => strcasecmp($color, '#FFFFFF') === 0 ? $boxes[$key]['fg'] : $color,
        ];
    }

    private static function num($value, float $fallback): float
    {
        if ($value === null || $value === '') {
            return $fallback;
        }
        if (!is_numeric($value)) {
            return $fallback;
        }
        return (float)$value;
    }
}
