<?php

namespace app\api\logic\aiPersona;

use app\api\logic\ApiLogic;
use app\api\logic\shanjian\ShanjianVideoSettingLogic;
use app\common\model\aiPersona\AiPersona;
use app\common\model\aiPersona\AiPersonaCopywritingLibrary;
use app\common\model\aiPersona\AiPersonaSynthesisConfig;
use app\common\model\aiPersona\CopywritingGroup;
use app\common\model\aiPersona\Material;
use app\common\model\aiPersona\MaterialGroup;
use app\common\model\aiPersona\AiPersonaCopywritingLibraryPlatformUse;
use app\common\model\aiPersona\AiPersonaCopywritingLibraryUseLog;
use app\common\model\shanjian\SystemMusicGroup;
use app\common\service\aiPersona\IdRoundRobinPicker;
use app\common\service\copywriting\CopyLibraryDriverGuard;
use app\common\service\SpreadsheetService;
use app\common\service\SystemMusicService;
use think\facade\Db;

class CopywritingLibraryLogic extends ApiLogic
{
    const USE_MODE_RANDOM = 1;
    const USE_MODE_SEQUENCE = 2;

    const REUSE_MODE_ONCE = 1;
    const REUSE_MODE_REPEAT = 2;

    /** 导入的视频驱动子库与人设生成类型不匹配时的确认文案 */
    const IMPORT_DRIVER_TYPE_MISMATCH_MESSAGE = CopyLibraryDriverGuard::MISMATCH_MESSAGE;

