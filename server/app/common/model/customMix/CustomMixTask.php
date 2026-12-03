<?php

namespace app\common\model\customMix;

use app\common\model\BaseModel;
use think\model\concern\SoftDelete;

class CustomMixTask extends BaseModel
{
    use SoftDelete;

    protected $deleteTime = 'delete_time';
}
