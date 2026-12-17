<?php
/**
 * 口播下发闪剪前压换行（不连库）
 */

require dirname(__DIR__) . '/app/common/service/ai/OralCopySanitizer.php';

use app\common\service\ai\OralCopySanitizer;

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

$raw = "周末出去玩最容易踩的一个坑，订贵了酒店都排不上号。真坑是行程排太满。\n\n好多人一出门就想把景点全打卡。\n\n旅行这事儿，少即是多。";
check(
    '空行压掉并接上句',
    OralCopySanitizer::flattenForClip($raw),
    '周末出去玩最容易踩的一个坑，订贵了酒店都排不上号。真坑是行程排太满。好多人一出门就想把景点全打卡。旅行这事儿，少即是多。'
);
check('无换行原样', OralCopySanitizer::flattenForClip('今天分享一个护肤顺序。'), '今天分享一个护肤顺序。');
check('字面量\\\\n', OralCopySanitizer::flattenForClip("第一句。\\n\\n第二句。"), '第一句。第二句。');
check('空串', OralCopySanitizer::flattenForClip("  \n\n  "), '');
check('数组口播压空行', OralCopySanitizer::flattenOralContent(["第一句。\n\n第二句。"]), ['第一句。第二句。']);
check('JSON 不压', OralCopySanitizer::flattenOralContent("{\"a\":1}\n"), "{\"a\":1}\n");

echo $fail === 0 ? "OK {$ok}\n" : "FAILED {$fail} / " . ($ok + $fail) . "\n";
exit($fail === 0 ? 0 : 1);
