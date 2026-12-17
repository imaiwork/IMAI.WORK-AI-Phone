<?php

namespace app\common\service\chat;

use app\common\enum\ChatEnum;
use app\common\model\chat\ModelsCost;

/**
 * 智能体/对话发给中台前的模型别名纠正。
 *
 * 智能体保存的是 models_cost.alias（例如界面 Gemini3.0 → gemma-3-4b-it）。
 * 中台渠道已经不认这些旧名。纠正发生在 ToolsService::setRequest，
 * 所有打 /api/chat/completions 的请求都会改写，不依赖中台发版。
 * 计费仍按智能体原来的 alias 行。
 */
class ChatModelUpstreamAlias
{
    /**
     * 旧别名 => 按优先级尝试的中台模型名。
     * 优先用本地已启用的计费行，避免映射到尚未同步的模型。
     *
     * @var array<string, string[]>
     */
    private const CANDIDATES = [
        'deepseek' => ['deepseek-v4-pro', 'deepseek-flash'],
        'deepseek-chat' => ['deepseek-v4-pro', 'deepseek-flash'],
        'gemma-3-4b-it' => [
            'gemini-3-flash-preview',
            'gemini-3-pro-preview',
            'gemini-3.1-pro-preview',
            'gemini-2.5-pro',
        ],
        'gemma-3-1b-it' => [
            'gemini-3-flash-preview',
            'gemini-3-pro-preview',
            'gemini-2.5-flash',
        ],
        'gemma-3-12b-it' => [
            'gemini-3-flash-preview',
            'gemini-3-pro-preview',
            'gemini-2.5-pro',
        ],
        'gemma-4-31b-it' => [
            'gemini-3.1-pro-preview',
            'gemini-3-pro-preview',
            'gemini-2.5-pro',
        ],
    ];

    public static function resolve(string $alias): string
    {
        $alias = trim($alias);
        if ($alias === '') {
            return $alias;
        }

        $candidates = self::CANDIDATES[strtolower($alias)] ?? [];
        if ($candidates === []) {
            return $alias;
        }

        foreach ($candidates as $candidate) {
            if (self::isEnabledChatAlias($candidate)) {
                return $candidate;
            }
        }

        return $candidates[0];
    }

    private static function isEnabledChatAlias(string $alias): bool
    {
        $row = ModelsCost::where('type', ChatEnum::MODEL_TYPE_CHAT)
            ->where('status', 1)
            ->where('alias', $alias)
            ->findOrEmpty();

        return !$row->isEmpty();
    }
}
