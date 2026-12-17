<?php

require dirname(__DIR__) . '/app/common/service/CopyToneGuard.php';
require dirname(__DIR__) . '/app/common/service/CopyCtaGuard.php';
require dirname(__DIR__) . '/app/common/service/CopyWelfareGuard.php';
require dirname(__DIR__) . '/app/common/service/CopyViolationGuard.php';
require dirname(__DIR__) . '/app/common/service/CopyGuard.php';

use app\common\service\CopyGuard;
use app\common\service\CopyToneGuard;

function check(string $name, bool $ok): void
{
    echo ($ok ? 'OK  ' : 'FAIL') . ' ' . $name . PHP_EOL;
    if (!$ok) {
        exit(1);
    }
}

$oral = '旅游出行这事儿，55想带你看看路上真实的风景。活泼开朗的55，陪你把每次出发都想明白。';
$clean = CopyToneGuard::sanitizeText($oral);
check('去掉活泼开朗的', !str_contains($clean, '活泼开朗') && str_contains($clean, '55'));
check('保留旅途正文', str_contains($clean, '真实的风景'));

$way = CopyToneGuard::sanitizeText('我是做英语早教的小王，一直都用温柔亲切的方式带小朋友磨耳朵。');
check('去掉用温柔亲切的方式', !str_contains($way, '温柔亲切') && str_contains($way, '带小朋友磨耳朵'));

$title = CopyToneGuard::sanitizeText('活泼开朗家装博主安利，家居美容高性价比好物放心选购');
check('去掉标题风格前缀', !str_contains($title, '活泼开朗') && str_contains($title, '家装博主'));

$keep = CopyToneGuard::sanitizeText('周末出去玩最容易踩的一个坑，真坑是行程排太满。这家店很接地气。');
check('正常口播不改', $keep === '周末出去玩最容易踩的一个坑，真坑是行程排太满。这家店很接地气。');

$json = CopyToneGuard::sanitizeText("{\"a\":\"活泼开朗的55\"}\n");
check('JSON 不洗', $json === "{\"a\":\"活泼开朗的55\"}\n");

$lead = CopyToneGuard::ipLead('55', '活泼开朗');
check('keywords 不再写希望以某某的语气', !str_contains($lead, '希望以') && str_contains($lead, '禁止把「活泼开朗」'));

$keywords = CopyGuard::appendToKeywords('测试口播');
check('keywords 含风格标签规则', str_contains($keywords, CopyToneGuard::PROMPT));
check('keywords 不重复写入', CopyGuard::appendToKeywords($keywords) === $keywords);

$viaGuard = CopyGuard::sanitizeText($oral);
check('CopyGuard 出口也清', !str_contains($viaGuard, '活泼开朗'));
check('promptBlock 含风格标签规则', str_contains(CopyGuard::promptBlock(), CopyToneGuard::PROMPT));

echo "全部通过\n";
