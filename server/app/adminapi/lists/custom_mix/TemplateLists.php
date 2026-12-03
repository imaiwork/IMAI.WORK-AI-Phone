<?php

namespace app\adminapi\lists\custom_mix;

use app\adminapi\lists\BaseAdminDataLists;
use app\api\logic\customMix\TemplateLogic as FrontTemplateLogic;
use app\common\lists\ListsSearchInterface;
use app\common\model\customMix\CustomMixTemplate;

class TemplateLists extends BaseAdminDataLists implements ListsSearchInterface
{
    public function setSearch(): array
    {
        return [
            '=' => ['status'],
            '%like%' => ['name'],
        ];
    }

    public function lists(): array
    {
        $rows = CustomMixTemplate::where($this->searchWhere)
            ->order('sort', 'desc')
            ->order('id', 'desc')
            ->limit($this->limitOffset, $this->limitLength)
            ->select()
            ->each(function ($item) {
                $item->status = (int)$item->getData('status');
                $item->horizontal = (int)$item->getData('horizontal');
                $item->sort = (int)$item->getData('sort');
            })
            ->toArray();
        foreach ($rows as &$row) {
            $row['preview'] = FrontTemplateLogic::buildPreview($row);
        }
        unset($row);
        return $rows;
    }

    public function count(): int
    {
        return CustomMixTemplate::where($this->searchWhere)->count();
    }
}
