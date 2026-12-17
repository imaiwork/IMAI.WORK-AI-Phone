<?php


namespace app\api\lists\device;

use app\api\lists\BaseApiDataLists;
use app\common\enum\DeviceEnum;
use app\common\lists\ListsSearchInterface;
use app\common\model\sv\SvCityExposureTaskAccount;
use app\common\model\sv\SvCityTouchTaskAccount;
use app\common\model\sv\SvCrawlingManualTask;
use app\common\model\sv\SvCrawlingTask;
use app\common\model\sv\SvCrawlingWechatTask;
use app\common\model\sv\SvDevice;
use app\common\model\sv\SvDeviceActive;
use app\common\model\sv\SvDeviceActiveAccount;
use app\common\model\sv\SvDeviceCircleLikeReplyAccount;
use app\common\model\sv\SvDeviceTakeOverTask;
use app\common\model\sv\SvDeviceTakeOverTaskAccount;
use app\common\model\sv\SvDeviceTask;
use app\common\model\sv\SvGroupBuyTaskAccount;
use app\common\model\sv\SvLeadScrapingSetting;
use app\common\model\sv\SvLeadScrapingSettingAccount;
use app\common\model\sv\SvPublishSettingAccount;
use app\common\model\sv\SvWechatStrategy;
use app\common\model\wechat\AiWechatCircleTaskConfig;
use app\common\model\sv\SvDeviceViral;
use app\common\model\sv\SvDevicePreciseClues;
use app\common\model\sv\SvDySearchTask;

/**
 * 设备任务列表
 * Class TaskLists
 * @package app\api\lists\device
 * @author Qasim
 */
class CalendarTaskLists extends BaseApiDataLists implements ListsSearchInterface
{
    public function setSearch(): array
    {
        return [
            '=' => ['task_type', 'dt.device_code', 'day', 'dt.status'],
            '%like%' => ['task_name']
        ];
    }

