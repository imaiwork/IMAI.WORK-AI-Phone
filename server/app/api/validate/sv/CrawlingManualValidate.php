<?php

namespace app\api\validate\sv;

use app\common\validate\BaseValidate;

/**
 * 爬取任务校验
 * Class CrawlingTaskValidate
 */
class CrawlingManualValidate extends BaseValidate
{
    protected $rule = [
        'source'                         => 'require|in:1,2,3,4,5',
        'fileurl'                        => 'requireIf:source,1',
        'crawling_task_ids'              => 'requireIf:source,2|requireIf:source,3|requireIf:source,5|checkCrawlingTaskIds',
        'add_friend_type'                => 'in:1,2',
        'add_type'                       => 'require|in:0,1',
        'status'                         => 'require|in:0,1,2,3,4',
        'add_number'                     => 'require',
        'add_interval_time'              => 'require',
        'add_remark_enable'              => 'require|in:0,1',
        'remarks'                        => 'require',
        'wechat_id'                      => 'require|max:1000',
        'wechat_reg_type'                => 'require|in:0,1,2',
    ];

    protected $message = [
        'source.require'                         => '请选择来源',
        'source.in'                              => '来源值不正确',
        'fileurl.requireIf'                      => '请上传表格文件',
        'crawling_task_ids.requireIf'            => '请选择获客任务',
        'crawling_task_ids.checkCrawlingTaskIds' => '请选择获客任务',
        'add_friend_type.in'                     => '加我方式值不正确',
        'add_type.require'                     => '请选择自动加好友类型',
        'status.require'                         => '请输入状态',
        'add_number.require'                       => '添加数量不能为空',
        'add_interval_time.require'                => '添加间隔时间不能为空',
        'add_remark_enable.require'              => '请选择是否添加备注',
        'add_remark_enable.in'                   => '是否添加备注值不正确',
        'remarks.require'                        => '请选择备注',
        'wechat_id.require'                      => '请输入微信号',
        'wechat_id.max'                          => '微信号最多1000个字符',
        'wechat_reg_type.require'                => '请选择微信号注册类型',
        'wechat_reg_type.in'                     => '微信号注册类型值不正确',
        'add_type.in'                              => '自动加好友类型值不正确',
    ];

    // 添加场景
    public function sceneAdd()
    {
        return $this->only([
            'source',
            'fileurl',
            'crawling_task_ids',
            'add_friend_type',
            'add_type',
            'add_number',
            'add_interval_time',
            'add_friends_prompt',
            'add_remark_enable',
            'remarks',
            'wechat_id',
            'wechat_reg_type'
        ]);
    }

    /**
     * @param mixed $value
     * @param mixed $rule
     * @param array<string, mixed> $data
     * @return bool|string
     */
    protected function checkCrawlingTaskIds($value, $rule, $data = [])
    {
        $source = (int)($data['source'] ?? 0);
        if ($source !== 2 && $source !== 3 && $source !== 5) {
            return true;
        }
        $emptyMsg = match ($source) {
            3 => '请选择抖音获客任务',
            5 => '请选择抖音评论区获客任务',
            default => '请选择获客任务',
        };
        if (!is_array($value) || $value === []) {
            return $emptyMsg;
        }
        foreach ($value as $id) {
            if (!is_numeric($id) || (int)$id <= 0) {
                return $emptyMsg;
            }
        }
        return true;
    }

    // 详情场景
    public function sceneDetail()
    {
        return $this->only(['id']);
    }

    public function sceneChange()
    {
        return $this->only(['id', 'status']);
    }

    // 删除场景
    public function sceneDelete()
    {
        return $this->only(['id']);
    }
    // 记录删除场景
    public function sceneRecordDelete()
    {
        return $this->only(['id']);
    }
}
