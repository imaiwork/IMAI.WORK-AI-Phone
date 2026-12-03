<?php

namespace app\adminapi\logic\custom_mix;

use app\common\logic\BaseLogic;
use app\common\model\customMix\CustomMixTemplate;
use app\common\service\ConfigService;
use app\common\service\customMix\CustomMixCatalog;
use app\common\service\customMix\CustomMixImsBuilder;

class TemplateLogic extends BaseLogic
{
    public static function voiceOptions(): array
    {
        $list = ConfigService::get('model', 'list', []);
        $voices = [];
        foreach ((array)($list['voice'] ?? []) as $item) {
            if (!is_array($item) || (string)($item['status'] ?? '1') !== '1') {
                continue;
            }
            $voice = trim((string)($item['voice'] ?? ''));
            if ($voice === '' || !CustomMixImsBuilder::isImsVoice($voice)) {
                continue;
            }
            $name = trim((string)($item['name'] ?? ''));
            if ($name === '') {
                $name = $voice;
            }
            $voices[] = [
                'voice' => $voice,
                'name' => $name,
            ];
        }
        return $voices;
    }

    public static function detail(int $id): array
    {
        $row = CustomMixTemplate::find($id);
        if ($row === null) {
            self::setError('模板不存在');
            return [];
        }
        $data = $row->toArray();
        $data['status'] = (int)$data['status'];
        $data['horizontal'] = (int)$data['horizontal'];
        $data['builder'] = self::restoreBuilder($data['builder'] ?? []);
        $voice = trim((string)($data['voice'] ?? ''));
        if ($voice !== '' && !CustomMixImsBuilder::isImsVoice($voice)) {
            $data['voice'] = '';
            if (is_array($data['builder'])) {
                $data['builder']['voice'] = '';
            }
        }
        return $data;
    }

