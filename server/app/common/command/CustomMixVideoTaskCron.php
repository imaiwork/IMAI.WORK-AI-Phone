<?php

namespace app\common\command;

use app\api\logic\customMix\TaskLogic;
use think\console\Command;
use think\console\Input;
use think\console\Output;

class CustomMixVideoTaskCron extends Command
{
    protected function configure()
    {
        $this->setName('custom_mix_video_task')
            ->setDescription('自定义新闻体视频生成');
    }

    protected function execute(Input $input, Output $output)
    {
        TaskLogic::checkTaskStatus();
        return true;
    }
}
