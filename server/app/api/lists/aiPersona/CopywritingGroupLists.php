<?php

namespace app\api\lists\aiPersona;

use app\api\lists\BaseApiDataLists;
use app\common\model\aiPersona\AiPersona;
use app\common\model\aiPersona\AiPersonaCopywritingLibrary;
use app\common\model\aiPersona\CopywritingGroup;

class CopywritingGroupLists extends BaseApiDataLists
{
    public function lists(): array
    {
        $personaId = $this->personaId();
        if ($personaId <= 0) {
            return [];
        }
        $list = $this->groupQuery($personaId)
            ->order(['sort' => 'asc', 'id' => 'asc'])
            ->limit($this->limitOffset, $this->limitLength)
            ->select()
            ->toArray();
        if ($list === []) {
            return [];
        }
        $ids = array_map(static fn ($row) => (int)$row['id'], $list);
        $countsQuery = AiPersonaCopywritingLibrary::where('user_id', $this->userId)
            ->where('persona_id', $personaId)
            ->where('library_type', AiPersonaCopywritingLibrary::LIBRARY_TYPE_VIDEO_DRIVER)
            ->whereIn('copy_group_id', $ids);
        $driverType = (int)($this->params['driver_type'] ?? 0);
        if (in_array($driverType, [
            AiPersonaCopywritingLibrary::DRIVER_TYPE_NEWS,
            AiPersonaCopywritingLibrary::DRIVER_TYPE_ORAL,
            AiPersonaCopywritingLibrary::DRIVER_TYPE_MATERIAL_MIXCUT,
        ], true)) {
            $countsQuery->where('driver_type', $driverType);
        }
        $counts = $countsQuery
            ->field('copy_group_id, count(*) as copy_count')
            ->group('copy_group_id')
            ->select()
            ->toArray();
        $countMap = [];
        foreach ($counts as $row) {
            $countMap[(int)$row['copy_group_id']] = (int)$row['copy_count'];
        }
        foreach ($list as $key => $row) {
            $list[$key]['copy_count'] = $countMap[(int)$row['id']] ?? 0;
        }
        return $list;
    }

    public function count(): int
    {
        $personaId = $this->personaId();
        if ($personaId <= 0) {
            return 0;
        }
        return $this->groupQuery($personaId)->count();
    }

    private function groupQuery(int $personaId)
    {
        $query = CopywritingGroup::where('user_id', $this->userId)
            ->where('persona_id', $personaId);
        $driverType = (int)($this->params['driver_type'] ?? 0);
        if (in_array($driverType, [
            AiPersonaCopywritingLibrary::DRIVER_TYPE_NEWS,
            AiPersonaCopywritingLibrary::DRIVER_TYPE_ORAL,
            AiPersonaCopywritingLibrary::DRIVER_TYPE_MATERIAL_MIXCUT,
        ], true)) {
            $query->where('driver_type', $driverType);
        }
        return $query;
    }

    private function personaId(): int
    {
        $personaId = (int)($this->params['persona_id'] ?? 0);
        if ($personaId <= 0) {
            return 0;
        }
        $owned = AiPersona::where('id', $personaId)
            ->where('user_id', $this->userId)
            ->findOrEmpty();
        return $owned->isEmpty() ? 0 : $personaId;
    }
}
