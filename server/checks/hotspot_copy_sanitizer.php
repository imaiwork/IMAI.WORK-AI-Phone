<?php
/**
 * 热点口播：剥「热点标题/热点文案」栏目，并压掉空行（不连库）
 */

require dirname(__DIR__) . '/app/common/service/ai/OralCopySanitizer.php';
require dirname(__DIR__) . '/app/common/service/hotspot/HotspotCopySanitizer.php';

use app\common\service\hotspot\HotspotCopySanitizer;

$fail = 0;
$ok = 0;
function check(string $name, $actual, $expect): void
{
    global $fail, $ok;
    if ($actual === $expect) {
        $ok++;
        return;
    }
    $fail++;
    echo "FAIL {$name}\n  期望: " . var_export($expect, true) . "\n  实际: " . var_export($actual, true) . "\n";
}

$raw = "**① 热点标题：**\n导演在抖音“有问必答”，装修行业最该学的是这份底气\n\n**② 热点文案：**\n\n匿名玩家导演王巍在抖音搞“有问必答”。\n\n这事挺有意思。";
$parsed = HotspotCopySanitizer::parseLabeled($raw);
check('拆出标题', $parsed['title'] ?? null, '导演在抖音“有问必答”，装修行业最该学的是这份底气');
check('拆出正文并无空行', $parsed['script'] ?? null, '匿名玩家导演王巍在抖音搞“有问必答”。这事挺有意思。');

$oral = "二十届五中全会公报里，有个词我反复看了好几遍——自我革命。\n\n全会说了，党找到两个答案。";
check('纯口播只压空行', HotspotCopySanitizer::cleanScript($oral), '二十届五中全会公报里，有个词我反复看了好几遍——自我革命。全会说了，党找到两个答案。');
check('JSON 形态不误拆', HotspotCopySanitizer::parseLabeled('{"title2":"a","script":"b"}'), null);
check('标题去星号', HotspotCopySanitizer::cleanTitle('**自我革命**'), '自我革命');

echo $fail === 0 ? "OK {$ok}\n" : "FAILED {$fail} / " . ($ok + $fail) . "\n";
exit($fail === 0 ? 0 : 1);
