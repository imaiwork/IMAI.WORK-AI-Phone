<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use app\common\service\sv\XhsPrivateMessageInboundFilter as F;

$pass = 0;
$fail = 0;

function check(string $name, bool $ok): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "ok  $name\n";
        return;
    }
    $fail++;
    echo "FAIL  $name\n";
}

[$text, $type] = F::parse('你好 && 1');
check('parse type 1', $text === '你好' && $type === 1);

[$text, $type] = F::parse('未知 && 3');
check('parse type 3', $text === '未知' && $type === 3);

[$text, $type] = F::parse('纯文本');
check('parse default type 1', $text === '纯文本' && $type === 1);

check('type 3 skip', F::skipReason('随便', 3) === 'type 3 未知消息');
check('empty skip', F::skipReason('', 1) === '空正文');
check('未知 skip', F::skipReason('未知', 1) === '正文为未知');
check('互关系统提示 skip', F::skipReason('我们已相互关注，开始聊天吧', 1) !== null);
check('开始聊天吧 skip', F::isSystemPrompt('开始聊天吧'));
check('真实文本不跳过', F::skipReason('这店咖喱真的绝了', 1) === null);
check('type 1 文本可回', F::isType1Text('想了解报价', 1));
check('type 3 不可当 type 1', F::isType1Text('想了解报价', 3) === false);
check('用户说开始聊天不误伤长句', F::isType1Text('我们开始聊天吧，我想问下价格', 1));

check('连续重复去重', F::dedupeConsecutive(['你好', '你好', '在吗']) === ['你好', '在吗']);
check('空串去掉', F::dedupeConsecutive(['', '你好', '  ']) === ['你好']);

if ($fail > 0) {
    echo "xhs_private_message_inbound_filter: $fail failed, $pass passed\n";
    exit(1);
}
echo "xhs_private_message_inbound_filter: ok ($pass)\n";
