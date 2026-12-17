<?php

declare(strict_types=1);

namespace app\api\validate\device;

use app\common\validate\BaseValidate;

class DyCommentLeadsValidate extends BaseValidate
{
    protected $rule = [
        'name' => 'require',
        'device_codes' => 'require|array',
        'removed_search_keywords' => 'array',
        'removed_match_keywords' => 'array',
        'add_type' => 'in:0,1',
        'id' => 'require',
    ];

    protected $message = [
        'name.require' => '请输入任务名称',
        'device_codes.require' => '请选择设备',
        'device_codes.array' => '设备参数必须是数组',
        'removed_search_keywords.array' => '删除视频搜索词参数必须是数组',
        'removed_match_keywords.array' => '删除评论匹配词参数必须是数组',
        'add_type.in' => '自动加好友类型不正确',
        'id.require' => '请选择任务',
    ];

    public function sceneAdd()
    {
        return $this->only(['name', 'device_codes', 'removed_search_keywords', 'removed_match_keywords', 'add_type']);
    }

    public function sceneDetail()
    {
        return $this->only(['id']);
    }

    public function sceneDelete()
    {
        return $this->only(['id']);
    }
}
