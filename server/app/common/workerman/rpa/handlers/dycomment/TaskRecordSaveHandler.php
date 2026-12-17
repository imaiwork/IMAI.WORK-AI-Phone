<?php

declare(strict_types=1);

namespace app\common\workerman\rpa\handlers\dycomment;

use Workerman\Connection\TcpConnection;
use app\common\service\sv\DyCommentLeadsIngestService;
use app\common\workerman\rpa\BaseMessageHandler;
use app\common\workerman\rpa\WorkerEnum;

class TaskRecordSaveHandler extends BaseMessageHandler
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
            $deviceCode = trim((string)($this->payload['deviceId'] ?? $content['device_code'] ?? ''));
            $ack = DyCommentLeadsIngestService::ingest($content, $deviceCode);
            $ackCode = (int)($ack['code'] ?? 0);
            $ackOk = !empty($ack['ok']);
            $discard = !empty($ack['discard']);
            $reply = [
                'deviceId' => $deviceCode,
                'task_id' => $content['task_id'] ?? 0,
                'status' => ($ackOk && !$discard && $ackCode !== 4059) ? 1 : 0,
                'result' => (int)($ack['result'] ?? 0),
                'reg_content' => (string)($ack['reg_content'] ?? ''),
                'clue_type' => (int)($ack['clue_type'] ?? 0),
                'time' => date('Y-m-d H:i:s'),
                'msg' => (string)($ack['msg'] ?? ''),
            ];
            if ($ackCode === 4059) {
                $reply['code'] = WorkerEnum::TASK_TOKEN_ERROR;
                $this->payload['code'] = WorkerEnum::TASK_TOKEN_ERROR;
            }
            $this->payload['reply'] = $reply;
            $this->sendResponse($uid, $this->payload, $reply);
        } catch (\Throwable $e) {
            $this->payload['code'] = WorkerEnum::RPA_DY_COMMENT_LEADS_FAIL;
            $this->payload['type'] = 'error';
            $this->payload['reply'] = $e->getMessage();
            $this->sendError($this->connection, $this->payload);
        }
    }
}
