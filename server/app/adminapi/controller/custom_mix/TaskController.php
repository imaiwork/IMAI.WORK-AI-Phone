<?php

declare(strict_types=1);

namespace app\adminapi\controller\custom_mix;

use app\adminapi\controller\BaseAdminController;
use app\adminapi\lists\custom_mix\TaskLists;
use think\response\Json;

/**
 * 自定义混剪成片记录
 */
class TaskController extends BaseAdminController
{
    public function lists(): Json
    {
        return $this->dataLists(new TaskLists());
    }
}
