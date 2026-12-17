<?php

declare(strict_types=1);

namespace app\api\controller\device;

use app\api\controller\BaseApiController;
use app\api\lists\device\DyCommentLeadsRecordLists;
use app\api\lists\device\DyCommentLeadsTaskLists;
use app\api\logic\device\DyCommentLeadsLogic;
use app\api\validate\device\DyCommentLeadsValidate;
use think\exception\HttpResponseException;

class DyCommentLeadsController extends BaseApiController
{
    public function lists()
    {
        return $this->dataLists(new DyCommentLeadsTaskLists());
    }

    public function add()
    {
        try {
            $params = (new DyCommentLeadsValidate())->post()->goCheck('add');
            $result = DyCommentLeadsLogic::add($params);
            if ($result) {
                return $this->data(DyCommentLeadsLogic::getReturnData());
            }
            return $this->fail(DyCommentLeadsLogic::getError());
        } catch (HttpResponseException $e) {
            return $this->fail($e->getResponse()->getData()['msg'] ?? '');
        }
    }

    public function history()
    {
        $result = DyCommentLeadsLogic::history();
        if ($result) {
            return $this->data(DyCommentLeadsLogic::getReturnData());
        }
        return $this->fail(DyCommentLeadsLogic::getError());
    }

    public function records()
    {
        return $this->dataLists(new DyCommentLeadsRecordLists());
    }

    public function detail()
    {
        try {
            $params = (new DyCommentLeadsValidate())->get()->goCheck('detail');
            $result = DyCommentLeadsLogic::detail($params);
            if ($result) {
                return $this->data(DyCommentLeadsLogic::getReturnData());
            }
            return $this->fail(DyCommentLeadsLogic::getError());
        } catch (HttpResponseException $e) {
            return $this->fail($e->getResponse()->getData()['msg'] ?? '');
        }
    }

    public function delete()
    {
        try {
            $params = (new DyCommentLeadsValidate())->post()->goCheck('delete');
            $result = DyCommentLeadsLogic::delete($params);
            if ($result) {
                return $this->success();
            }
            return $this->fail(DyCommentLeadsLogic::getError());
        } catch (HttpResponseException $e) {
            return $this->fail($e->getResponse()->getData()['msg'] ?? '');
        }
    }
}
