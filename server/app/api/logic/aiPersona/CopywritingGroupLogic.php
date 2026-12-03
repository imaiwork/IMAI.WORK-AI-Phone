<?php

namespace app\api\logic\aiPersona;

use app\api\logic\ApiLogic;
use app\common\model\aiPersona\AiPersona;
use app\common\model\aiPersona\AiPersonaCopywritingLibrary;
use app\common\model\aiPersona\CopywritingGroup;
use think\facade\Db;

class CopywritingGroupLogic extends ApiLogic
{
    public static function owns(int $uid, int $personaId, int $groupId, ?int $driverType = null): bool
    {
        if ($groupId <= 0 || $uid <= 0 || $personaId <= 0) {
            return false;
        }
        $query = CopywritingGroup::where('id', $groupId)
            ->where('user_id', $uid)
            ->where('persona_id', $personaId);
        if ($driverType !== null && $driverType > 0) {
            $query->where('driver_type', $driverType);
        }
        return !$query->findOrEmpty()->isEmpty();
    }

    /**
     * 合成规则可选的文案分组。
     *
     * @return array<int, array{id:int,name:string}>
     */
    public static function optionsForPersona(int $uid, int $personaId): array
    {
        if ($uid <= 0 || $personaId <= 0) {
            return [];
        }
        return CopywritingGroup::where('user_id', $uid)
            ->where('persona_id', $personaId)
            ->order(['sort' => 'asc', 'id' => 'asc'])
            ->field('id,name,driver_type')
            ->select()
            ->toArray();
    }

    public static function add(array $params): bool
    {
        try {
            $personaId = (int)$params['persona_id'];
            $driverType = (int)($params['driver_type'] ?? 0);
            $name = self::normalizeName((string)($params['name'] ?? ''));
            if (!in_array($driverType, [
                AiPersonaCopywritingLibrary::DRIVER_TYPE_NEWS,
                AiPersonaCopywritingLibrary::DRIVER_TYPE_ORAL,
                AiPersonaCopywritingLibrary::DRIVER_TYPE_MATERIAL_MIXCUT,
            ], true)) {
                self::setError('请选择文案类型');
                return false;
            }
            if ($name === '') {
                self::setError('请填写分组名称');
                return false;
            }
            $persona = AiPersona::where('user_id', self::$uid)->where('id', $personaId)->findOrEmpty();
            if ($persona->isEmpty()) {
                self::setError('IP人设不存在');
                return false;
            }
            if (self::nameTaken($personaId, $driverType, $name)) {
                self::setError('已有同名分组');
                return false;
            }
            $now = time();
            $group = CopywritingGroup::create([
                'user_id' => self::$uid,
                'persona_id' => $personaId,
                'driver_type' => $driverType,
                'name' => $name,
                'sort' => 0,
                'create_time' => $now,
                'update_time' => $now,
            ]);
            self::$returnData = $group->toArray();
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function update(array $params): bool
    {
        try {
            $group = self::findOwned((int)$params['id']);
            if (!$group) {
                return false;
            }
            $name = self::normalizeName((string)($params['name'] ?? ''));
            if ($name === '') {
                self::setError('请填写分组名称');
                return false;
            }
            if (self::nameTaken((int)$group->persona_id, (int)$group->driver_type, $name, (int)$group->id)) {
                self::setError('已有同名分组');
                return false;
            }
            $group->save([
                'name' => $name,
                'update_time' => time(),
            ]);
            self::$returnData = $group->refresh()->toArray();
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function delete(int $id): bool
    {
        Db::startTrans();
        try {
            $group = self::findOwned($id);
            if (!$group) {
                Db::rollback();
                return false;
            }
            AiPersonaCopywritingLibrary::where('user_id', self::$uid)
                ->where('persona_id', (int)$group->persona_id)
                ->where('copy_group_id', $id)
                ->update([
                    'copy_group_id' => 0,
                    'update_time' => time(),
                ]);
            $group->delete();
            Db::commit();
            return true;
        } catch (\Throwable $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    private static function findOwned(int $id): CopywritingGroup|false
    {
        $group = CopywritingGroup::where('id', $id)
            ->where('user_id', self::$uid)
            ->findOrEmpty();
        if ($group->isEmpty()) {
            self::setError('分组不存在');
            return false;
        }
        return $group;
    }

    private static function normalizeName(string $name): string
    {
        $name = trim($name);
        if (mb_strlen($name) > 30) {
            $name = mb_substr($name, 0, 30);
        }
        return $name;
    }

    private static function nameTaken(int $personaId, int $driverType, string $name, int $exceptId = 0): bool
    {
        $query = CopywritingGroup::where('user_id', self::$uid)
            ->where('persona_id', $personaId)
            ->where('driver_type', $driverType)
            ->where('name', $name);
        if ($exceptId > 0) {
            $query->where('id', '<>', $exceptId);
        }
        return !$query->findOrEmpty()->isEmpty();
    }
}
