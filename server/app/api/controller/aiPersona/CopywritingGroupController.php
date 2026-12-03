<?php

namespace app\api\controller\aiPersona;

use app\api\controller\BaseApiController;
use app\api\lists\aiPersona\CopywritingGroupLists;
use app\api\logic\aiPersona\CopywritingGroupLogic;
use app\api\validate\aiPersona\CopywritingGroupValidate;
use think\exception\HttpResponseException;

class CopywritingGroupController extends BaseApiController
{
    public function add()
    {
        try {
            $params = (new CopywritingGroupValidate())->post()->goCheck('add');
            $result = CopywritingGroupLogic::add($params);
            if ($result) {
                return $this->success('已新建分组', CopywritingGroupLogic::getReturnData());
            }
            return $this->fail(CopywritingGroupLogic::getError());
        } catch (HttpResponseException $e) {
            return $this->fail($e->getResponse()->getData()['msg'] ?? '');
        }
    }

    public function update()
    {
        try {
            $params = (new CopywritingGroupValidate())->post()->goCheck('update');
            $result = CopywritingGroupLogic::update($params);
            if ($result) {
                return $this->success('分组名称已更新', CopywritingGroupLogic::getReturnData());
            }
            return $this->fail(CopywritingGroupLogic::getError());
        } catch (HttpResponseException $e) {
            return $this->fail($e->getResponse()->getData()['msg'] ?? '');
        }
    }

    public function delete()
    {
        try {
            $params = (new CopywritingGroupValidate())->post()->goCheck('delete');
            $result = CopywritingGroupLogic::delete((int)$params['id']);
            if ($result) {
                return $this->success('分组已删除，文案回到未分组');
            }
            return $this->fail(CopywritingGroupLogic::getError());
        } catch (HttpResponseException $e) {
            return $this->fail($e->getResponse()->getData()['msg'] ?? '');
        }
    }

    public function lists()
    {
        return $this->dataLists(new CopywritingGroupLists());
    }
}
