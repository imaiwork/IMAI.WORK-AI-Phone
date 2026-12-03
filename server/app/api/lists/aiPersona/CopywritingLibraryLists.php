<?php

namespace app\api\lists\aiPersona;

use app\api\lists\BaseApiDataLists;
use app\api\logic\aiPersona\CopywritingLibraryLogic;
use app\common\lists\ListsExtendInterface;
use app\common\lists\ListsSearchInterface;
use app\common\model\aiPersona\AiPersonaCopywritingLibrary;
use app\common\model\aiPersona\AiPersonaCopywritingLibraryPlatformUse;
use app\common\model\aiPersona\CopywritingGroup;
use app\common\model\aiPersona\MaterialGroup;
use app\common\model\shanjian\SystemMusicGroup;
use app\common\service\copywriting\PublicCopywritingService;

class CopywritingLibraryLists extends BaseApiDataLists implements ListsSearchInterface, ListsExtendInterface
{
    public function setSearch(): array
    {
        return [
            '=' => ['persona_id', 'library_type', 'driver_type', 'status'],
        ];
    }

    public function lists(): array
    {
        $where = $this->searchWhere;
        $where[] = ['user_id', '=', $this->userId];
        $keyword = trim((string)($this->params['keyword'] ?? ''));
        $platform = (int)($this->params['platform'] ?? 0);

        $list = AiPersonaCopywritingLibrary::where($where)
            ->when($keyword !== '', function ($query) use ($keyword) {
                $query->where(function ($q) use ($keyword) {
                    $q->whereLike('title', '%' . $keyword . '%')
                        ->whereOr('content', 'like', '%' . $keyword . '%')
                        ->whereOr('topic', 'like', '%' . $keyword . '%')
                        ->whereOr('publish_title', 'like', '%' . $keyword . '%')
                        ->whereOr('publish_content', 'like', '%' . $keyword . '%')
                        ->whereOr('publish_topic', 'like', '%' . $keyword . '%');
                });
            })
            ->order(['sort' => 'desc', 'id' => 'desc'])
            ->limit($this->limitOffset, $this->limitLength)
            ->select()
            ->toArray();

        $platformUseMap = [];
        $anyPlatformUsedMap = [];
        if (!empty($list)) {
            $libraryIds = array_column($list, 'id');
            $platformQuery = AiPersonaCopywritingLibraryPlatformUse::whereIn('library_id', $libraryIds)
                ->where('use_count', '>', 0);
            if ($platform > 0) {
                $platformQuery->where('platform', $platform);
            }
            $platformRows = $platformQuery->field('library_id,platform,use_count')->select()->toArray();
            foreach ($platformRows as $row) {
                $libraryId = (int)$row['library_id'];
                $anyPlatformUsedMap[$libraryId] = 1;
                if ($platform > 0) {
                    $platformUseMap[$libraryId] = (int)$row['use_count'];
                }
            }
        }

        foreach ($list as &$item) {
            if ((int)($item['library_type'] ?? 0) === AiPersonaCopywritingLibrary::LIBRARY_TYPE_PUBLISH) {
                if ($platform > 0) {
                    $platformUseCount = (int)($platformUseMap[(int)$item['id']] ?? 0);
                    $item['platform_use_count'] = $platformUseCount;
                    $item['is_used'] = $platformUseCount > 0 ? 1 : 0;
                } else {
                    $item['is_used'] = !empty($anyPlatformUsedMap[(int)$item['id']]) ? 1 : 0;
                }
            } else {
                $item['is_used'] = (int)($item['use_count'] ?? 0) > 0 ? 1 : 0;
            }
        }
        unset($item);

        return PublicCopywritingService::attachListFlags(self::attachBindingNames($list));
    }

