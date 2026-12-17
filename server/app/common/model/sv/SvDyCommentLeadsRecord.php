<?php

declare(strict_types=1);

namespace app\common\model\sv;

use app\common\model\BaseModel;
use think\model\concern\SoftDelete;

class SvDyCommentLeadsRecord extends BaseModel
{
    use SoftDelete;

    protected $name = 'sv_dy_comment_leads_record';
    protected $deleteTime = 'delete_time';
}
