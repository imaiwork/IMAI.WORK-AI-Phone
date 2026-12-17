<?php

require dirname(__DIR__) . '/app/common/service/CopyCtaGuard.php';
require dirname(__DIR__) . '/app/common/service/CopyToneGuard.php';
require dirname(__DIR__) . '/app/common/service/CopyWelfareGuard.php';
require dirname(__DIR__) . '/app/common/service/CopyViolationGuard.php';
require dirname(__DIR__) . '/app/common/service/CopyGuard.php';

use app\common\service\CopyCtaGuard;
use app\common\service\CopyGuard;

function check(string $name, bool $ok): void
{
    echo ($ok ? 'OK  ' : 'FAIL') . ' ' . $name . PHP_EOL;
    if (!$ok) {
        exit(1);
    }
}

$dm = CopyCtaGuard::sanitizeText('今天分享三个技巧，有问题私信我，记得点关注！');
check('去掉私信我', !str_contains($dm, '私信我'));
check('去掉点关注', !str_contains($dm, '点关注'));
check('保留正文', str_contains($dm, '三个技巧'));

$cart = CopyCtaGuard::sanitizeText('看完觉得有用，戳购物车，评论区有链接。');
check('购物车软化', !str_contains($cart, '戳购物车') && !str_contains($cart, '评论区有链接'));

$cta = CopyCtaGuard::sanitizeCtaLine('有问题私信我');
check('固定引导句软化', !str_contains($cta, '私信我') && str_contains($cta, '评论'));

$action = CopyCtaGuard::softenDesiredActionLabel('咨询我');
check('人设目标软化', str_contains($action, '勿写私信'));

$keywords = CopyGuard::appendToKeywords('测试口播');
check('keywords 含硬导流规则', str_contains($keywords, CopyCtaGuard::PROMPT));

$mixed = CopyGuard::sanitizeText('这个方法能治疗失眠，有问题私信我。');
check('与治疗词一起清', !str_contains($mixed, '治疗') && !str_contains($mixed, '私信我'));

echo "全部通过\n";