    /**
     * @notes 获取列表
     * @return array
     */
    public function lists(): array
    {
        $this->searchWhere[] = ['dt.user_id', '=', $this->userId];
        if ($this->request->get('device_code', '') !== '') {
            $this->searchWhere[] = ['dt.auto_type', '=', SvDevice::where('device_code', $this->request->get('device_code'))->value('auto_type')];
        }


        return SvDeviceTask::alias('dt')
            ->field('dt.*')
            ->where($this->searchWhere)
            ->order('start_time', 'asc')
            ->limit($this->limitOffset, $this->limitLength)
            ->select()
            ->each(function ($item) {
                // if ($item->status == DeviceEnum::TASK_STATUS_RUNNING && $item->end_time < time()) {
                //     $item->status = DeviceEnum::TASK_STATUS_FINISHED;
                //     $item->remark = '任务执行完成';
                //     $item->update_time = time();
                //     $item->save();
                // }
                $item['start_time'] = date('H:i', $item['start_time']);
                $item['end_time'] = date('H:i', $item['end_time']);
                $item['account_type'] = DeviceEnum::isWechatAccountDisplay($item['source']) ? 2 : $item['account_type'];
                //$item['task_category'] = !in_array($item['source'], [5, 7, 8]) ? DeviceEnum::getAccountTypeDesc($item['account_type']) . DeviceEnum::getTaskTypeDesc($item['task_type']) : DeviceEnum::getTaskSceneDesc($item['task_type']);
                $item['task_category'] = DeviceEnum::getAccountTypeDesc($item['account_type']) . DeviceEnum::getTaskSceneDesc($item['task_scene']);
                if (
                    in_array($item['task_type'], [DeviceEnum::TASK_TYPE_TAKEOVER, DeviceEnum::AUTO_TYPE_TAKE_OVER]) &&
                    $item['source'] == DeviceEnum::TASK_SOURCE_TAKEOVER &&
                    $item['account_type'] == DeviceEnum::ACCOUNT_TYPE_SPH
                ) {
                    $item['task_category'] = '微信私信接管';
                }
                if ($item['task_scene'] == DeviceEnum::AUTO_TASK_SCENE_COMMENT_TAKE_OVER) {
                    $item['task_category'] = DeviceEnum::getAccountTypeDesc($item['account_type']) . '评论' . ((int)$item['account_type'] === 1 ? '点赞' : '接管');
                }
                if($item['task_scene'] == DeviceEnum::AUTO_TASK_SCENE_CONTENT_PUBLISH){
                    $item['task_category'] = strpos($item['task_name'], '图文') !== false ? str_replace('视频', '图文', $item['task_category']) : $item['task_category'];
                }
                if($item['task_scene'] == DeviceEnum::AUTO_TASK_SCENE_DY_SEARCH){
                    $item['task_category'] = '抖音获客';
                }
                if($item['task_scene'] == DeviceEnum::AUTO_TASK_SCENE_DY_SEARCH_WECHAT){
                    $item['task_category'] = '抖音获客加微';
                }

                $item['name'] = '';
                switch ($item['source']) {

                    case DeviceEnum::TASK_SOURCE_PUBLISH:
                        //sv_publish_setting_account
                        $taskinfo = SvPublishSettingAccount::where('id', $item['sub_task_id'])->findOrEmpty()->toArray();
                        $item['name'] = $taskinfo['name'] ?? '';
                        break;

                    case DeviceEnum::TASK_SOURCE_TAKEOVER:
                        //sv_device_take_over_task_account
                        $taskinfo = SvDeviceTakeOverTaskAccount::where('id', $item['sub_task_id'])->findOrEmpty()->toArray();
                        if (!$taskinfo) {
                            $item['name'] = '';
                            break;
                        }
                        $item['name'] = SvDeviceTakeOverTask::where('id', $taskinfo['take_over_id'])->value('task_name') ?? '';
                        break;

                    case DeviceEnum::TASK_SOURCE_ACTIVE:
                        //sv_device_active_account

                        $taskinfo = SvDeviceActiveAccount::where('id', $item['sub_task_id'])->findOrEmpty()->toArray();
                        if (!$taskinfo) {
                            $item['name'] = '';
                            break;
                        }
                        $detail = SvDeviceActive::where('id', $taskinfo['active_id'])->findOrEmpty()->toArray();
                        $item['name'] = $detail['task_name'] ?? '';
                        break;

                    case DeviceEnum::TASK_SOURCE_FRIENDS:
                        //sv_crawling_manual_task
                        $taskinfo = SvCrawlingManualTask::where('id', $item['sub_task_id'])->findOrEmpty()->toArray();
                        $item['name'] = $taskinfo['name'] ?? $item['task_name'];
                        break;

                    case DeviceEnum::TASK_SOURCE_CLUES:
                        //sv_crawling_task
                        $taskinfo = SvCrawlingTask::where('id', $item['sub_task_id'])->findOrEmpty()->toArray();
                        $item['name'] = $taskinfo['name'] ?? '';
                        break;
                    case DeviceEnum::TASK_SOURCE_TOUCH:
                        //sv_lead_scraping_setting_account
                        $taskinfo = SvLeadScrapingSettingAccount::where('id', $item['sub_task_id'])->findOrEmpty()->toArray();
                        $item['name'] = $taskinfo['name'] ?? '';
                        break;
                    case DeviceEnum::TASK_SOURCE_WECHAT_CIRCLE_PUBLISH:
                        //sv_lead_scraping_setting_account
                        $taskinfo = AiWechatCircleTaskConfig::where('id', $item['sub_task_id'])->findOrEmpty()->toArray();
                        $item['name'] = $taskinfo['task_name'] ?? $item['task_name'];
                        break;
                    case DeviceEnum::TASK_SOURCE_WECHAT_CIRCLE_THUMB_COMMENT:
                        //sv_lead_scraping_setting_account
                        $taskinfo = SvDeviceCircleLikeReplyAccount::where('id', $item['sub_data_id'])->findOrEmpty()->toArray();
                        $item['name'] = $taskinfo['task_name'] ?? $item['task_name'];
                        break;
                    case DeviceEnum::TASK_SOURCE_CLUES_WECHAT:
                        //sv_crawling_manual_task
                        $taskinfo = SvCrawlingWechatTask::where('id', $item['sub_task_id'])->findOrEmpty()->toArray();
                        $item['name'] = $taskinfo['name'] ?? $item['task_name'];
                        break;
                    case DeviceEnum::TASK_SOURCE_WECHAT_RPA:
                        //sv_wechat_strategy
                        $taskinfo = SvWechatStrategy::where('id', $item['sub_task_id'])->findOrEmpty()->toArray();
                        $item['name'] = $taskinfo['task_name'] ?? $item['task_name'];
                        break;
                    case DeviceEnum::TASK_SOURCE_SAME_CITY_EXPOSURE:
                        //sv_city_exposure_task_account
                        $taskinfo = SvCityExposureTaskAccount::where('id', $item['sub_task_id'])->findOrEmpty()->toArray();
                        $item['name'] = $taskinfo['name'] ?? '';
                        break;
                    case DeviceEnum::TASK_SOURCE_SAME_CITY_CUTOFF:
                        //sv_city_touch_task_account
                        $taskinfo = SvCityTouchTaskAccount::where('id', $item['sub_task_id'])->findOrEmpty()->toArray();
                        $item['name'] = $taskinfo['name'] ?? '';
                        break;
                    case DeviceEnum::TASK_SOURCE_GROUP_BUY:
                        //sv_group_buy_task_account
                        $taskinfo = SvGroupBuyTaskAccount::where('id', $item['sub_task_id'])->findOrEmpty()->toArray();
                        $item['name'] = $taskinfo['name'] ?? '';
                        break;
                    case DeviceEnum::TASK_SOURCE_SPH_THUMB:
                        //sv_sph_thumb_task_account
                        $taskinfo = SvDeviceTakeOverTaskAccount::where('id', $item['sub_task_id'])->findOrEmpty()->toArray();
                        if (!$taskinfo) {
                            $item['name'] = '';
                            break;
                        }
                        $item['name'] = SvDeviceTakeOverTask::where('id', $taskinfo['take_over_id'])->value('task_name') ?? $item['task_name'];
                        break;
                    case DeviceEnum::TASK_SOURCE_VIRAL_REWRITER:
                        //sv_viral_rewriter_task_account
                        $taskinfo = SvDeviceViral::where('id', $item['sub_task_id'])->findOrEmpty()->toArray();
                        $item['name'] = $taskinfo['task_name'] ?? '';
                        break;    
                    case DeviceEnum::TASK_SOURCE_PRECISE_CLUES:
                        //sv_precise_clues_task_account
                        $taskinfo = SvDevicePreciseClues::where('id', $item['sub_task_id'])->findOrEmpty()->toArray();
                        $item['name'] = $taskinfo['task_name'] ?? '';
                        break;
                    case DeviceEnum::TASK_SOURCE_DY_SEARCH:
                        $taskinfo = SvDySearchTask::where('id', $item['sub_task_id'])->findOrEmpty()->toArray();
                        $item['name'] = $taskinfo['name'] ?? '';
                        break;
                    case DeviceEnum::TASK_SOURCE_DY_SEARCH_WECHAT:
                        $taskinfo = SvDySearchTask::where('id', $item['sub_task_id'])->findOrEmpty()->toArray();
                        $item['name'] = $taskinfo['name'] ?? $item['task_name'];
                        break;
                    case DeviceEnum::TASK_SOURCE_DY_COMMENT_LEADS:
                        $taskinfo = SvLeadScrapingSettingAccount::where('id', $item['sub_task_id'])->findOrEmpty()->toArray();
                        $item['name'] = $taskinfo['name'] ?? $item['task_name'];
                        break;
                    case DeviceEnum::TASK_SOURCE_DY_COMMENT_LEADS_WECHAT:
                        $taskinfo = SvLeadScrapingSetting::where('id', $item['sub_task_id'])->findOrEmpty()->toArray();
                        $item['name'] = $taskinfo['name'] ?? $item['task_name'];
                        break;
                    default:
                        break;
                }
                if ($item['name'] === '' || $item['name'] === null) {
                    $item['name'] = $item['task_name'] ?? '';
                }


                return $item;
            })
            ->toArray();
    }


    /**
     * @notes  获取数量
     * @return int
     */
    public function count(): int
    {
        return SvDeviceTask::alias('dt')
            ->where($this->searchWhere)
            ->count();
    }
}
