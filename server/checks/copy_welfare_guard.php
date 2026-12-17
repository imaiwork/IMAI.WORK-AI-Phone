<?php

require dirname(__DIR__) . '/app/common/service/CopyWelfareGuard.php';

use app\common\service\CopyWelfareGuard;

function check(string $name, bool $ok): void
{
    echo ($ok ? 'OK  ' : 'FAIL') . ' ' . $name . PHP_EOL;
    if (!$ok) {
        exit(1);
    }
}

$funnel = 'AI自动送出《江门业主专属公家装选品攻略+到店免费领公牛插排福利》，建立初步信任链';
$funnelOut = CopyWelfareGuard::sanitizeText($funnel);
check('漏斗文案去掉自动送攻略', !CopyWelfareGuard::looksLikeWelfare($funnelOut));
check('漏斗文案去掉书名号攻略', !str_contains($funnelOut, '攻略') && !str_contains($funnelOut, '免费领'));
check('漏斗回落专业讲解', $funnelOut === CopyWelfareGuard::FALLBACK_FUNNEL);

$copy = '江门最近要装修新房、翻新二手房的朋友注意啦，我是江门公牛开关专卖店的。咱们店卖全列公牛家装产品，不管是普通墙壁开关、灯具照明，还是智能门锁、智能晾衣架、全屋智能开关都有。公牛是国民大品牌，产品质量可靠，我这是江门本地专卖店，售后也有保障。现在到店看样就能免费领公牛迷你插排，地址就在左下角定位，直接导航过来就行。';
$copyOut = CopyWelfareGuard::sanitizeText($copy);
check('门店文案去掉免费领插排', !CopyWelfareGuard::looksLikeWelfare($copyOut) && !str_contains($copyOut, '免费领'));
check('门店文案保留到店看样引导', str_contains($copyOut, '江门公牛开关专卖店') && str_contains($copyOut, '左下角定位'));

$ok = '欢迎到店看样了解公牛开关和智能家装方案，有需要随时咨询。';
check('正常获客文案不改', CopyWelfareGuard::sanitizeText($ok) === $ok);

$welfare = '本周到店福利：自动送攻略，进店即可免费领资料。';
$welfareOut = CopyWelfareGuard::sanitizeText($welfare);
check('到店福利/自动送攻略整句替换', !CopyWelfareGuard::looksLikeWelfare($welfareOut));
check('到店福利不含原词', !str_contains($welfareOut, '到店福利') && !str_contains($welfareOut, '自动送攻略') && !str_contains($welfareOut, '免费领'));

$keywords = CopyWelfareGuard::appendToKeywords('门店获客');
check('keywords 写入禁止规则', str_contains($keywords, CopyWelfareGuard::PROMPT));
check('keywords 不重复写入', CopyWelfareGuard::appendToKeywords($keywords) === $keywords);

$attached = CopyWelfareGuard::attachToContents(['ai_persona_local' => ['store_name' => '江门店']]);
check('报告 Content 带 generation_rule', ($attached['generation_rule'] ?? '') === CopyWelfareGuard::PROMPT);
check('报告原字段保留', ($attached['ai_persona_local']['store_name'] ?? '') === '江门店');

$report = CopyWelfareGuard::sanitizeValue([
    'funnel2Desc' => $funnel,
    'funnelTitle' => '从同城路人到忠实客户的转化漏斗',
]);
check('报告 JSON 漏斗字段已清洗', $report['funnel2Desc'] === CopyWelfareGuard::FALLBACK_FUNNEL);
check('报告标题不误伤', $report['funnelTitle'] === '从同城路人到忠实客户的转化漏斗');

$guide = '私信里发送避坑手册和指南手册，方便对方收藏。';
$guideOut = CopyWelfareGuard::sanitizeText($guide);
check('短话术去掉避坑手册', !str_contains($guideOut, '避坑手册') && !str_contains($guideOut, '指南手册'));

$agent = '你是本地门店评论区助理，用简短公开留言介绍产品和到店看样。可以私信发送避坑手册给意向客户，再把指南手册整理一份发给对方。回复时只谈产品和到店体验，不要承诺赠品。';
$agentOut = CopyWelfareGuard::sanitizeText($agent);
check('智能体提示词去掉手册钩子', !str_contains($agentOut, '避坑手册') && !str_contains($agentOut, '指南手册') && !str_contains($agentOut, '发送避坑'));
check('智能体提示词保留角色设定', str_contains($agentOut, '评论区助理') && str_contains($agentOut, '到店看样'));
check('智能体提示词不整段兜底', $agentOut !== CopyWelfareGuard::FALLBACK_COPY && mb_strlen($agentOut) > 40);

echo "全部通过\n";
