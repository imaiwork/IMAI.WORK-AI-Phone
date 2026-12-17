<?php

require dirname(__DIR__) . '/app/common/service/CopyWelfareGuard.php';
require dirname(__DIR__) . '/app/common/service/CopyViolationGuard.php';
require dirname(__DIR__) . '/app/common/service/CopyCtaGuard.php';
require dirname(__DIR__) . '/app/common/service/CopyToneGuard.php';
require dirname(__DIR__) . '/app/common/service/CopyGuard.php';

use app\common\service\CopyCtaGuard;
use app\common\service\CopyToneGuard;
use app\common\service\CopyGuard;
use app\common\service\CopyViolationGuard;

function check(string $name, bool $ok): void
{
    echo ($ok ? 'OK  ' : 'FAIL') . ' ' . $name . PHP_EOL;
    if (!$ok) {
        exit(1);
    }
}

$speech = '这款产品能治疗失眠，三天见效，无副作用，药效明显。';
$out = CopyViolationGuard::sanitizeText($speech);
check('口播去掉治疗', !str_contains($out, '治疗'));
check('口播去掉见效承诺', !str_contains($out, '见效') && !str_contains($out, '无副作用'));
check('口播改成调理改善', str_contains($out, '调理') && str_contains($out, '逐步改善'));
check('口播保留产品主语', str_contains($out, '这款产品'));

$ok = '欢迎到店看样了解护理和日常保养，有需要随时咨询。';
check('正常口播不改', CopyViolationGuard::sanitizeText($ok) === $ok);

$keywords = CopyGuard::appendToKeywords('门店获客口播');
check('keywords 含违规词规则', str_contains($keywords, CopyViolationGuard::PROMPT));
check('keywords 含福利规则', str_contains($keywords, '【硬性禁止·获客福利】'));
check('keywords 不重复写入', CopyGuard::appendToKeywords($keywords) === $keywords);

check('promptBlock 含审核规则', str_contains(CopyGuard::promptBlock(), CopyViolationGuard::PROMPT));
check('promptBlock 含硬导流规则', str_contains(CopyGuard::promptBlock(), CopyCtaGuard::PROMPT));
check('promptBlock 含风格标签规则', str_contains(CopyGuard::promptBlock(), CopyToneGuard::PROMPT));

$mixed = CopyGuard::sanitizeText('现在到店免费领礼，这个方法能治疗关节疼痛。');
check('福利和治疗一起清', !str_contains($mixed, '免费领') && !str_contains($mixed, '治疗'));

$ads = CopyViolationGuard::sanitizeText('国家级品牌，销量第一，最好的选择，医院推荐，零甲醛，无毒无害。');
check('去掉国家级和第一', !str_contains($ads, '国家级') && !str_contains($ads, '销量第一'));
check('去掉最好的和医院推荐', !str_contains($ads, '最好的') && !str_contains($ads, '医院推荐'));
check('去掉零甲醛无毒', !str_contains($ads, '零甲醛') && !str_contains($ads, '无毒无害'));
check('改成中性说法', str_contains($ads, '专业') && str_contains($ads, '口碑之选') && str_contains($ads, '更合适的'));

$keep = '第一次到店最好先看样，再决定方案。';
check('日常第一和最好先不改', CopyViolationGuard::sanitizeText($keep) === $keep);

$review = CopyViolationGuard::sanitizeText('这套方案吊打同行，不看后悔，还能躺着瘦。');
check('去掉贬低和诱导', !str_contains($review, '吊打') && !str_contains($review, '不看后悔') && !str_contains($review, '躺着瘦'));

echo "全部通过\n";
