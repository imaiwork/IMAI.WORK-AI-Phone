<?php

namespace app\api\controller\custom_mix;

use app\api\controller\BaseApiController;
use app\api\logic\customMix\TaskLogic;

class TaskController extends BaseApiController
{
    public function add()
    {
        $ok = TaskLogic::add($this->request->post());
        if (!$ok) {
            return $this->fail(TaskLogic::getError());
        }
        return $this->data(TaskLogic::getReturnData());
    }

    public function lists()
    {
        $page = max(1, (int)$this->request->get('page_no', 1));
        $size = max(1, min(50, (int)$this->request->get('page_size', 10)));
        return $this->data(TaskLogic::lists($page, $size));
    }

    public function detail()
    {
        $ok = TaskLogic::detail((int)$this->request->get('id', 0));
        if (!$ok) {
            return $this->fail(TaskLogic::getError());
        }
        return $this->data(TaskLogic::getReturnData());
    }
}
