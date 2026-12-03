<?php

namespace app\common\model\customMix;

use app\common\model\BaseModel;
use think\model\concern\SoftDelete;

class CustomMixSetting extends BaseModel
{
    use SoftDelete;

    protected $deleteTime = 'delete_time';

    protected $json = ['speech_texts', 'materials'];

    protected $jsonAssoc = true;
}
