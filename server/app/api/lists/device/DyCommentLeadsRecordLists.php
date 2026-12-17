<?php

declare(strict_types=1);

namespace app\api\lists\device;

use app\api\lists\BaseApiDataLists;
use app\common\lists\ListsExcelInterface;
use app\common\lists\ListsSearchInterface;
use app\common\model\sv\SvDyCommentLeadsRecord;

class DyCommentLeadsRecordLists extends BaseApiDataLists implements ListsSearchInterface, ListsExcelInterface
{
    private array $resultNames = [
        1 => '已入库',
        2 => '未识别',
        5 => '已存在',
    ];

    private array $clueTypeNames = [
        0 => '未识别',
        1 => '微信号',
        2 => '手机号',
        3 => 'QQ号',
    ];

    public function setSearch(): array
    {
        return [
            '=' => ['scraping_id', 'result', 'device_code'],
        ];
    }

    public function lists(): array
    {
        return $this->baseQuery()
            ->order(['id' => 'desc'])
            ->limit($this->limitOffset, $this->limitLength)
            ->select()
            ->each(function ($item) {
                $item['result_name'] = $this->resultNames[(int)$item['result']] ?? '';
                $item['clue_type_name'] = $this->clueTypeNames[(int)$item['clue_type']] ?? '未识别';
                $item['exec_keyword'] = (string)($item['search_keyword'] ?? '');
                $item['create_time_str'] = $this->formatTime($item['create_time'] ?? '');
            })
            ->toArray();
    }

    public function count(): int
    {
        return $this->baseQuery()->count();
    }

    public function setFileName(): string
    {
        return '抖音评论区获客记录';
    }

    public function setExcelFields(): array
    {
        return [
            'search_keyword' => '视频搜索词',
            'filter_keyword' => '评论匹配词',
            'nickname' => '昵称',
            'dy_id' => '抖音号',
            'comment_content' => '命中评论',
            'reg_content' => '线索内容',
            'clue_type_name' => '线索类型',
            'result_name' => '采集结果',
            'create_time_str' => '采集时间',
        ];
    }

    private function baseQuery()
    {
        $query = SvDyCommentLeadsRecord::where('user_id', $this->userId);
        if ($this->searchWhere !== []) {
            $query->where($this->searchWhere);
        }
        $taskId = (int)$this->request->get('task_id', 0);
        if ($taskId > 0 && (int)$this->request->get('scraping_id', 0) === 0) {
            $query->where('scraping_id', $taskId);
        }
        return $query;
    }

    private function formatTime(mixed $value): string
    {
        if (empty($value)) {
            return '';
        }
        if (is_numeric($value)) {
            return date('Y-m-d H:i:s', (int)$value);
        }
        return (string)$value;
    }
}