    /** 批量回填音乐、素材、文案分组名（各一次 whereIn，避免逐条查库） */
    private static function attachBindingNames(array $list): array
    {
        $musicMap = self::nameMap(SystemMusicGroup::class, $list, 'music_group_id');
        $materialMap = self::materialNameMap($list);
        $copyMap = self::nameMap(CopywritingGroup::class, $list, 'copy_group_id');
        foreach ($list as &$item) {
            $musicId = (int)($item['music_group_id'] ?? 0);
            $materialIds = CopywritingLibraryLogic::parseMaterialGroupIds(
                $item['material_group_ids'] ?? '',
                (int)($item['material_group_id'] ?? 0)
            );
            $copyId = (int)($item['copy_group_id'] ?? 0);
            $materialItems = [];
            $materialNames = [];
            foreach ($materialIds as $materialId) {
                $name = $materialMap[$materialId] ?? '';
                if ($name === '') {
                    continue;
                }
                $materialItems[] = ['id' => $materialId, 'name' => $name];
                $materialNames[] = $name;
            }
            $item['music_group_id'] = $musicId;
            $item['material_group_id'] = $materialIds[0] ?? 0;
            $item['material_group_ids'] = $materialIds;
            $item['material_group_items'] = $materialItems;
            $item['copy_group_id'] = $copyId;
            $item['music_group_name'] = $musicId > 0 ? ($musicMap[$musicId] ?? '') : '';
            $item['material_group_name'] = implode('、', $materialNames);
            $item['copy_group_name'] = $copyId > 0 ? ($copyMap[$copyId] ?? '') : '';
        }
        unset($item);
        return $list;
    }

    /** @param class-string $model */
    private static function nameMap(string $model, array $list, string $field): array
    {
        $ids = [];
        foreach ($list as $item) {
            $id = (int)($item[$field] ?? 0);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        return self::namesByIds($model, array_values($ids));
    }

    /** @return array<int, string> */
    private static function materialNameMap(array $list): array
    {
        $ids = [];
        foreach ($list as $item) {
            foreach (CopywritingLibraryLogic::parseMaterialGroupIds(
                $item['material_group_ids'] ?? '',
                (int)($item['material_group_id'] ?? 0)
            ) as $id) {
                $ids[$id] = $id;
            }
        }
        return self::namesByIds(MaterialGroup::class, array_values($ids));
    }

    /** @param class-string $model
     *  @param array<int, int> $ids
     *  @return array<int, string>
     */
    private static function namesByIds(string $model, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $model::whereIn('id', $ids)->field('id,name')->select()->toArray();
        $map = [];
        foreach ($rows as $row) {
            $map[(int)$row['id']] = (string)$row['name'];
        }
        return $map;
    }

    public function count(): int
    {
        $where = $this->searchWhere;
        $where[] = ['user_id', '=', $this->userId];
        $keyword = trim((string)($this->params['keyword'] ?? ''));

        return AiPersonaCopywritingLibrary::where($where)
            ->when($keyword !== '', function ($query) use ($keyword) {
                $query->where(function ($q) use ($keyword) {
                    $q->whereLike('title', '%' . $keyword . '%')
                        ->whereOr('content', 'like', '%' . $keyword . '%')
                        ->whereOr('topic', 'like', '%' . $keyword . '%')
                        ->whereOr('publish_title', 'like', '%' . $keyword . '%')
                        ->whereOr('publish_content', 'like', '%' . $keyword . '%')
                        ->whereOr('publish_topic', 'like', '%' . $keyword . '%');
                });
            })
            ->count();
    }

    public function extend(): array
    {
        $where = [['user_id', '=', $this->userId]];
        if (!empty($this->params['persona_id'])) {
            $where[] = ['persona_id', '=', (int)$this->params['persona_id']];
        }

        $rows = AiPersonaCopywritingLibrary::where($where)
            ->field('library_type,driver_type,count(*) as count')
            ->group('library_type,driver_type')
            ->select()
            ->toArray();

        $tabs = [
            'video_driver' => [
                'total' => 0,
                'news' => 0,
                'oral' => 0,
                'material_mixcut' => 0,
            ],
            'publish' => 0,
        ];

        foreach ($rows as $row) {
            $count = (int)($row['count'] ?? 0);
            if ((int)$row['library_type'] === AiPersonaCopywritingLibrary::LIBRARY_TYPE_PUBLISH) {
                $tabs['publish'] += $count;
                continue;
            }

            $tabs['video_driver']['total'] += $count;
            switch ((int)$row['driver_type']) {
                case AiPersonaCopywritingLibrary::DRIVER_TYPE_NEWS:
                    $tabs['video_driver']['news'] += $count;
                    break;
                case AiPersonaCopywritingLibrary::DRIVER_TYPE_ORAL:
                    $tabs['video_driver']['oral'] += $count;
                    break;
                case AiPersonaCopywritingLibrary::DRIVER_TYPE_MATERIAL_MIXCUT:
                    $tabs['video_driver']['material_mixcut'] += $count;
                    break;
            }
        }

        return ['tabs' => $tabs];
    }
}
