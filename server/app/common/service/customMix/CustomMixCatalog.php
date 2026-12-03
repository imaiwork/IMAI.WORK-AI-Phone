<?php

namespace app\common\service\customMix;

/**
 * 口播成片可用的样式枚举。取值与一键成片文档一致，后台只能从这里选。
 */
class CustomMixCatalog
{
    public const FONTS = [
        ['id' => 'Alibaba PuHuiTi 2.0 95 ExtraBold', 'name' => '普惠体特粗'],
        ['id' => 'Alibaba PuHuiTi 2.0 65 Medium', 'name' => '普惠体中黑'],
        ['id' => 'Alibaba PuHuiTi', 'name' => '普惠体'],
    ];

    public const BOX_PRESETS = [
        'white' => ['bg' => '#FFFFFF', 'fg' => '#111111', 'label' => '白底黑字'],
        'black' => ['bg' => '#000000', 'fg' => '#FFFFFF', 'label' => '黑底白字'],
        'red' => ['bg' => '#E02020', 'fg' => '#FFFFFF', 'label' => '红底白字'],
        'yellow' => ['bg' => '#FFD400', 'fg' => '#111111', 'label' => '黄底黑字'],
    ];

    public const COLOR_STYLES = [
        ['id' => '', 'name' => '无花字'],
        ['id' => 'white_grad', 'name' => '白系渐变'],
        ['id' => 'red_grad', 'name' => '红系渐变'],
        ['id' => 'blue_grad', 'name' => '蓝系渐变'],
        ['id' => 'yellow_grad', 'name' => '黄系渐变'],
        ['id' => 'random_grad', 'name' => '随机渐变'],
    ];

    public const FILTERS = [
        '90s现代胶片' => ['m1', 'm2', 'm3', 'm4', 'm5', 'm6', 'm7', 'm8'],
        '胶片' => ['pf1', 'pf2', 'pf3', 'pf4', 'pf5', 'pf6', 'pf7', 'pf8', 'pf9', 'pfa', 'pfb', 'pfc'],
        '红外' => ['pi1', 'pi2', 'pi3', 'pi4'],
        '泼辣清新' => ['pl1', 'pl2', 'pl3', 'pl4'],
        '日系' => ['pj1', 'pj2', 'pj3', 'pj4'],
        'Unsplash' => ['delta', 'electric', 'faded', 'slowlived', 'tokoyo', 'urbex', 'warm'],
        '80s负片' => ['f1', 'f2', 'f3', 'f4', 'f5', 'f6', 'f7'],
        '旅行' => ['pv1', 'pv2', 'pv3', 'pv4', 'pv5', 'pv6'],
        '90s艺术胶片' => ['a1', 'a2', 'a3', 'a4', 'a5', 'a6'],
    ];

    public const TRANSITIONS = [
        'directional', 'displacement', 'windowslice', 'bowTieVertical', 'bowTieHorizontal',
        'simplezoom', 'linearblur', 'waterdrop', 'glitchmemories', 'polka', 'perlin',
        'directionalwarp', 'bounce_up', 'bounce_down', 'wiperight', 'wipeleft', 'wipedown',
        'wipeup', 'morph', 'colordistance', 'circlecrop', 'swirl', 'dreamy', 'gridflip',
        'zoomincircles', 'radial', 'mosaic', 'undulatingburnout', 'crosshatch',
        'crazyparametricfun', 'kaleidoscope', 'windowblinds', 'hexagonalize', 'glitchdisplace',
        'dreamyzoom', 'doomscreentransition_up', 'doomscreentransition_down', 'ripple',
        'pinwheel', 'angular', 'burn', 'circle', 'circleopen', 'colorphase', 'crosswarp',
        'cube', 'directionalwipe', 'doorway', 'fade', 'fadecolor', 'fadegrayscale', 'flyeye',
        'heart', 'luma', 'multiplyblend', 'pixelize', 'polarfunction', 'randomsquares',
        'rotatescalefade', 'squareswire', 'squeeze', 'swap', 'wind',
    ];

    public const VFX_SAFE_FIRST = ['zoomslight', 'zoominout'];

    public const VFX_SAFE_OTHER = ['zoomslight', 'zoom', 'zoominout', 'slightshake'];

    public const VFX_BRIGHTENING = [
        'white', 'whiteshow', 'flashinglight', 'flashingscreen', 'scanlight', 'shine',
        'lightsweep', 'photograph', 'neolighting', 'minus_glitter', 'anglelight',
        'lightcenter', 'starexplosion', 'colorfulsun', 'bigsun',
        'open', 'slightshow', 'slightrectshow', 'bluropen',
    ];

    public const RESOLUTIONS = ['720p', '1080p', '2k', '4k'];

    public static function enums(): array
    {
        $boxes = [['value' => 'none', 'label' => '无底色']];
        foreach (self::BOX_PRESETS as $value => $item) {
            $boxes[] = [
                'value' => $value,
                'label' => $item['label'],
                'bg' => $item['bg'],
                'fg' => $item['fg'],
            ];
        }
        $boxes[] = ['value' => 'alt', 'label' => '黑白交替'];

        $filters = [];
        foreach (self::FILTERS as $name => $list) {
            $filters[] = ['name' => $name, 'list' => $list];
        }

        return [
            'fonts' => self::FONTS,
            'boxPresets' => $boxes,
            'colorStyles' => self::COLOR_STYLES,
            'filterCats' => $filters,
            'resolutions' => self::RESOLUTIONS,
            'transitionCount' => count(self::TRANSITIONS),
        ];
    }

    public static function allowedColorStyle(string $id): bool
    {
        if ($id === '') {
            return true;
        }
        foreach (self::COLOR_STYLES as $item) {
            if ($item['id'] === $id) {
                return true;
            }
        }
        return false;
    }

    public static function filterAll(): array
    {
        $all = [];
        foreach (self::FILTERS as $list) {
            foreach ($list as $id) {
                $all[] = $id;
            }
        }
        return $all;
    }
}
