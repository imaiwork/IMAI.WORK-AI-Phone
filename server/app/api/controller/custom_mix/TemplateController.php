<?php

namespace app\api\controller\custom_mix;

use app\api\controller\BaseApiController;
use app\api\logic\customMix\TemplateLogic;

class TemplateController extends BaseApiController
{
    public function lists()
    {
        return $this->data(TemplateLogic::lists());
    }

    public function detail()
    {
        $ok = TemplateLogic::detail((int)$this->request->get('id', 0));
        if (!$ok) {
            return $this->fail(TemplateLogic::getError());
        }
        return $this->data(TemplateLogic::getReturnData());
    }
}