    public static function save(array $params): bool
    {
        try {
            $name = trim((string)($params['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 20) {
                self::setError('模板名称需要 1 到 20 个字');
                return false;
            }
            $resolution = (string)($params['resolution'] ?? '1080p');
            if (!in_array($resolution, CustomMixCatalog::RESOLUTIONS, true)) {
                self::setError('分辨率不在可选范围内');
                return false;
            }
            $style = $params['style_patch'] ?? [];
            $builder = $params['builder'] ?? [];
            if (!is_array($style) || !is_array($builder)) {
                self::setError('模板样式格式不正确');
                return false;
            }
            $builder = self::restoreBuilder($builder);
            $voice = self::savedVoice($params['voice'] ?? ($builder['voice'] ?? ''));
            $builder['voice'] = $voice;
            $wordArt = (string)($style['titleEffectColorStyle'] ?? '');
            if (!CustomMixCatalog::allowedColorStyle($wordArt)) {
                self::setError('标题花字不在可选范围内');
                return false;
            }
            $dup = CustomMixTemplate::where('name', $name);
            $id = (int)($params['id'] ?? 0);
            if ($id > 0) {
                $dup->where('id', '<>', $id);
            }
            if ($dup->count() > 0) {
                self::setError('已有同名模板');
                return false;
            }

            $titles = self::stringList($params['titles'] ?? []);
            $subTitles = self::stringList($params['sub_titles'] ?? []);
            if (count($titles) > 1) {
                self::setError('标题只能有 1 个');
                return false;
            }
            if (count($subTitles) > CustomMixImsBuilder::MAX_SUBTITLES) {
                self::setError('副标题最多 ' . CustomMixImsBuilder::MAX_SUBTITLES . ' 个（合计 ' . CustomMixImsBuilder::MAX_TITLE_LINES . ' 行）');
                return false;
            }
            foreach ($titles as $text) {
                if (CustomMixImsBuilder::titleCountWidth($text) > 12.01) {
                    self::setError('主标题最多 12 个字（英文按半角计，空格不占字数）');
                    return false;
                }
            }
            foreach ($subTitles as $text) {
                if (CustomMixImsBuilder::titleCountWidth($text) > 15.01) {
                    self::setError('副标题每一条最多 15 个字（英文按半角计，空格不占字数）');
                    return false;
                }
            }
            $data = [
                'name' => $name,
                'horizontal' => !empty($params['horizontal']) ? 1 : 0,
                'resolution' => $resolution,
                'titles' => array_slice($titles, 0, 1),
                'sub_titles' => array_slice($subTitles, 0, CustomMixImsBuilder::MAX_SUBTITLES),
                'bgm' => self::stringList($params['bgm'] ?? []),
                'background_images' => self::stringList($params['background_images'] ?? []),
                'voice' => $voice,
                'default_count' => max(1, min(20, (int)($params['default_count'] ?? 1))),
                'max_duration_sec' => max(5, min(180, (int)($params['max_duration_sec'] ?? 30))),
                'style_patch' => $style,
                'builder' => $builder,
                'preview' => is_array($params['preview'] ?? null) ? $params['preview'] : [],
                'update_time' => time(),
            ];
            if ($id > 0) {
                $row = CustomMixTemplate::find($id);
                if ($row === null) {
                    self::setError('模板不存在');
                    return false;
                }
                $row->save($data);
            } else {
                $data['status'] = 0;
                $data['sort'] = (int)($params['sort'] ?? 0);
                $data['create_time'] = time();
                CustomMixTemplate::create($data);
            }
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function delete(int $id): bool
    {
        $row = CustomMixTemplate::find($id);
        if ($row === null) {
            self::setError('模板不存在');
            return false;
        }
        $row->delete();
        return true;
    }

    public static function changeStatus(int $id, int $status): bool
    {
        if (!in_array($status, [0, 1], true)) {
            self::setError('参数错误');
            return false;
        }
        $row = CustomMixTemplate::find($id);
        if ($row === null) {
            self::setError('模板不存在');
            return false;
        }
        $row->save(['status' => $status, 'update_time' => time()]);
        return true;
    }

    public static function updateSort(int $id, int $sort): bool
    {
        $row = CustomMixTemplate::find($id);
        if ($row === null) {
            self::setError('模板不存在');
            return false;
        }
        $row->save(['sort' => $sort, 'update_time' => time()]);
        return true;
    }

    /**
     * 全局入参过滤会把 true/36 收成字符串。开关只认布尔值，对不上就会被改回关闭。
     */
    private static function restoreBuilder($builder): array
    {
        if (!is_array($builder)) {
            return [];
        }
        $flag = static function ($value, bool $default): bool {
            if ($value === true || $value === 1 || $value === '1') {
                return true;
            }
            if ($value === false || $value === 0 || $value === '0' || $value === '' || $value === null) {
                return false;
            }
            return $default;
        };
        $num = static function ($value, float $default): float {
            if (is_int($value) || is_float($value)) {
                return (float)$value;
            }
            if (is_string($value) && is_numeric($value)) {
                return (float)$value;
            }
            return $default;
        };
        if (array_key_exists('horizontal', $builder)) {
            $builder['horizontal'] = $flag($builder['horizontal'], false);
        }
        if (array_key_exists('bgmOn', $builder)) {
            $builder['bgmOn'] = $flag($builder['bgmOn'], false);
        }
        foreach (['bgmVolume' => 20, 'vfx' => 60, 'defaultCount' => 1, 'titleY' => 0.09] as $key => $default) {
            if (array_key_exists($key, $builder)) {
                $builder[$key] = $num($builder[$key], (float)$default);
            }
        }
        if (isset($builder['titleStyle']) && is_array($builder['titleStyle'])) {
            foreach (['fontSize' => 72, 'outline' => 4, 'shadow' => 0, 'boxPadding' => 14, 'boxRadius' => 0] as $key => $default) {
                if (array_key_exists($key, $builder['titleStyle'])) {
                    $builder['titleStyle'][$key] = $num($builder['titleStyle'][$key], (float)$default);
                }
            }
            if (array_key_exists('bold', $builder['titleStyle'])) {
                $builder['titleStyle']['bold'] = $flag($builder['titleStyle']['bold'], true);
            }
        }
        if (isset($builder['subtitle']) && is_array($builder['subtitle'])) {
            foreach (['y' => 0.82, 'fontSize' => 48, 'outline' => 3, 'shadow' => 0, 'boxPadding' => 14] as $key => $default) {
                if (array_key_exists($key, $builder['subtitle'])) {
                    $builder['subtitle'][$key] = $num($builder['subtitle'][$key], (float)$default);
                }
            }
            if (array_key_exists('bold', $builder['subtitle'])) {
                $builder['subtitle']['bold'] = $flag($builder['subtitle']['bold'], true);
            }
        }
        if (isset($builder['subHeads']) && is_array($builder['subHeads'])) {
            $builder['subHeads'] = array_slice(array_values($builder['subHeads']), 0, CustomMixImsBuilder::MAX_SUBTITLES);
            foreach ($builder['subHeads'] as $index => $head) {
                if (!is_array($head)) {
                    continue;
                }
                $builder['subHeads'][$index]['y'] = $num($head['y'] ?? 0.2, 0.2);
                $builder['subHeads'][$index]['fontSize'] = $num($head['fontSize'] ?? 48, 48);
            }
        }
        if (isset($builder['subTitleTexts']) && is_array($builder['subTitleTexts'])) {
            $builder['subTitleTexts'] = array_slice(array_values($builder['subTitleTexts']), 0, CustomMixImsBuilder::MAX_SUBTITLES);
        }
        if (isset($builder['bgmList']) && is_array($builder['bgmList'])) {
            $builder['bgmList'] = array_values(array_filter(array_map('strval', $builder['bgmList']), static function ($url) {
                return $url !== '';
            }));
        }
        return $builder;
    }

    private static function savedVoice($value): string
    {
        $voice = trim((string)$value);
        return CustomMixImsBuilder::isImsVoice($voice) ? $voice : '';
    }

    private static function stringList($value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            $item = trim((string)$item);
            if ($item !== '') {
                $out[] = $item;
            }
        }
        return $out;
    }
}
