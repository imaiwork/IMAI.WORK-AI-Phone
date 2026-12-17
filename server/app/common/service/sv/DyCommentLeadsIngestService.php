<?php

declare(strict_types=1);

namespace app\common\service\sv;

use app\api\logic\service\TokenLogService;
use app\common\enum\DeviceEnum;
use app\common\enum\user\AccountLogEnum;
use app\common\logic\AccountLogLogic;
use app\common\model\sv\SvAddWechatRecord;
use app\common\model\sv\SvDeviceTask;
use app\common\model\sv\SvDyCommentLeadsRecord;
use app\common\model\sv\SvLeadScrapingSetting;
use app\common\model\sv\SvLeadScrapingSettingAccount;
use app\common\model\user\User;
use app\api\logic\device\DyCommentLeadsLogic;
use app\common\service\aiPersona\InterceptKeywordService;
use app\common\service\display\DyCommentLeadsIntentionMapper;
use app\common\service\display\IntentionCustomerService;
use think\facade\Db;
use think\facade\Log;

/**
 * 抖音评论区获客上报：抽号入库。手动任务不走截流用一删一。
 */
class DyCommentLeadsIngestService
{
    public static function ingest(array $content, string $deviceCode): array
    {
        $ack = [
            'ok' => false,
            'discard' => false,
            'code' => 0,
            'msg' => '',
            'result' => 0,
            'reg_content' => '',
            'clue_type' => 0,
            'tokens' => 0,
        ];

        $subTaskId = (int)($content['task_id'] ?? 0);
        $deviceTaskId = (int)($content['device_task_id'] ?? 0);
        $dyUid = trim((string)($content['dy_uid'] ?? ''));
        if ($dyUid === '') {
            $ack['discard'] = true;
            $ack['msg'] = '缺少用户标识';
            return $ack;
        }

        $account = SvLeadScrapingSettingAccount::where('id', $subTaskId)
            ->where('task_type', DeviceEnum::AUTO_TASK_SCENE_DY_COMMENT_LEADS)
            ->findOrEmpty();
        if ($account->isEmpty()) {
            $ack['msg'] = '获客任务不存在';
            return $ack;
        }

        $setting = SvLeadScrapingSetting::where('id', (int)$account->scraping_id)
            ->where('task_type', DeviceEnum::AUTO_TASK_SCENE_DY_COMMENT_LEADS)
            ->findOrEmpty();
        if ($setting->isEmpty()) {
            $ack['msg'] = '获客任务配置不存在';
            return $ack;
        }

        $deviceTask = null;
        if ($deviceTaskId > 0) {
            $deviceTask = SvDeviceTask::where('id', $deviceTaskId)->findOrEmpty();
        }
        if ($deviceTask === null || $deviceTask->isEmpty()) {
            $deviceTask = SvDeviceTask::where('sub_task_id', $subTaskId)
                ->where('source', DeviceEnum::TASK_SOURCE_DY_COMMENT_LEADS)
                ->where('device_code', $deviceCode)
                ->order('id', 'desc')
                ->findOrEmpty();
        }

        $scan = is_array($setting->ip_address) ? $setting->ip_address : [];
        $contactOpts = [
            'contact_phone' => (bool)($scan['contact_phone'] ?? true),
            'contact_wechat' => (bool)($scan['contact_wechat'] ?? true),
            'contact_qq' => false,
        ];
        $extracted = DySearchIngestService::buildExtracted(
            trim((string)($content['bio'] ?? '')),
            '',
            trim((string)($content['ocr_text'] ?? '')),
            $contactOpts,
            'all',
            false
        );
        $regContent = implode(',', $extracted['raw'] ?? []);
        $clueType = DySearchIngestService::decideClueType($extracted);
        $hash = $regContent === '' ? '' : sha1($regContent);

        $existing = SvDyCommentLeadsRecord::where('user_id', (int)$account->user_id)
            ->where('dy_uid', $dyUid)
            ->findOrEmpty();
        if (!$existing->isEmpty()) {
            $ack['ok'] = true;
            $ack['result'] = 5;
            $ack['reg_content'] = (string)$existing->reg_content;
            $ack['clue_type'] = (int)$existing->clue_type;
            $ack['msg'] = '已存在';
            if ((int)$existing->result === 1 && trim((string)$existing->reg_content) !== '') {
                try {
                    self::enqueueAddWechat(
                        $setting,
                        $account,
                        $extracted,
                        $deviceCode,
                        $content,
                        (string)$existing->reg_content
                    );
                    IntentionCustomerService::clearCache((int)$account->user_id);
                } catch (\Throwable $e) {
                    Log::channel('auto')->write('抖音评论区获客补写加微队列失败：' . $e->getMessage(), 'create');
                }
            }
            self::consumeIfAuto($setting, $account, $deviceTask, (string)($content['search_keyword'] ?? ''));
            return $ack;
        }

        if ($regContent === '') {
            $ack['ok'] = true;
            $ack['result'] = 2;
            $ack['msg'] = '未识别到联系方式';
            self::consumeIfAuto($setting, $account, $deviceTask, (string)($content['search_keyword'] ?? ''));
            return $ack;
        }

        $userId = (int)$account->user_id;
        $crawlLock = null;
        if ($hash !== '') {
            $crawlLock = SvDySearchDedupService::claimCrawlingHash($userId, $hash);
            if ($crawlLock === null) {
                $ack['ok'] = true;
                $ack['result'] = 5;
                $ack['reg_content'] = $regContent;
                $ack['clue_type'] = $clueType;
                $ack['msg'] = '联系方式已存在';
                self::consumeIfAuto($setting, $account, $deviceTask, (string)($content['search_keyword'] ?? ''));
                return $ack;
            }
        }

        $points = 0.0;
        try {
            $points = (float)TokenLogService::checkToken($userId, 'dy_search_clue');
        } catch (\Throwable $e) {
            SvDySearchDedupService::releaseCrawlingHash($userId, $hash, $crawlLock);
            if ((int)$e->getCode() === 4059) {
                $ack['ok'] = false;
                $ack['code'] = 4059;
                $ack['msg'] = $e->getMessage() !== '' ? $e->getMessage() : '算力不足';
                $ack['reg_content'] = $regContent;
                $ack['clue_type'] = $clueType;
                return $ack;
            }
            throw $e;
        }

        try {
            Db::startTrans();
            $locked = SvDyCommentLeadsRecord::where('user_id', $userId)
                ->where('dy_uid', $dyUid)
                ->lock(true)
                ->findOrEmpty();
            if (!$locked->isEmpty()) {
                Db::commit();
                SvDySearchDedupService::releaseCrawlingHash($userId, $hash, $crawlLock);
                $ack['ok'] = true;
                $ack['result'] = 5;
                $ack['reg_content'] = (string)$locked->reg_content;
                $ack['clue_type'] = (int)$locked->clue_type;
                $ack['msg'] = '已存在';
                return $ack;
            }

            SvDyCommentLeadsRecord::create([
                'user_id' => $userId,
                'task_id' => (int)($deviceTask->id ?? 0),
                'scraping_id' => (int)$setting->id,
                'scraping_account_id' => (int)$account->id,
                'device_code' => $deviceCode,
                'account' => (string)($account->account ?? ''),
                'dy_uid' => $dyUid,
                'dy_id' => trim((string)($content['dy_id'] ?? '')),
                'nickname' => trim((string)($content['nickname'] ?? '')),
                'bio' => trim((string)($content['bio'] ?? '')),
                'ocr_text' => trim((string)($content['ocr_text'] ?? '')),
                'comment_content' => trim((string)($content['comment_content'] ?? '')),
                'search_keyword' => trim((string)($content['search_keyword'] ?? '')),
                'filter_keyword' => trim((string)($content['filter_keyword'] ?? '')),
                'reg_content' => $regContent,
                'clue_type' => $clueType,
                'result' => 1,
                'hash' => $hash,
                'tokens' => $points,
                'create_time' => time(),
                'update_time' => time(),
            ]);

            if ($points > 0) {
                User::userTokensChange($userId, $points);
                AccountLogLogic::recordUserTokensLog(
                    true,
                    $userId,
                    AccountLogEnum::TOKENS_DEC_DY_SEARCH_CLUE,
                    $points,
                    generate_unique_task_id(),
                    [
                        '算力单价' => $points . '算力/条',
                        '实际消耗算力' => $points,
                        '场景' => '抖音获客',
                        '调用类型' => '抖音评论区获客',
                    ]
                );
                DyClueStationChargeService::charge($userId, $points, '抖音评论区获客', [
                    'task_id' => (int)($deviceTask->id ?? 0),
                    'device_code' => $deviceCode,
                ]);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            SvDySearchDedupService::releaseCrawlingHash($userId, $hash, $crawlLock);
            if ((int)$e->getCode() === 4059) {
                $ack['ok'] = false;
                $ack['code'] = 4059;
                $ack['msg'] = $e->getMessage() !== '' ? $e->getMessage() : '算力不足';
                $ack['reg_content'] = $regContent;
                $ack['clue_type'] = $clueType;
                return $ack;
            }
            Log::channel('auto')->write('抖音评论区获客入库扣费失败：' . $e->getMessage(), 'create');
            $ack['msg'] = $e->getMessage() !== '' ? $e->getMessage() : '入库失败';
            return $ack;
        }

        SvDySearchDedupService::releaseCrawlingHash($userId, $hash, $crawlLock);

        self::consumeIfAuto($setting, $account, $deviceTask, (string)($content['search_keyword'] ?? ''));

        try {
            self::enqueueAddWechat($setting, $account, $extracted, $deviceCode, $content, $regContent);
            IntentionCustomerService::clearCache($userId);
        } catch (\Throwable $e) {
            Log::channel('auto')->write('抖音评论区获客写入加微队列失败，客资已保留：' . $e->getMessage(), 'create');
        }

        $ack['ok'] = true;
        $ack['result'] = 1;
        $ack['reg_content'] = $regContent;
        $ack['clue_type'] = $clueType;
        $ack['tokens'] = $points;
        $ack['msg'] = $points > 0 ? '已入库并扣费' : '已入库未扣费';
        return $ack;
    }

    private static function consumeIfAuto(
        SvLeadScrapingSetting $setting,
        SvLeadScrapingSettingAccount $account,
        $deviceTask,
        string $keyword
    ): void {
        if ($deviceTask === null || $deviceTask->isEmpty()) {
            return;
        }
        if ((int)$deviceTask->auto_type !== 1) {
            return;
        }
        try {
            InterceptKeywordService::consumeIfSearched($setting, $account, $keyword);
        } catch (\Throwable $e) {
            Log::channel('auto')->write('抖音评论区获客用一删一失败: ' . $e->getMessage(), 'create');
        }
    }

    /**
     * @param array{phones?:list<string>,wechats?:list<string>,qqs?:list<string>} $extracted
     * @param array<string, mixed> $content
     */
    private static function enqueueAddWechat(
        SvLeadScrapingSetting $setting,
        SvLeadScrapingSettingAccount $account,
        array $extracted,
        string $deviceCode,
        array $content,
        string $regContent
    ): void {
        $addFriend = DyCommentLeadsLogic::addFriendConfig($setting);
        $addRule = $addFriend['add_rule'] !== '' ? $addFriend['add_rule'] : 'all';
        $items = DySearchIngestService::planAddWechatWrites($extracted, $addRule, true, 0);
        if ($items === []) {
            return;
        }
        $userId = (int)$account->user_id;
        $localAccount = (string)($account->account ?? '');
        $userAccount = trim((string)($content['nickname'] ?? ''));
        if ($userAccount === '') {
            $userAccount = trim((string)($content['dy_id'] ?? ''));
        }
        $originalMessage = trim(
            trim((string)($content['bio'] ?? '')) . "\n"
            . trim((string)($content['comment_content'] ?? '')) . "\n"
            . trim((string)($content['ocr_text'] ?? ''))
        );
        if ($originalMessage === '') {
            $originalMessage = $regContent;
        }
        foreach ($items as $item) {
            self::writeAddWechatRecord(
                $setting,
                $item['contact'],
                $deviceCode,
                $localAccount,
                $userAccount,
                $originalMessage,
                $userId,
                (int)$item['status'],
                (string)($item['result'] ?? '')
            );
        }
    }

    private static function writeAddWechatRecord(
        SvLeadScrapingSetting $setting,
        string $contact,
        string $deviceCode,
        string $localAccount,
        string $userAccount,
        string $originalMessage,
        int $userId,
        int $status,
        string $result = ''
    ): ?SvAddWechatRecord {
        $contact = trim($contact);
        if ($contact === '') {
            return null;
        }
        $originalMessage = trim($originalMessage);
        if ($originalMessage === '') {
            return null;
        }
        $existing = SvAddWechatRecord::where('user_id', $userId)
            ->where('reg_wechat', $contact)
            ->findOrEmpty();
        if (!$existing->isEmpty() && in_array((int)$existing->status, [1, 2, 4, 5, 6, SvAddWechatRecord::STATUS_RESULT_UNKNOWN], true)) {
            return null;
        }
        if (ServiceContactFilter::isServiceContact($contact)) {
            return null;
        }

        $lock = SvDySearchDedupService::claimAddWechatContact($userId, $contact);
        if ($lock === null && $existing->isEmpty()) {
            return null;
        }
        try {
            if (!$existing->isEmpty()) {
                $existing->device_code = $deviceCode;
                $existing->account = $localAccount;
                $existing->user_account = $userAccount;
                $existing->original_message = $originalMessage;
                $existing->status = $status;
                $existing->channel = DyCommentLeadsIntentionMapper::ADD_CHANNEL;
                $existing->dy_comment_leads_task_id = (int)$setting->id;
                $existing->update_time = time();
                $existing->result = $result !== '' ? $result : '';
                $existing->save();
                return $existing;
            }
            if ($lock === null) {
                return null;
            }
            $data = [
                'user_id' => $userId,
                'device_code' => $deviceCode,
                'account' => $localAccount,
                'account_type' => DeviceEnum::ACCOUNT_TYPE_DY,
                'user_account' => $userAccount,
                'original_message' => $originalMessage,
                'reg_wechat' => $contact,
                'action' => 1,
                'status' => $status,
                'channel' => DyCommentLeadsIntentionMapper::ADD_CHANNEL,
                'exec_type' => 2,
                'task_id' => (string)(time() . random_int(100, 999)),
                'crawling_task_id' => 0,
                'dy_search_task_id' => 0,
                'dy_comment_leads_task_id' => (int)$setting->id,
                'create_time' => time(),
                'update_time' => time(),
            ];
            if ($result !== '') {
                $data['result'] = $result;
            }
            return SvAddWechatRecord::create($data);
        } catch (\Throwable $e) {
            Log::channel('auto')->write('抖音评论区获客写入加微队列失败：' . $e->getMessage(), 'create');
            return null;
        } finally {
            SvDySearchDedupService::releaseAddWechatContact($userId, $contact, $lock);
        }
    }
}
