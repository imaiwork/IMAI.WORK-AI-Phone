<?php

namespace app\api\validate\aiPersona;

use app\common\validate\BaseValidate;

class CopywritingGroupValidate extends BaseValidate
{
    protected $rule = [
        'id' => 'require|number',
        'persona_id' => 'require|number',
        'driver_type' => 'require|in:1,2,3',
        'name' => 'require|max:30',
    ];

    protected $message = [
        'id.require' => '分组ID是必填项',
        'id.number' => '分组ID必须是数字',
        'persona_id.require' => '人设ID是必填项',
        'persona_id.number' => '人设ID必须是数字',
        'driver_type.require' => '请选择文案类型',
        'driver_type.in' => '文案类型值不正确',
        'name.require' => '请填写分组名称',
        'name.max' => '分组名称最多30个字',
    ];

    public function sceneAdd()
    {
        return $this->only(['persona_id', 'driver_type', 'name']);
    }

    public function sceneUpdate()
    {
        return $this->only(['id', 'name']);
    }

    public function sceneDelete()
    {
        return $this->only(['id']);
    }
}
