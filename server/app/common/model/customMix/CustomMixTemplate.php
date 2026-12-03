<?php

namespace app\common\model\customMix;

use app\common\model\BaseModel;
use think\model\concern\SoftDelete;

class CustomMixTemplate extends BaseModel
{
    use SoftDelete;

    protected $deleteTime = 'delete_time';

    protected $json = ['titles', 'sub_titles', 'bgm', 'background_images', 'style_patch', 'builder', 'preview'];

    protected $jsonAssoc = true;
}
