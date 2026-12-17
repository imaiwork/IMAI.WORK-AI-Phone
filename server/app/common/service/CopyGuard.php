<?php

namespace app\common\service;

/**
 * 文案生成统一出口：获客福利禁止 + 平台审核违规词 + 硬导流结尾软化 + 风格标签禁止直出。
 * 生成前写入硬性约束，生成后再清漏网词，覆盖口播、发布文案、标题和智能体出稿。
 */
class CopyGuard
{
    public static function promptBlock(): string
    {
        return CopyWelfareGuard::PROMPT . "\n" . CopyViolationGuard::PROMPT . "\n" . CopyCtaGuard::PROMPT . "\n" . CopyToneGuard::PROMPT;
    }

    public static function appendToKeywords(string $keywords): string
    {
        return CopyToneGuard::appendToKeywords(
            CopyCtaGuard::appendToKeywords(
                CopyViolationGuard::appendToKeywords(CopyWelfareGuard::appendToKeywords($keywords))
            )
        );
    }

    /**
     * @param mixed $contents
     */
    public static function attachToContents($contents): array
    {
        return CopyToneGuard::attachToContents(
            CopyCtaGuard::attachToContents(
                CopyViolationGuard::attachToContents(CopyWelfareGuard::attachToContents($contents))
            )
        );
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    public static function sanitizeValue($value)
    {
        return CopyToneGuard::sanitizeValue(
            CopyCtaGuard::sanitizeValue(
                CopyWelfareGuard::sanitizeValue(CopyViolationGuard::sanitizeValue($value))
            )
        );
    }

    public static function sanitizeText(string $text): string
    {
        return CopyToneGuard::sanitizeText(
            CopyCtaGuard::sanitizeText(
                CopyWelfareGuard::sanitizeText(CopyViolationGuard::sanitizeText($text))
            )
        );
    }

    public static function sanitizeReportJson(string $json): string
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return self::sanitizeText($json);
        }
        return json_encode(self::sanitizeValue($decoded), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
