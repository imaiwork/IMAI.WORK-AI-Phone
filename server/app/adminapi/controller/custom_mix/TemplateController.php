<?php

namespace app\adminapi\controller\custom_mix;

use app\adminapi\controller\BaseAdminController;
use app\adminapi\lists\custom_mix\TemplateLists;
use app\adminapi\logic\custom_mix\TemplateLogic;
use app\common\service\customMix\CustomMixCatalog;

class TemplateController extends BaseAdminController
{
    public function lists()
    {
        return $this->dataLists(new TemplateLists());
    }

    public function detail()
    {
        $data = TemplateLogic::detail((int)$this->request->get('id', 0));
        if ($data === []) {
            return $this->fail(TemplateLogic::getError());
        }
        return $this->data($data);
    }

    public function save()
    {
        $ok = TemplateLogic::save($this->request->post());
        if (!$ok) {
            return $this->fail(TemplateLogic::getError());
        }
        return $this->success('已保存', [], 1, 1);
    }

    public function delete()
    {
        $ok = TemplateLogic::delete((int)$this->request->post('id', 0));
        if (!$ok) {
            return $this->fail(TemplateLogic::getError());
        }
        return $this->success('已删除', [], 1, 1);
    }

    public function changeStatus()
    {
        $ok = TemplateLogic::changeStatus(
            (int)$this->request->post('id', 0),
            (int)$this->request->post('status', -1)
        );
        if (!$ok) {
            return $this->fail(TemplateLogic::getError());
        }
        return $this->success('已更新', [], 1, 1);
    }

    public function updateSort()
    {
        $ok = TemplateLogic::updateSort(
            (int)$this->request->post('id', 0),
            (int)$this->request->post('sort', 0)
        );
        if (!$ok) {
            return $this->fail(TemplateLogic::getError());
        }
        return $this->success('已更新', [], 1, 1);
    }

    public function enums()
    {
        $data = CustomMixCatalog::enums();
        $data['voices'] = TemplateLogic::voiceOptions();
        return $this->data($data);
    }
}
