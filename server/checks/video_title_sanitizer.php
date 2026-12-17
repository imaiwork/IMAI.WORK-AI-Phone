<?php
/**
 * sn=8 视频标题清洗离线校验（不连库）
 */

require dirname(__DIR__) . '/app/common/service/ai/VideoTitleSanitizer.php';

use app\common\service\ai\VideoTitleSanitizer;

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

$dump = "教育主题视频标题（15-25字）：\n1. 教育孩子总踩坑？这3个方法值得收藏\n2. 90%家长忽略的教育真相，看完少走弯路\n3. 教育不是灌输，做好这4点孩子更主动";
check('编号列表取第一条', VideoTitleSanitizer::one($dump), '教育孩子总踩坑？这3个方法值得收藏');
check('干净标题原样', VideoTitleSanitizer::one('恢复实例失败？90%的人都忽略了这一步'), '恢复实例失败？90%的人都忽略了这一步');
check('批量清洗', VideoTitleSanitizer::list([$dump, '开店避坑指南，少走三年弯路']), [
    '教育孩子总踩坑？这3个方法值得收藏',
    '开店避坑指南，少走三年弯路',
]);

echo $fail === 0 ? "OK {$ok}\n" : "FAILED {$fail} / " . ($ok + $fail) . "\n";
exit($fail === 0 ? 0 : 1);