    public static function add(array $params): bool
    {
        try {
            $data = self::normalizeSaveData($params, self::$uid, AiPersonaCopywritingLibrary::SOURCE_MANUAL);
            if (self::isDuplicate($data)) {
                self::setError('相同文案已存在');
                return false;
            }

            $library = AiPersonaCopywritingLibrary::create($data);
            self::$returnData = $library->toArray();
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function batchAdd(array $params): bool
    {
        try {
            $personaId = (int)($params['persona_id'] ?? 0);
            self::assertPersona($personaId, self::$uid);

            $items = $params['items'] ?? [];
            if (!is_array($items) || empty($items)) {
                self::setError('请填写要添加的文案');
                return false;
            }

            $success = 0;
            $fail = 0;
            $failList = [];
            $insertRows = [];
            $seen = [];

            foreach (array_values($items) as $index => $item) {
                if (!is_array($item)) {
                    $fail++;
                    $failList[] = ['index' => $index, 'reason' => '文案格式不正确'];
                    continue;
                }
                try {
                    $item['persona_id'] = $personaId;
                    $item['library_type'] = $params['library_type'] ?? 0;
                    $item['driver_type'] = $params['driver_type'] ?? AiPersonaCopywritingLibrary::DRIVER_TYPE_NONE;
                    $data = self::normalizeSaveData($item, self::$uid, AiPersonaCopywritingLibrary::SOURCE_MANUAL);
                    $fingerprint = self::fingerprint($data);
                    if (isset($seen[$fingerprint]) || self::isDuplicate($data)) {
                        throw new \Exception('相同文案已存在');
                    }
                    $seen[$fingerprint] = true;
                    $insertRows[] = $data;
                    $success++;
                } catch (\Throwable $e) {
                    $fail++;
                    $failList[] = ['index' => $index, 'reason' => $e->getMessage()];
                }
            }

            if (!empty($insertRows)) {
                AiPersonaCopywritingLibrary::insertAll($insertRows);
            }

            self::$returnData = [
                'success' => $success,
                'fail' => $fail,
                'fail_list' => $failList,
            ];
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function update(array $params): bool
    {
        try {
            $library = AiPersonaCopywritingLibrary::where('id', (int)$params['id'])
                ->where('user_id', self::$uid)
                ->findOrEmpty();
            if ($library->isEmpty()) {
                self::setError('文案不存在');
                return false;
            }

            $merged = array_merge($library->toArray(), $params);
            $data = self::normalizeSaveData($merged, self::$uid, (int)$library->source);
            $data['id'] = (int)$library->id;
            if (self::isDuplicate($data, (int)$library->id)) {
                self::setError('相同文案已存在');
                return false;
            }

            unset($data['id'], $data['user_id'], $data['source'], $data['create_time'], $data['use_count'], $data['last_used_time']);
            $data['update_time'] = time();
            if ((int)($library->source_id ?? 0) > 0) {
                $data['edited'] = 1;
            }
            $library->save($data);
            self::$returnData = $library->refresh()->toArray();
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function detail(array $params): bool
    {
        try {
            $library = AiPersonaCopywritingLibrary::where('id', (int)$params['id'])
                ->where('user_id', self::$uid)
                ->findOrEmpty();
            if ($library->isEmpty()) {
                self::setError('文案不存在');
                return false;
            }

            self::$returnData = self::withBindingNames($library->toArray());
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function del(array $ids): bool
    {
        try {
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($id) {
                return $id > 0;
            })));
            if (empty($ids)) {
                self::setError('请选择要删除的文案');
                return false;
            }

            $delIds = AiPersonaCopywritingLibrary::whereIn('id', $ids)
                ->where('user_id', self::$uid)
                ->column('id');
            if (empty($delIds)) {
                self::setError('文案不存在');
                return false;
            }

            AiPersonaCopywritingLibrary::destroy($delIds);
            self::$returnData = ['id' => array_values($delIds)];
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * 把选中的视频驱动文案改到同一个文案分组。只改分组，不改文案内容，也不记成「已改过」。
     * copy_group_id 为 0 时回到未分组。一次只能移动同一种子类型。
     */
    public static function batchMoveGroup(array $params): bool
    {
        try {
            $personaId = (int)($params['persona_id'] ?? 0);
            self::assertPersona($personaId, self::$uid);
            $ids = array_values(array_unique(array_filter(array_map('intval', (array)($params['ids'] ?? [])), function ($id) {
                return $id > 0;
            })));
            if (!$ids) {
                self::setError('请选择要移动的文案');
                return false;
            }

            $rows = AiPersonaCopywritingLibrary::where('user_id', self::$uid)
                ->where('persona_id', $personaId)
                ->whereIn('id', $ids)
                ->field('id,library_type,driver_type')
                ->select()
                ->toArray();
            if (count($rows) !== count($ids)) {
                self::setError('文案不存在');
                return false;
            }
            $libraryTypes = array_values(array_unique(array_map('intval', array_column($rows, 'library_type'))));
            $driverTypes = array_values(array_unique(array_map('intval', array_column($rows, 'driver_type'))));
            if ($libraryTypes !== [AiPersonaCopywritingLibrary::LIBRARY_TYPE_VIDEO_DRIVER] || count($driverTypes) !== 1) {
                self::setError('只能移动同一种视频驱动文案');
                return false;
            }

            $groupId = max(0, (int)($params['copy_group_id'] ?? 0));
            if ($groupId > 0 && !CopywritingGroupLogic::owns(self::$uid, $personaId, $groupId, $driverTypes[0])) {
                self::setError('文案分组不存在');
                return false;
            }

            $count = (int)AiPersonaCopywritingLibrary::where('user_id', self::$uid)
                ->where('persona_id', $personaId)
                ->whereIn('id', $ids)
                ->update([
                    'copy_group_id' => $groupId,
                    'update_time' => time(),
                ]);
            self::$returnData = ['count' => $count];
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * 一键清理：软删除当前人设下「当前类型」的全部文案（视频驱动按子类型，发布文案整体）。
     * 只清文案行，不动使用记录；清理后同类型文案可重新导入/新增。
     */
    public static function clean(array $params): bool
    {
        try {
            $personaId = (int)($params['persona_id'] ?? 0);
            $scope = self::cleanScopeWhere(
                (int)($params['library_type'] ?? 0),
                (int)($params['driver_type'] ?? 0)
            );
            if ($scope === null) {
                self::setError('文案库类型或驱动类型不正确');
                return false;
            }
            self::assertPersona($personaId, self::$uid);

            $where = array_merge([['user_id', '=', self::$uid], ['persona_id', '=', $personaId]], $scope);
            // 批量软删：条数可能上千，逐条 destroy 会退化成 N 次 UPDATE；
            // 受影响行数即真实清理条数（筛选条件带 delete_time IS NULL，命中行必然被改成新时间戳）
            $deleted = (int)AiPersonaCopywritingLibrary::where($where)->update(['delete_time' => time()]);
            self::$returnData = ['deleted_count' => max(0, $deleted)];
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * 一键清理的落库筛选条件：发布文案清整库（该库不应再有子类型），
     * 视频驱动必须带具体子类型（0 会一条都清不到，直接判非法）。
     * 返回 null = 参数非法。
     */
    public static function cleanScopeWhere(int $libraryType, int $driverType): ?array
    {
        if ($libraryType === AiPersonaCopywritingLibrary::LIBRARY_TYPE_PUBLISH) {
            // 发布文案没有子类型：不清 driver_type，避免历史脏数据落在筛选外清不掉
            return [['library_type', '=', AiPersonaCopywritingLibrary::LIBRARY_TYPE_PUBLISH]];
        }
        if ($libraryType !== AiPersonaCopywritingLibrary::LIBRARY_TYPE_VIDEO_DRIVER) {
            return null;
        }
        $driveTypes = [
            AiPersonaCopywritingLibrary::DRIVER_TYPE_NEWS,
            AiPersonaCopywritingLibrary::DRIVER_TYPE_ORAL,
            AiPersonaCopywritingLibrary::DRIVER_TYPE_MATERIAL_MIXCUT,
        ];
        if (!in_array($driverType, $driveTypes, true)) {
            return null;
        }
        return [
            ['library_type', '=', AiPersonaCopywritingLibrary::LIBRARY_TYPE_VIDEO_DRIVER],
            ['driver_type', '=', $driverType],
        ];
    }

    public static function import(array $params, string $fileUrl): bool
    {
        $tempFile = '';
        try {
            self::assertPersona((int)$params['persona_id'], self::$uid);
            $matched = self::isImportDriverTypeMatched(
                (int)$params['persona_id'],
                (int)$params['library_type'],
                (int)$params['driver_type']
            );
            if (!$matched && (int)($params['force'] ?? 0) !== 1) {
                self::setError(self::IMPORT_DRIVER_TYPE_MISMATCH_MESSAGE);
                return false;
            }
            $tempFile = self::downloadImportFile($fileUrl);
            $rows = self::loadImportRows($tempFile);

            $layout = self::resolveImportLayout(
                (int)$params['library_type'],
                (int)$params['driver_type'],
                $rows[4] ?? []
            );
            if ($layout['error'] !== '') {
                self::setError($layout['error']);
                return false;
            }
            $startRow = $layout['start_row'];
            $warnings = $layout['warnings'];
            $params['_import_layout'] = $layout['layout'];
            // 背景音乐列按表头定位（新闻体 E 列 / 口播与素材混剪 F 列），没这一列就整列不绑定
            $params['_import_music_col'] = (string)($layout['music_col'] ?? '');
            $params['_import_material_col'] = (string)($layout['material_col'] ?? '');
            $params['_import_copy_col'] = (string)($layout['copy_col'] ?? '');
            $params['_import_group_map'] = self::musicGroupNameMap();
            $params['_import_material_group_map'] = self::materialGroupNameMap(
                (int)$params['persona_id'],
                self::$uid
            );
            $params['_import_copy_group_map'] = self::copyGroupNameMap(
                (int)$params['persona_id'],
                self::$uid,
                (int)$params['driver_type']
            );

            $success = 0;
            $fail = 0;
            $failList = [];
            $insertRows = [];
            $seen = [];
            $warnedGroups = [];
            $warnedMaterialGroups = [];
            $warnedCopyGroups = [];
            $now = time();

            foreach ($rows as $rowNo => $row) {
                if ($rowNo < $startRow) {
                    continue;
                }
                if (self::rowIsEmpty($row)) {
                    continue;
                }
                try {
                    $data = self::buildImportRow($params, $row, self::$uid, $now);
                    $fingerprint = self::fingerprint($data);
                    if (isset($seen[$fingerprint])) {
                        throw new \Exception('相同文案已存在');
                    }
                    $seen[$fingerprint] = true;
                    $existingId = self::duplicateId($data);
                    if ($existingId > 0) {
                        // 同一条文案再导入时不新增，只把这次对上的分组补绑上去
                        if (!self::bindImportedGroups($existingId, $data, $now)) {
                            throw new \Exception('相同文案已存在');
                        }
                    } else {
                        $insertRows[] = $data;
                    }
                    $success++;

                    // 分组名匹配不上不算错误（按未绑定处理），只提示一次，避免整列刷屏
                    $musicName = self::readImportMusicGroupName($params, $row);
                    if ($musicName !== ''
                        && !isset($params['_import_group_map'][$musicName])
                        && !isset($warnedGroups[$musicName])
                    ) {
                        $warnedGroups[$musicName] = true;
                        $warnings[] = '背景音乐分组「' . $musicName . '」不存在，已按未绑定处理';
                    }
                    $materialName = self::readImportMaterialGroupName($params, $row);
                    if ((int)$params['library_type'] !== AiPersonaCopywritingLibrary::LIBRARY_TYPE_PUBLISH
                        && $materialName !== ''
                        && !isset($params['_import_material_group_map'][$materialName])
                        && !isset($warnedMaterialGroups[$materialName])
                    ) {
                        $warnedMaterialGroups[$materialName] = true;
                        $warnings[] = '素材分组「' . $materialName . '」名称未对上，已按未绑定导入';
                    }
                    $copyName = self::readImportCopyGroupName($params, $row);
                    if ((int)$params['library_type'] !== AiPersonaCopywritingLibrary::LIBRARY_TYPE_PUBLISH
                        && $copyName !== ''
                        && !isset($params['_import_copy_group_map'][$copyName])
                        && !isset($warnedCopyGroups[$copyName])
                    ) {
                        $warnedCopyGroups[$copyName] = true;
                        $warnings[] = '文案分组「' . $copyName . '」名称未对上，已按未绑定导入';
                    }
                } catch (\Throwable $e) {
                    $fail++;
                    $failList[] = [
                        'row' => $rowNo,
                        'reason' => $e->getMessage(),
                    ];
                }
            }

            if (!empty($insertRows)) {
                AiPersonaCopywritingLibrary::insertAll($insertRows);
            }

            self::$returnData = [
                'success' => $success,
                'fail' => $fail,
                'fail_list' => $failList,
                'warnings' => $warnings,
            ];
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        } finally {
            if ($tempFile !== '' && is_file($tempFile)) {
                @unlink($tempFile);
            }
        }
    }

    private static function downloadImportFile(string $url): string
    {
        $url = trim($url);
        $urlParts = parse_url($url);
        if (!is_array($urlParts) || empty($urlParts['scheme']) || empty($urlParts['host'])) {
            throw new \Exception('导入文件链接格式不正确');
        }

        $scheme = strtolower((string)$urlParts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \Exception('导入文件链接仅支持 HTTP 或 HTTPS');
        }
        if (isset($urlParts['user']) || isset($urlParts['pass'])) {
            throw new \Exception('导入文件链接不能包含认证信息');
        }

        $extension = strtolower(pathinfo((string)($urlParts['path'] ?? ''), PATHINFO_EXTENSION));
        if (!in_array($extension, ['xls', 'xlsx'], true)) {
            throw new \Exception('仅支持 xls、xlsx 格式的导入文件');
        }

        $host = trim((string)$urlParts['host'], '[]');
        $ip = self::resolvePublicIp($host);
        $port = isset($urlParts['port']) ? (int)$urlParts['port'] : ($scheme === 'https' ? 443 : 80);
        if (!in_array($port, [80, 443], true)) {
            throw new \Exception('导入文件链接端口不受支持');
        }

        $tempFile = tempnam(sys_get_temp_dir(), 'copywriting_import_');
        if ($tempFile === false) {
            throw new \Exception('创建导入临时文件失败');
        }

        $fp = fopen($tempFile, 'wb');
        if ($fp === false) {
            @unlink($tempFile);
            throw new \Exception('创建导入临时文件失败');
        }

        $maxBytes = 20 * 1024 * 1024;
        $downloadedBytes = 0;
        $fileTooLarge = false;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'IMAICC-Copywriting-Importer/1.0',
            CURLOPT_RESOLVE => [sprintf('%s:%d:%s', $host, $port, $ip)],
            CURLOPT_WRITEFUNCTION => static function ($curl, string $data) use ($fp, $maxBytes, &$downloadedBytes, &$fileTooLarge) {
                $length = strlen($data);
                $downloadedBytes += $length;
                if ($downloadedBytes > $maxBytes) {
                    $fileTooLarge = true;
                    return 0;
                }
                return fwrite($fp, $data);
            },
        ]);

        $success = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);
        fclose($fp);

        if ($fileTooLarge) {
            @unlink($tempFile);
            throw new \Exception('导入文件不能超过20MB');
        }
        if ($success === false || $httpCode !== 200) {
            @unlink($tempFile);
            throw new \Exception($httpCode >= 300 && $httpCode < 400
                ? '导入文件链接不允许重定向'
                : '下载导入文件失败' . ($curlError !== '' ? '：' . $curlError : "（HTTP {$httpCode}）"));
        }
        if (!is_file($tempFile) || filesize($tempFile) === 0) {
            @unlink($tempFile);
            throw new \Exception('导入文件为空');
        }

        return $tempFile;
    }

    private static function resolvePublicIp(string $host): string
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = [$host];
        } else {
            $ips = gethostbynamel($host) ?: [];
        }
        if (empty($ips)) {
            throw new \Exception('导入文件域名解析失败');
        }

        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return $ip;
            }
        }

        throw new \Exception('导入文件链接不能指向内网地址');
    }

    public static function consumeVideoCopywriting(int $userId, int $personaId, int $shanjianType, $config): ?array
    {
        $driverType = AiPersonaCopywritingLibrary::driverTypeByShanjianType($shanjianType);
        return self::consumeCopywriting(
            $userId,
            $personaId,
            AiPersonaCopywritingLibrary::LIBRARY_TYPE_VIDEO_DRIVER,
            $driverType,
            (int)self::configValue($config, 'library_use_mode', self::USE_MODE_RANDOM),
            (int)self::configValue($config, 'library_reuse_mode', self::REUSE_MODE_ONCE),
            AiPersonaSynthesisConfig::resolveTypeCopywritingGroupIds($config, $shanjianType)
        );
    }

    public static function consumePublishCopywriting(int $userId, int $personaId, $config, int $platform): ?array
    {
        return self::consumePublishCopywritingByPlatform(
            $userId,
            $personaId,
            $platform,
            (int)self::configValue($config, 'library_use_mode', self::USE_MODE_RANDOM),
            (int)self::configValue($config, 'library_reuse_mode', self::REUSE_MODE_ONCE)
        );
    }

    /**
     * 内容发布某平台的 generate_mode / library_use_mode / library_reuse_mode 变更时，
     * 仅清零该平台的发布文案使用次数，不影响其他平台。
     */
    public static function resetPublishPlatformUseCounts(int $personaId, array $platforms): void
    {
        $platforms = array_values(array_unique(array_filter(array_map('intval', $platforms))));
        if ($personaId <= 0 || empty($platforms)) {
            return;
        }

        AiPersonaCopywritingLibraryPlatformUse::where('persona_id', $personaId)
            ->whereIn('platform', $platforms)
            ->update([
                'use_count' => 0,
                'last_used_time' => 0,
                'update_time' => time(),
            ]);
    }

    /**
     * AI合成规则文案来源/使用方式/随机规则变更时，重置该人设视频驱动文案库使用次数。
     */
    public static function resetVideoDriverUseCounts(int $personaId): void
    {
        if ($personaId <= 0) {
            return;
        }

        AiPersonaCopywritingLibrary::where('persona_id', $personaId)
            ->where('library_type', AiPersonaCopywritingLibrary::LIBRARY_TYPE_VIDEO_DRIVER)
            ->update([
                'use_count' => 0,
                'last_used_time' => 0,
                'update_time' => time(),
            ]);
    }

    /**
     * 合成配置文案库相关规则是否变更（文案来源/使用方式/随机规则）。
     */
    public static function hasVideoLibraryRuleChanged($oldConfig, $newConfig): bool
    {
        $oldSource = (int)self::configValue($oldConfig, 'copywriting_source', 0);
        $newSource = (int)self::configValue($newConfig, 'copywriting_source', 0);
        $oldUseMode = (int)self::configValue($oldConfig, 'library_use_mode', self::USE_MODE_RANDOM);
        $newUseMode = (int)self::configValue($newConfig, 'library_use_mode', self::USE_MODE_RANDOM);
        $oldReuseMode = (int)self::configValue($oldConfig, 'library_reuse_mode', self::REUSE_MODE_ONCE);
        $newReuseMode = (int)self::configValue($newConfig, 'library_reuse_mode', self::REUSE_MODE_ONCE);

        $newSourceIsHotspot = $newSource === \app\common\model\aiPersona\AiPersonaSynthesisConfig::COPYWRITING_SOURCE_HOTSPOT;
        if ($newSourceIsHotspot) {
            return false;
        }

        return $oldSource !== $newSource
            || $oldUseMode !== $newUseMode
            || $oldReuseMode !== $newReuseMode;
    }

    /**
     * 对比新旧内容发布配置，返回「生成方式/使用方式/随机规则」有变化的平台列表。
     */
    public static function getChangedPublishLibraryRulePlatforms($oldConfig, $newConfig): array
    {
        $oldConfig = AiPersona::normalizeContentPublishConfig($oldConfig);
        $newConfig = AiPersona::normalizeContentPublishConfig($newConfig);
        $changed = [];

        foreach (AiPersona::CONTENT_PUBLISH_PLATFORMS as $platform) {
            $old = AiPersona::getPlatformContentPublishConfig($oldConfig, (int)$platform);
            $new = AiPersona::getPlatformContentPublishConfig($newConfig, (int)$platform);
            if (
                (int)$old['generate_mode'] !== (int)$new['generate_mode']
                || (int)$old['library_use_mode'] !== (int)$new['library_use_mode']
                || (int)$old['library_reuse_mode'] !== (int)$new['library_reuse_mode']
            ) {
                $changed[] = (int)$platform;
            }
        }

        return $changed;
    }

    private static function configValue($config, string $key, $default)
    {
        if (is_array($config)) {
            return $config[$key] ?? $default;
        }
        if (is_object($config)) {
            return $config->{$key} ?? $default;
        }
        return $default;
    }

    /**
     * 任务创建失败时回滚文案占用次数（仅减少 use_count，不删除使用日志）
     * @param int $platform 发布场景传入平台；视频驱动传 0，回滚文案库全局 use_count
     */
    public static function revertCopywritingUse(int $libraryId, int $platform = 0): void
    {
        if ($libraryId <= 0) {
            return;
        }

        try {
            if ($platform > 0) {
                $stat = AiPersonaCopywritingLibraryPlatformUse::where('library_id', $libraryId)
                    ->where('platform', $platform)
                    ->lock(true)
                    ->findOrEmpty();
                if ($stat->isEmpty()) {
                    return;
                }
                $stat->use_count = max(0, (int)$stat->use_count - 1);
                if ((int)$stat->use_count === 0) {
                    $stat->last_used_time = 0;
                }
                $stat->update_time = time();
                $stat->save();
                return;
            }

            $library = AiPersonaCopywritingLibrary::where('id', $libraryId)->lock(true)->findOrEmpty();
            if ($library->isEmpty()) {
                return;
            }

            $library->use_count = max(0, (int)$library->use_count - 1);
            if ((int)$library->use_count === 0) {
                $library->last_used_time = 0;
            }
            $library->update_time = time();
            $library->save();
        } catch (\Throwable $e) {
        }
    }

    public static function recordUse(int $libraryId, int $scene, array $context = []): void
    {
        if ($libraryId <= 0) {
            return;
        }

        try {
            $library = AiPersonaCopywritingLibrary::where('id', $libraryId)->findOrEmpty();
            if ($library->isEmpty()) {
                return;
            }

            AiPersonaCopywritingLibraryUseLog::create([
                'library_id' => (int)$library->id,
                'user_id' => (int)$library->user_id,
                'persona_id' => (int)$library->persona_id,
                'scene' => $scene,
                'device_code' => (string)($context['device_code'] ?? ''),
                'related_video_task_id' => (int)($context['related_video_task_id'] ?? 0),
                'related_publish_detail_id' => (int)($context['related_publish_detail_id'] ?? 0),
                'task_id' => (string)($context['task_id'] ?? ''),
                'platform' => (int)($context['platform'] ?? 0),
                'shanjian_type' => (int)($context['shanjian_type'] ?? 0),
                'title' => (string)$library->title,
                'content' => (string)$library->content,
                'topic' => (string)$library->topic,
                'create_time' => time(),
            ]);
        } catch (\Throwable $e) {
        }
    }

    private static function consumeCopywriting(
        int $userId,
        int $personaId,
        int $libraryType,
        int $driverType,
        int $useMode,
        int $reuseMode,
        array $copyGroupIds = []
    ): ?array {
        $copyGroupIds = array_values(array_unique(array_filter(
            array_map('intval', $copyGroupIds),
            static fn(int $id): bool => $id > 0
        )));
        Db::startTrans();
        try {
            $query = AiPersonaCopywritingLibrary::where('user_id', $userId)
                ->where('persona_id', $personaId)
                ->where('library_type', $libraryType)
                ->where('driver_type', $driverType)
                ->where('status', AiPersonaCopywritingLibrary::STATUS_ENABLED);
            // 空列表 = 该类型全部文案（含未分组）。有列表时，这几个分组合在一起取 1 条。
            if ($copyGroupIds !== []) {
                $query->whereIn('copy_group_id', $copyGroupIds);
            }

            // 顺序使用：按 id 轮询（查上次用的 id，取下一条），与随机规则无关
            // 随机使用：才受「只用一次 / 可重复」约束
            if ($useMode === self::USE_MODE_SEQUENCE) {
                $items = $query->order(['id' => 'asc'])->lock(true)->select()->toArray();
                if (empty($items)) {
                    Db::rollback();
                    return null;
                }
                $lastUsedId = self::resolveLastUsedLibraryIdFromItems($items);
                $picked = IdRoundRobinPicker::pickNext($items, $lastUsedId);
                if (empty($picked)) {
                    Db::rollback();
                    return null;
                }
                $library = AiPersonaCopywritingLibrary::where('id', (int)$picked['id'])->lock(true)->findOrEmpty();
            } else {
                if ($reuseMode === self::REUSE_MODE_ONCE) {
                    $query->where('use_count', 0);
                }
                $library = $query->orderRaw('rand()')->lock(true)->findOrEmpty();
            }

            if ($library->isEmpty()) {
                Db::rollback();
                return null;
            }

            $library->use_count = (int)$library->use_count + 1;
            $library->last_used_time = time();
            $library->update_time = time();
            $library->save();
            $data = $library->toArray();
            Db::commit();
            return $data;
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }

    /**
     * 发布文案按平台独立计数。
     * 顺序使用：按 id 轮询（该平台上次用的 id 的下一条）；随机使用才受「只用一次」约束。
     */
    private static function consumePublishCopywritingByPlatform(
        int $userId,
        int $personaId,
        int $platform,
        int $useMode,
        int $reuseMode
    ): ?array {
        if ($platform <= 0) {
            return null;
        }

        Db::startTrans();
        try {
            $query = AiPersonaCopywritingLibrary::where('user_id', $userId)
                ->where('persona_id', $personaId)
                ->where('library_type', AiPersonaCopywritingLibrary::LIBRARY_TYPE_PUBLISH)
                ->where('driver_type', AiPersonaCopywritingLibrary::DRIVER_TYPE_NONE)
                ->where('status', AiPersonaCopywritingLibrary::STATUS_ENABLED);

            if ($useMode === self::USE_MODE_SEQUENCE) {
                $items = $query->order(['id' => 'asc'])->lock(true)->select()->toArray();
                if (empty($items)) {
                    Db::rollback();
                    return null;
                }
                $lastUsedId = self::getLastUsedPublishLibraryId($personaId, $platform);
                $picked = IdRoundRobinPicker::pickNext($items, $lastUsedId);
                if (empty($picked)) {
                    Db::rollback();
                    return null;
                }
                $library = AiPersonaCopywritingLibrary::where('id', (int)$picked['id'])->lock(true)->findOrEmpty();
            } else {
                if ($reuseMode === self::REUSE_MODE_ONCE) {
                    $usedIds = AiPersonaCopywritingLibraryPlatformUse::where('persona_id', $personaId)
                        ->where('platform', $platform)
                        ->where('use_count', '>', 0)
                        ->column('library_id');
                    if (!empty($usedIds)) {
                        $query->whereNotIn('id', $usedIds);
                    }
                }
                $library = $query->orderRaw('rand()')->lock(true)->findOrEmpty();
            }

            if ($library->isEmpty()) {
                Db::rollback();
                return null;
            }

            $now = time();
            $stat = AiPersonaCopywritingLibraryPlatformUse::where('library_id', (int)$library->id)
                ->where('platform', $platform)
                ->lock(true)
                ->findOrEmpty();

            $platformUseCount = 1;
            if ($stat->isEmpty()) {
                AiPersonaCopywritingLibraryPlatformUse::create([
                    'library_id' => (int)$library->id,
                    'user_id' => $userId,
                    'persona_id' => $personaId,
                    'platform' => $platform,
                    'use_count' => 1,
                    'last_used_time' => $now,
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
            } else {
                // 仅随机 + 只用一次时拒绝复用；顺序使用始终可继续累加
                if (
                    $useMode === self::USE_MODE_RANDOM
                    && $reuseMode === self::REUSE_MODE_ONCE
                    && (int)$stat->use_count > 0
                ) {
                    Db::rollback();
                    return null;
                }
                $platformUseCount = (int)$stat->use_count + 1;
                $stat->use_count = $platformUseCount;
                $stat->last_used_time = $now;
                $stat->update_time = $now;
                $stat->save();
            }

            $data = $library->toArray();
            $data['platform'] = $platform;
            $data['platform_use_count'] = $platformUseCount;
            Db::commit();
            return $data;
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }

    /**
     * 从候选文案中解析「最近一次使用」的 id（合成视频文案库游标）
     */
    private static function resolveLastUsedLibraryIdFromItems(array $items): int
    {
        $lastUsedId = 0;
        $lastUsedTime = 0;
        foreach ($items as $item) {
            $usedTime = (int)($item['last_used_time'] ?? 0);
            $id = (int)($item['id'] ?? 0);
            if ($usedTime <= 0 || $id <= 0) {
                continue;
            }
            if ($usedTime > $lastUsedTime || ($usedTime === $lastUsedTime && $id > $lastUsedId)) {
                $lastUsedTime = $usedTime;
                $lastUsedId = $id;
            }
        }
        return $lastUsedId;
    }

    /**
     * 发布文案库：某平台最近一次使用的文案 id
     */
    private static function getLastUsedPublishLibraryId(int $personaId, int $platform): int
    {
        return (int)AiPersonaCopywritingLibraryPlatformUse::where('persona_id', $personaId)
            ->where('platform', $platform)
            ->where('use_count', '>', 0)
            ->order(['last_used_time' => 'desc', 'library_id' => 'desc'])
            ->value('library_id');
    }

    private static function normalizeSaveData(array $params, int $userId, int $source): array
    {
        $personaId = (int)($params['persona_id'] ?? 0);
        self::assertPersona($personaId, $userId);

        $libraryType = (int)($params['library_type'] ?? 0);
        $driverType = (int)($params['driver_type'] ?? AiPersonaCopywritingLibrary::DRIVER_TYPE_NONE);
        $title = self::cleanText($params['title'] ?? '');
        $content = self::cleanText($params['content'] ?? '');
        $topic = self::cleanText($params['topic'] ?? '');

        $publishTitle = self::cleanText($params['publish_title'] ?? '');
        $publishContent = self::cleanText($params['publish_content'] ?? '');
        $publishTopic = self::cleanText($params['publish_topic'] ?? '');
        if (mb_strlen($publishTitle) > 2000) {
            throw new \Exception('发布标题长度不能超过2000个字符');
        }
        if (mb_strlen($publishContent) > 10000) {
            throw new \Exception('发布正文长度不能超过10000个字符');
        }
        if (mb_strlen($publishTopic) > 1000) {
            throw new \Exception('发布话题长度不能超过1000个字符');
        }

        if ($libraryType === AiPersonaCopywritingLibrary::LIBRARY_TYPE_PUBLISH) {
            $driverType = AiPersonaCopywritingLibrary::DRIVER_TYPE_NONE;
            $publishTitle = '';
            $publishContent = '';
            $publishTopic = '';
            if ($title === '' && $content === '' && $topic === '') {
                throw new \Exception('发布文案标题、内容、话题至少填写一项');
            }
        } elseif ($libraryType === AiPersonaCopywritingLibrary::LIBRARY_TYPE_VIDEO_DRIVER) {
            if (!in_array($driverType, [
                AiPersonaCopywritingLibrary::DRIVER_TYPE_NEWS,
                AiPersonaCopywritingLibrary::DRIVER_TYPE_ORAL,
                AiPersonaCopywritingLibrary::DRIVER_TYPE_MATERIAL_MIXCUT,
            ], true)) {
                throw new \Exception('请选择视频驱动文案类型');
            }
            $topic = '';
            if ($driverType === AiPersonaCopywritingLibrary::DRIVER_TYPE_NEWS) {
                $title = self::normalizeNewsTitleGroup($title);
                $content = '';
            } elseif ($title === '' || $content === '') {
                throw new \Exception('视频制作标题和口播内容均为必填');
            }
        } else {
            throw new \Exception('文案库类型值不正确');
        }

        $now = time();
        $isVideoDriver = $libraryType === AiPersonaCopywritingLibrary::LIBRARY_TYPE_VIDEO_DRIVER;
        $materialGroupIds = $isVideoDriver ? self::resolveMaterialGroupIds($params) : [];
        $materialGroupId = $materialGroupIds[0] ?? 0;
        $copyGroupId = $isVideoDriver ? max(0, (int)($params['copy_group_id'] ?? 0)) : 0;
        foreach ($materialGroupIds as $groupId) {
            if (!MaterialGroupLogic::owns($userId, $personaId, $groupId)) {
                throw new \Exception('素材分组不存在');
            }
        }
        if ($copyGroupId > 0 && !CopywritingGroupLogic::owns($userId, $personaId, $copyGroupId, $driverType)) {
            throw new \Exception('文案分组不存在');
        }
        return [
            'user_id' => $userId,
            'persona_id' => $personaId,
            'library_type' => $libraryType,
            'driver_type' => $driverType,
            'title' => $title,
            'content' => $content,
            'topic' => $topic,
            'publish_title' => $publishTitle,
            'publish_content' => $publishContent,
            'publish_topic' => $publishTopic,
            'music_group_id' => $isVideoDriver
                ? max(0, (int)($params['music_group_id'] ?? 0))
                : 0,
            'material_group_id' => $materialGroupId,
            'material_group_ids' => $materialGroupIds === [] ? '' : implode(',', $materialGroupIds),
            'copy_group_id' => $copyGroupId,
            'source' => $source,
            'sort' => (int)($params['sort'] ?? 0),
            'status' => isset($params['status']) ? (int)$params['status'] : AiPersonaCopywritingLibrary::STATUS_ENABLED,
            'use_count' => (int)($params['use_count'] ?? 0),
            'last_used_time' => (int)($params['last_used_time'] ?? 0),
            'create_time' => (int)($params['create_time'] ?? $now),
            'update_time' => $now,
        ];
    }

    private static function buildImportRow(array $params, array $row, int $userId, int $now): array
    {
        $libraryType = (int)$params['library_type'];
        $driverType = (int)$params['driver_type'];
        $layout = (string)($params['_import_layout'] ?? '');

        if ($libraryType === AiPersonaCopywritingLibrary::LIBRARY_TYPE_PUBLISH) {
            $raw = [
                'persona_id' => $params['persona_id'],
                'library_type' => $libraryType,
                'driver_type' => AiPersonaCopywritingLibrary::DRIVER_TYPE_NONE,
                'title' => self::cleanText($row['A'] ?? ''),
                'content' => self::cleanText($row['B'] ?? ''),
                'topic' => self::cleanText($row['C'] ?? ''),
                'create_time' => $now,
            ];
        } elseif ($layout === 'paired_news') {
            $titles = self::splitNewsTitleCell(self::cleanText($row['A'] ?? ''));
            $raw = [
                'persona_id' => $params['persona_id'],
                'library_type' => $libraryType,
                'driver_type' => $driverType,
                'title' => implode("\n", $titles),
                'content' => '',
                'topic' => '',
                'publish_title' => self::cleanText($row['B'] ?? ''),
                'publish_content' => self::cleanText($row['C'] ?? ''),
                'publish_topic' => self::cleanText($row['D'] ?? ''),
                'create_time' => $now,
            ];
        } elseif ($driverType === AiPersonaCopywritingLibrary::DRIVER_TYPE_NEWS) {
            $titles = self::parseNewsTitlesFromRow($row);
            $raw = [
                'persona_id' => $params['persona_id'],
                'library_type' => $libraryType,
                'driver_type' => $driverType,
                'title' => implode("\n", $titles),
                'content' => '',
                'topic' => '',
                'create_time' => $now,
            ];
        } elseif ($layout === 'paired_drive') {
            $raw = [
                'persona_id' => $params['persona_id'],
                'library_type' => $libraryType,
                'driver_type' => $driverType,
                'title' => self::cleanText($row['A'] ?? ''),
                'content' => self::cleanText($row['B'] ?? ''),
                'topic' => '',
                'publish_title' => self::cleanText($row['C'] ?? ''),
                'publish_content' => self::cleanText($row['D'] ?? ''),
                'publish_topic' => self::cleanText($row['E'] ?? ''),
                'create_time' => $now,
            ];
        } else {
            $raw = [
                'persona_id' => $params['persona_id'],
                'library_type' => $libraryType,
                'driver_type' => $driverType,
                'title' => self::cleanText($row['A'] ?? ''),
                'content' => self::cleanText($row['B'] ?? ''),
                'topic' => '',
                'create_time' => $now,
            ];
        }

        // 背景音乐分组只对视频驱动文案有意义，发布文案忽略该列
        if ($libraryType !== AiPersonaCopywritingLibrary::LIBRARY_TYPE_PUBLISH) {
            $raw['music_group_id'] = self::resolveImportMusicGroupId($params, $row);
            $raw['material_group_id'] = self::resolveImportMaterialGroupId($params, $row);
            $raw['copy_group_id'] = self::resolveImportCopyGroupId($params, $row);
        }

        return self::normalizeSaveData($raw, $userId, AiPersonaCopywritingLibrary::SOURCE_IMPORT);
    }

    /**
     * PhpSpreadsheet 的 toArray 只扫到文件里写的 dimension。
     * WPS 经常把 dimension 停在「素材分组」这一列，后面的「文案分组」格子还在，但读不到。
     * 这里先按单元格读，再用压缩包里的工作表把空着的格子补上。
     */
    private static function loadImportRows(string $file): array
    {
        $fromXml = self::readXlsxRows($file);
        $rows = [];
        try {
            $spreadsheet = SpreadsheetService::load($file);
            $sheet = $spreadsheet->getActiveSheet();
            if (method_exists($sheet, 'garbageCollect')) {
                $sheet->garbageCollect();
            }
            $rows = $sheet->toArray(null, true, false, true);
            foreach ($rows as $rowNo => $line) {
                if (!is_array($line)) {
                    continue;
                }
                foreach ($line as $col => $value) {
                    if (is_object($value) && method_exists($value, 'getPlainText')) {
                        $rows[$rowNo][$col] = $value->getPlainText();
                    }
                }
            }
        } catch (\Throwable $e) {
            if ($fromXml === []) {
                throw $e;
            }
        }
        if ($rows === []) {
            return $fromXml;
        }
        return self::overlayImportCells($rows, $fromXml);
    }

    /** XML 里有字、表格结果是空的格子，用 XML 的值补上。已经读到的格子不动。 */
    private static function overlayImportCells(array $base, array $extra): array
    {
        foreach ($extra as $rowNo => $line) {
            if (!is_array($line)) {
                continue;
            }
            if (!isset($base[$rowNo]) || !is_array($base[$rowNo])) {
                $base[$rowNo] = $line;
                continue;
            }
            foreach ($line as $col => $value) {
                if (self::cleanText($value) === '') {
                    continue;
                }
                if (!array_key_exists($col, $base[$rowNo]) || self::cleanText($base[$rowNo][$col]) === '') {
                    $base[$rowNo][$col] = $value;
                }
            }
        }
        return $base;
    }

    private static function readXlsxRows(string $file): array
    {
        if (!class_exists(\ZipArchive::class)) {
            return [];
        }
        $zip = new \ZipArchive();
        if ($zip->open($file) !== true) {
            return [];
        }
        $shared = self::xlsxSharedStrings($zip);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = str_replace('\\', '/', (string)$zip->getNameIndex($i));
            if (preg_match('#^xl/worksheets/sheet\d+\.xml$#i', $name)) {
                $names[] = $name;
            }
        }
        sort($names);
        $best = [];
        foreach ($names as $name) {
            $xml = $zip->getFromName($name);
            if ($xml === false || $xml === '') {
                continue;
            }
            $rows = self::parseWorksheetRows($xml, $shared);
            if (self::sheetHasImportHeader($rows)) {
                $zip->close();
                return $rows;
            }
            if ($best === [] && $rows !== []) {
                $best = $rows;
            }
        }
        $zip->close();
        return $best;
    }

    private static function sheetHasImportHeader(array $rows): bool
    {
        $header = $rows[4] ?? [];
        if (!is_array($header)) {
            return false;
        }
        foreach ($header as $value) {
            if (in_array(self::headerLabel($value), ['视频制作标题', '视频制作内容', '视频发布标题'], true)) {
                return true;
            }
        }
        return false;
    }

    private static function xlsxSharedStrings(\ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false || $xml === '') {
            return [];
        }
        $root = self::loadSpreadsheetXml($xml);
        if ($root === null) {
            return [];
        }
        $shared = [];
        foreach ($root->si as $item) {
            if (isset($item->t) && (string)$item->t !== '') {
                $shared[] = (string)$item->t;
                continue;
            }
            $text = '';
            foreach ($item->r as $run) {
                $text .= (string)$run->t;
            }
            $shared[] = $text;
        }
        return $shared;
    }

    private static function parseWorksheetRows(string $xml, array $shared): array
    {
        $root = self::loadSpreadsheetXml($xml);
        if ($root === null || !isset($root->sheetData->row)) {
            return [];
        }
        $rows = [];
        foreach ($root->sheetData->row as $row) {
            $rowNo = (int)$row['r'];
            if ($rowNo <= 0) {
                continue;
            }
            foreach ($row->c as $cell) {
                if (!preg_match('/^([A-Z]+)(\d+)$/i', (string)$cell['r'], $match)) {
                    continue;
                }
                $rows[$rowNo][strtoupper($match[1])] = self::worksheetCellValue($cell, $shared);
            }
        }
        return $rows;
    }

    private static function worksheetCellValue(\SimpleXMLElement $cell, array $shared): string
    {
        $type = (string)$cell['t'];
        if ($type === 'inlineStr') {
            if (isset($cell->is->t) && (string)$cell->is->t !== '') {
                return (string)$cell->is->t;
            }
            $text = '';
            if (isset($cell->is->r)) {
                foreach ($cell->is->r as $run) {
                    $text .= (string)$run->t;
                }
            }
            return $text;
        }
        $value = isset($cell->v) ? (string)$cell->v : '';
        if ($type === 's') {
            return $shared[(int)$value] ?? '';
        }
        return $value;
    }

    private static function loadSpreadsheetXml(string $xml): ?\SimpleXMLElement
    {
        $xml = preg_replace('/^\xEF\xBB\xBF/', '', $xml);
        $xml = preg_replace('/\sxmlns(:\w+)?="[^"]*"/', '', (string)$xml);
        $previous = libxml_use_internal_errors(true);
        $parsed = simplexml_load_string($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return $parsed instanceof \SimpleXMLElement ? $parsed : null;
    }

    /** 表头行里定位「背景音乐」列；老模板没有这一列时返回空串 */
    private static function detectMusicColumn(array $headerRow): string
    {
        return self::detectHeaderColumn($headerRow, '背景音乐');
    }

    /** 表头行里定位「素材分组」列；老模板没有这一列时返回空串 */
    private static function detectMaterialColumn(array $headerRow): string
    {
        return self::detectHeaderColumn($headerRow, '素材分组');
    }

    /** 表头行里定位「文案分组」列；老模板没有这一列时返回空串 */
    private static function detectCopyColumn(array $headerRow): string
    {
        return self::detectHeaderColumn($headerRow, '文案分组');
    }

    private static function detectHeaderColumn(array $headerRow, string $header): string
    {
        foreach ($headerRow as $col => $value) {
            if (self::headerLabel($value) === $header) {
                return (string)$col;
            }
        }
        return '';
    }

    /**
     * 表头只认列名本身。去掉首尾空白、全角空格和括号备注，
     * 避免 WPS 多写一个空格或「（选填）」就当成没有这一列。
     */
    private static function headerLabel($value): string
    {
        $text = self::cleanText($value);
        $lines = preg_split("/\n/u", $text) ?: [];
        $text = self::cleanMusicGroupName($lines[0] ?? '');
        $text = preg_replace('/[（(].*/u', '', $text);
        $text = preg_replace('/[\s\x{3000}\x{00A0}\x{200B}\x{FEFF}]+/u', '', is_string($text) ? $text : '');
        return is_string($text) ? $text : '';
    }

    /** 分组名 → id；与导入、保存共用同一套名称归一，保证「绝对匹配」口径一致 */
    private static function musicGroupNameMap(): array
    {
        $map = [];
        foreach (SystemMusicService::allGroups() as $group) {
            $name = self::cleanMusicGroupName($group['name'] ?? '');
            if ($name !== '') {
                $map[$name] = (int)($group['id'] ?? 0);
            }
        }
        return $map;
    }

    private static function readImportMusicGroupName(array $params, array $row): string
    {
        $col = (string)($params['_import_music_col'] ?? '');
        if ($col === '') {
            return '';
        }
        return self::cleanMusicGroupName($row[$col] ?? '');
    }

    private static function resolveImportMusicGroupId(array $params, array $row): int
    {
        $name = self::readImportMusicGroupName($params, $row);
        if ($name === '') {
            return 0;
        }
        $map = is_array($params['_import_group_map'] ?? null) ? $params['_import_group_map'] : [];
        return max(0, (int)($map[$name] ?? 0));
    }

    /**
     * 只匹配当前素材模式的分组。另一模式里的同名分组不当作命中。
     *
     * @return array<string, int>
     */
    private static function materialGroupNameMap(int $personaId, int $userId): array
    {
        $keepOriginal = ShanjianVideoSettingLogic::resolvePersonaMaterialUseMode($personaId)
            === ShanjianVideoSettingLogic::MATERIAL_USE_MODE_ORIGINAL
            ? Material::KEEP_ORIGINAL_YES
            : Material::KEEP_ORIGINAL_NO;
        $rows = MaterialGroup::where('user_id', $userId)
            ->where('persona_id', $personaId)
            ->where('keep_original', $keepOriginal)
            ->field('id,name')
            ->select()
            ->toArray();
        $map = [];
        foreach ($rows as $row) {
            $name = self::cleanMusicGroupName($row['name'] ?? '');
            if ($name !== '' && !isset($map[$name])) {
                $map[$name] = (int)($row['id'] ?? 0);
            }
        }
        return $map;
    }

    private static function readImportMaterialGroupName(array $params, array $row): string
    {
        $col = (string)($params['_import_material_col'] ?? '');
        if ($col === '') {
            return '';
        }
        return self::cleanMusicGroupName($row[$col] ?? '');
    }

    private static function resolveImportMaterialGroupId(array $params, array $row): int
    {
        $name = self::readImportMaterialGroupName($params, $row);
        if ($name === '') {
            return 0;
        }
        $map = is_array($params['_import_material_group_map'] ?? null) ? $params['_import_material_group_map'] : [];
        return max(0, (int)($map[$name] ?? 0));
    }

    /**
     * 只匹配本次导入的视频驱动子类型。新闻体、口播、素材混剪的同名分组互不当作命中。
     *
     * @return array<string, int>
     */
    private static function copyGroupNameMap(int $personaId, int $userId, int $driverType): array
    {
        if (!in_array($driverType, [
            AiPersonaCopywritingLibrary::DRIVER_TYPE_NEWS,
            AiPersonaCopywritingLibrary::DRIVER_TYPE_ORAL,
            AiPersonaCopywritingLibrary::DRIVER_TYPE_MATERIAL_MIXCUT,
        ], true)) {
            return [];
        }
        $rows = CopywritingGroup::where('user_id', $userId)
            ->where('persona_id', $personaId)
            ->where('driver_type', $driverType)
            ->field('id,name')
            ->select()
            ->toArray();
        $map = [];
        foreach ($rows as $row) {
            $name = self::cleanMusicGroupName($row['name'] ?? '');
            if ($name !== '' && !isset($map[$name])) {
                $map[$name] = (int)($row['id'] ?? 0);
            }
        }
        return $map;
    }

    private static function readImportCopyGroupName(array $params, array $row): string
    {
        $col = (string)($params['_import_copy_col'] ?? '');
        if ($col === '') {
            return '';
        }
        return self::cleanMusicGroupName($row[$col] ?? '');
    }

    private static function resolveImportCopyGroupId(array $params, array $row): int
    {
        $name = self::readImportCopyGroupName($params, $row);
        if ($name === '') {
            return 0;
        }
        $map = is_array($params['_import_copy_group_map'] ?? null) ? $params['_import_copy_group_map'] : [];
        return max(0, (int)($map[$name] ?? 0));
    }

    /**
     * 分组名归一：只去首尾空白（含全角空格/不换行空格），不做大小写或模糊匹配。
     * 导入时 Excel 里手填的名字常带尾空格，直接比较会漏配。
     */
    private static function cleanMusicGroupName($value): string
    {
        $value = self::cleanText($value);
        $value = preg_replace('/^[\s\x{3000}\x{00A0}]+|[\s\x{3000}\x{00A0}]+$/u', '', $value);
        return is_string($value) ? $value : '';
    }

    /** 单条文案补齐分组名，前端列表/详情直接展示 */
    private static function withBindingNames(array $row): array
    {
        $musicGroupId = (int)($row['music_group_id'] ?? 0);
        $materialGroupId = (int)($row['material_group_id'] ?? 0);
        $copyGroupId = (int)($row['copy_group_id'] ?? 0);
        $row['music_group_id'] = $musicGroupId;
        $row['material_group_id'] = $materialGroupId;
        $row['copy_group_id'] = $copyGroupId;
        $row['music_group_name'] = $musicGroupId > 0
            ? (string)SystemMusicGroup::where('id', $musicGroupId)->value('name')
            : '';
        $row['material_group_name'] = $materialGroupId > 0
            ? (string)MaterialGroup::where('id', $materialGroupId)->value('name')
            : '';
        $row['copy_group_name'] = $copyGroupId > 0
            ? (string)CopywritingGroup::where('id', $copyGroupId)->value('name')
            : '';
        return $row;
    }

    private static function expectedHeaders(int $libraryType, int $driverType): array
    {
        if ($libraryType === AiPersonaCopywritingLibrary::LIBRARY_TYPE_PUBLISH) {
            return ['A' => '视频发布标题', 'B' => '视频发布正文内容', 'C' => '视频话题'];
        }
        if ($driverType === AiPersonaCopywritingLibrary::DRIVER_TYPE_NEWS) {
            return ['A' => '视频制作内容', 'B' => '视频发布标题', 'C' => '视频发布正文内容', 'D' => '视频话题'];
        }
        return [
            'A' => '视频制作标题',
            'B' => '视频制作口播内容',
            'C' => '视频发布标题',
            'D' => '视频发布正文内容',
            'E' => '视频话题',
        ];
    }

    /**
     * 新表一行视频文案配一行发布文案。旧表头仍可导入，只是没有配对。
     *
     * @return array{layout:string,start_row:int,warnings:array,error:string}
     */
    private static function resolveImportLayout(int $libraryType, int $driverType, array $headerRow): array
    {
        $blank = [
            'layout' => '',
            'start_row' => 5,
            'warnings' => [],
            'error' => '',
            'music_col' => self::detectMusicColumn($headerRow),
            'material_col' => self::detectMaterialColumn($headerRow),
            'copy_col' => self::detectCopyColumn($headerRow),
        ];
        if ($libraryType === AiPersonaCopywritingLibrary::LIBRARY_TYPE_PUBLISH) {
            $expected = self::expectedHeaders($libraryType, $driverType);
            $errors = self::validateHeaders($headerRow, $expected);
            if ($errors !== []) {
                $blank['error'] = implode('；', $errors);
                return $blank;
            }
            $blank['layout'] = 'publish';
            return $blank;
        }

        if ($driverType === AiPersonaCopywritingLibrary::DRIVER_TYPE_NEWS) {
            $paired = self::expectedHeaders($libraryType, $driverType);
            if (self::validateHeaders($headerRow, $paired) === []) {
                $blank['layout'] = 'paired_news';
                return $blank;
            }
            $legacy = ['A' => '标题1', 'B' => '标题2', 'C' => '标题3', 'D' => '标题4', 'E' => '标题5', 'F' => '标题6'];
            if (self::validateHeaders($headerRow, $legacy) === []) {
                $blank['layout'] = 'legacy_news';
                return $blank;
            }
            if (!self::containsExpectedHeader($headerRow, $paired) && !self::containsExpectedHeader($headerRow, $legacy)) {
                $blank['layout'] = 'loose_news';
                $blank['start_row'] = 1;
                // 无表头时第 4 行是数据行，不能拿它当分组列
                $blank['music_col'] = '';
                $blank['material_col'] = '';
                $blank['copy_col'] = '';
                $blank['warnings'] = ['未检测到模板表头，已按每行一组新闻标题导入'];
                return $blank;
            }
            $blank['error'] = implode('；', self::validateHeaders($headerRow, $paired));
            return $blank;
        }

        $paired = self::expectedHeaders($libraryType, $driverType);
        if (self::validateHeaders($headerRow, $paired) === []) {
            $blank['layout'] = 'paired_drive';
            return $blank;
        }
        $legacy = ['A' => '视频制作标题', 'B' => '视频制作口播内容'];
        if (self::validateHeaders($headerRow, $legacy) === []) {
            $blank['layout'] = 'legacy_drive';
            return $blank;
        }
        $blank['error'] = implode('；', self::validateHeaders($headerRow, $paired));
        return $blank;
    }

    private static function validateHeaders(array $row, array $expected): array
    {
        $errors = [];
        foreach ($expected as $col => $header) {
            if (self::cleanText($row[$col] ?? '') !== $header) {
                $errors[] = '第4行' . $col . '列表头应为' . $header;
            }
        }
        return $errors;
    }

    private static function containsExpectedHeader(array $row, array $expected): bool
    {
        $actualHeaders = array_map([self::class, 'cleanText'], $row);
        foreach ($expected as $header) {
            if (in_array($header, $actualHeaders, true)) {
                return true;
            }
        }
        return false;
    }

    private static function assertPersona(int $personaId, int $userId): void
    {
        if ($personaId <= 0) {
            throw new \Exception('请输入人设ID');
        }
        $persona = AiPersona::where('id', $personaId)->where('user_id', $userId)->findOrEmpty();
        if ($persona->isEmpty()) {
            throw new \Exception('IP人设不存在');
        }
    }

    /**
     * 文案绑定的素材分组。客户端传数组时以数组为准，空数组表示不绑定。
     * 只有旧数据或导入只带了单个 material_group_id 时，才回退到那一个。
     *
     * @return array<int, int>
     */
    public static function parseMaterialGroupIds(mixed $raw, int $fallbackId = 0): array
    {
        if (is_array($raw)) {
            $parts = $raw;
            $fallbackId = 0;
        } else {
            $text = trim((string)$raw);
            $parts = $text === '' ? [] : explode(',', $text);
        }
        $ids = [];
        foreach ($parts as $part) {
            $id = (int)$part;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === [] && $fallbackId > 0) {
            $ids[$fallbackId] = $fallbackId;
        }
        return array_values($ids);
    }

    /** @return array<int, int> */
    private static function resolveMaterialGroupIds(array $params): array
    {
        if (array_key_exists('material_group_ids', $params) && is_array($params['material_group_ids'])) {
            return self::parseMaterialGroupIds($params['material_group_ids']);
        }
        return self::parseMaterialGroupIds($params['material_group_ids'] ?? '', (int)($params['material_group_id'] ?? 0));
    }

    private static function isImportDriverTypeMatched(int $personaId, int $libraryType, int $driverType): bool
    {
        return CopyLibraryDriverGuard::isMatched(self::$uid, $personaId, $libraryType, $driverType);
    }

    private static function isDuplicate(array $data, int $excludeId = 0): bool
    {
        $query = AiPersonaCopywritingLibrary::where('user_id', (int)$data['user_id'])
            ->where('persona_id', (int)$data['persona_id'])
            ->where('library_type', (int)$data['library_type'])
            ->where('driver_type', (int)$data['driver_type'])
            ->where('title', (string)$data['title'])
            ->where('content', (string)$data['content'])
            ->where('topic', (string)$data['topic'])
            ->where('publish_title', (string)($data['publish_title'] ?? ''))
            ->where('publish_content', (string)($data['publish_content'] ?? ''))
            ->where('publish_topic', (string)($data['publish_topic'] ?? ''));
        if ($excludeId > 0) {
            $query->where('id', '<>', $excludeId);
        }
        return !$query->findOrEmpty()->isEmpty();
    }

    private static function duplicateId(array $data): int
    {
        $id = AiPersonaCopywritingLibrary::where('user_id', (int)$data['user_id'])
            ->where('persona_id', (int)$data['persona_id'])
            ->where('library_type', (int)$data['library_type'])
            ->where('driver_type', (int)$data['driver_type'])
            ->where('title', (string)$data['title'])
            ->where('content', (string)$data['content'])
            ->where('topic', (string)$data['topic'])
            ->where('publish_title', (string)($data['publish_title'] ?? ''))
            ->where('publish_content', (string)($data['publish_content'] ?? ''))
            ->where('publish_topic', (string)($data['publish_topic'] ?? ''))
            ->order('id', 'desc')
            ->value('id');
        return (int)$id;
    }

    /** 再导入同一条文案时，只补上这次对上名称的分组，空单元格不把原来的绑定清掉 */
    private static function bindImportedGroups(int $id, array $data, int $now): bool
    {
        $update = [];
        foreach (['music_group_id', 'material_group_id', 'copy_group_id'] as $field) {
            $value = (int)($data[$field] ?? 0);
            if ($value > 0) {
                $update[$field] = $value;
            }
        }
        if (isset($update['material_group_id'])) {
            $update['material_group_ids'] = (string)$update['material_group_id'];
        }
        if ($update === []) {
            return false;
        }
        $update['update_time'] = $now;
        AiPersonaCopywritingLibrary::where('id', $id)
            ->where('user_id', (int)$data['user_id'])
            ->update($update);
        return true;
    }

    private static function fingerprint(array $data): string
    {
        return implode('|', [
            (int)$data['persona_id'],
            (int)$data['library_type'],
            (int)$data['driver_type'],
            (string)$data['title'],
            (string)$data['content'],
            (string)$data['topic'],
            (string)($data['publish_title'] ?? ''),
            (string)($data['publish_content'] ?? ''),
            (string)($data['publish_topic'] ?? ''),
        ]);
    }

    private static function rowIsEmpty(array $row): bool
    {
        foreach ($row as $value) {
            if (self::cleanText($value) !== '') {
                return false;
            }
        }
        return true;
    }

    private static function normalizeNewsTitleGroup(string $title): string
    {
        $titles = self::splitNewsTitleCell($title);
        if (empty($titles)) {
            throw new \Exception('新闻体标题必须填写');
        }
        return implode("\n", $titles);
    }

    private static function parseNewsTitlesFromRow(array $row): array
    {
        $columnValues = [];
        foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $col) {
            $value = self::cleanText($row[$col] ?? '');
            if ($value !== '') {
                $columnValues[] = $value;
            }
        }

        if (empty($columnValues)) {
            return [];
        }

        $titles = [];
        if (count($columnValues) >= 2) {
            foreach ($columnValues as $value) {
                $titles = array_merge($titles, self::splitNewsTitleCell($value));
            }
        } else {
            $titles = self::splitNewsTitleCell($columnValues[0]);
        }

        return array_values(array_filter(array_map([self::class, 'cleanText'], $titles), static fn($value) => $value !== ''));
    }

    private static function splitNewsTitleCell(string $value): array
    {
        $value = self::cleanText($value);
        if ($value === '') {
            return [];
        }

        $titles = [];
        foreach (preg_split('/\r\n|\r|\n/', $value) as $line) {
            $line = self::cleanText($line);
            if ($line !== '') {
                $titles[] = $line;
            }
        }

        return $titles;
    }

  

    private static function cleanText($value): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", (string)$value));
    }
}
