<?php

declare(strict_types=1);

namespace app\common\model\sv;

use app\common\model\BaseModel;
use think\model\concern\SoftDelete;

class SvDyCommentLeadsFilterHistory extends BaseModel
{
    use SoftDelete;

    protected $name = 'sv_dy_comment_leads_filter_history';
    protected $deleteTime = 'delete_time';

    public function setSearchKeywordsAttr($value)
    {
        return is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : $value;
    }

    public function getSearchKeywordsAttr($value)
    {
        return self::decodeJsonList($value);
    }

    public function setMatchKeywordsAttr($value)
    {
        return is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : $value;
    }

    public function getMatchKeywordsAttr($value)
    {
        return self::decodeJsonList($value);
    }

    public function setRemarksAttr($value)
    {
        return is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : $value;
    }

    public function getRemarksAttr($value)
    {
        return self::decodeJsonList($value);
    }

    /**
     * @param mixed $value
     * @return array<int, string>
     */
    private static function decodeJsonList($value): array
    {
        if (is_array($value)) {
            return array_values($value);
        }
        if ($value === null || $value === '') {
            return [];
        }
        $decoded = json_decode((string)$value, true);
        return is_array($decoded) ? array_values($decoded) : [];
    }
}
