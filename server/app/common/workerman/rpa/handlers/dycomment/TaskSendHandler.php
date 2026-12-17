<?php

declare(strict_types=1);

namespace app\common\workerman\rpa\handlers\dycomment;

use Workerman\Connection\TcpConnection;
use app\common\workerman\rpa\BaseMessageHandler;
use app\common\workerman\rpa\WorkerEnum;

class TaskSendHandler extends BaseMessageHandler
{
    public function handle(TcpConnection $connection, string $uid, array $payload): void
    {
        $content = !is_array($payload['content'] ?? null) ? json_decode((string)($payload['content'] ?? ''), true) : $payload['content'];
        if (!is_array($content)) {
            $content = [];
        }
        try {
            $this->msgType = WorkerEnum::DESC[$payload['type']] ?? $payload['type'];
            $this->uid = $uid;
            $this->payload = $payload;
            $this->connection = $connection;
            $this->setLog('抖音评论区获客下发回执 task_id=' . ($content['task_id'] ?? 0), 'dy_comment_leads');
            $this->payload['reply'] = [
                'deviceId' => $this->payload['deviceId'] ?? '',
                'task_id' => $content['task_id'] ?? 0,
                'status' => 1,
                'time' => date('Y-m-d H:i:s'),
                'msg' => '任务下发回执已收到',
            ];
            $this->sendResponse($uid, $this->payload, $this->payload['reply']);
        } catch (\Exception $e) {
            $this->payload['code'] = WorkerEnum::RPA_DY_COMMENT_LEADS_FAIL;
            $this->payload['type'] = 'error';
            $this->payload['reply'] = $e->getMessage();
            $this->sendError($this->connection, $this->payload);
        }
    }
}
