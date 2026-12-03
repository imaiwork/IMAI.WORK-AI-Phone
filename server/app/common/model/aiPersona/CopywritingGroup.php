<?php

namespace app\common\model\aiPersona;

use app\common\model\BaseModel;
use think\model\concern\SoftDelete;

class CopywritingGroup extends BaseModel
{
    use SoftDelete;

    protected $name = 'ai_persona_copywriting_group';
    protected $deleteTime = 'delete_time';
}
