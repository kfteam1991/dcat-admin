<?php

namespace Dcat\Admin\Http\Auth;

use Closure;
use Dcat\Admin\Support\Helper;
use Illuminate\Contracts\Support\Arrayable;

/**
 * 防止拥有“用户管理 / 角色管理”权限的非超级管理员越权.
 *
 * - 只能给用户分配自己拥有的角色（不能分配超级管理员角色）；
 * - 只能给角色勾选自己拥有的权限；
 * - 不能编辑、删除超级管理员账号和超级管理员角色，也不能把角色标识改成超级管理员标识.
 *
 * 超级管理员或关闭权限功能（admin.permission.enable = false）时不做限制.
 * 目标对象原本就有的角色 / 权限会保留，不算“新增”.
 */
class PrivilegeGuard
{
    /**
     * @var Closure|null
     */
    protected static $administratorRoleIdsResolver;

    /**
     * 当前用户是否不受限制.
     *
     * @param  mixed  $user
     * @return bool
     */
    public static function isUnrestricted($user): bool
    {
        if (! config('admin.permission.enable')) {
            return true;
        }

        return $user && method_exists($user, 'isAdministrator') && $user->isAdministrator();
    }

    /**
     * 判断角色（模型、数组或标识字符串）是否为超级管理员角色.
     *
     * @param  mixed  $role
     * @return bool
     */
    public static function isAdministratorRole($role): bool
    {
        $roleModel = config('admin.database.roles_model');

        if (is_array($role)) {
            $slug = $role['slug'] ?? null;
        } elseif (is_object($role)) {
            $slug = $role->slug ?? null;
        } else {
            $slug = $role;
        }

        return is_string($slug) && strcasecmp(trim($slug), $roleModel::ADMINISTRATOR) === 0;
    }

    /**
     * 非超管提交的角色中，不允许新增的角色 ID.
     *
     * @param  mixed  $user  当前登录用户
     * @param  mixed  $requested  提交的角色 ID
     * @param  mixed  $current  目标用户当前已有的角色
     * @return array
     */
    public static function disallowedRoleIds($user, $requested, $current = []): array
    {
        if (static::isUnrestricted($user)) {
            return [];
        }

        $own = static::ids($user ? $user->roles : []);
        $current = static::ids($current);
        $administratorIds = static::administratorRoleIds();

        $disallowed = [];

        foreach (static::ids($requested) as $id) {
            if (in_array($id, $administratorIds, true)) {
                $disallowed[] = $id;

                continue;
            }

            if (! in_array($id, $own, true) && ! in_array($id, $current, true)) {
                $disallowed[] = $id;
            }
        }

        return $disallowed;
    }

    /**
     * 非超管可以在用户表单中选择的角色 ID（自己的角色 + 目标用户已有的角色，排除超级管理员角色）.
     * 返回 null 表示不限制.
     *
     * @param  mixed  $user
     * @param  mixed  $current
     * @return array|null
     */
    public static function selectableRoleIds($user, $current = [])
    {
        if (static::isUnrestricted($user)) {
            return null;
        }

        $ids = array_unique(array_merge(static::ids($user ? $user->roles : []), static::ids($current)));

        return array_values(array_diff($ids, static::administratorRoleIds()));
    }

    /**
     * 非超管提交的权限中，不允许新增的权限 ID.
     *
     * @param  mixed  $user
     * @param  mixed  $requested
     * @param  mixed  $current  角色当前已有的权限
     * @return array
     */
    public static function disallowedPermissionIds($user, $requested, $current = []): array
    {
        if (static::isUnrestricted($user)) {
            return [];
        }

        $own = static::ids($user ? $user->allPermissions() : []);
        $current = static::ids($current);

        return array_values(array_filter(static::ids($requested), function ($id) use ($own, $current) {
            return ! in_array($id, $own, true) && ! in_array($id, $current, true);
        }));
    }

    /**
     * 当前用户能否编辑 / 删除目标用户.
     *
     * @param  mixed  $user
     * @param  mixed  $target
     * @return bool
     */
    public static function canManageUser($user, $target): bool
    {
        if (static::isUnrestricted($user) || ! $target) {
            return true;
        }

        $usersModel = config('admin.database.users_model');
        $defaultId = defined($usersModel.'::DEFAULT_ID') ? constant($usersModel.'::DEFAULT_ID') : 1;

        if ((string) static::attribute($target, 'id') === (string) $defaultId) {
            return false;
        }

        $roles = static::attribute($target, 'roles') ?: [];

        if ($roles instanceof Arrayable) {
            $roles = $roles->toArray();
        }

        foreach ((array) $roles as $role) {
            if (static::isAdministratorRole($role)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 当前用户能否编辑 / 删除目标角色.
     *
     * @param  mixed  $user
     * @param  mixed  $role
     * @return bool
     */
    public static function canManageRole($user, $role): bool
    {
        if (static::isUnrestricted($user) || ! $role) {
            return true;
        }

        if (static::isAdministratorRole($role)) {
            return false;
        }

        return ! in_array((string) static::attribute($role, 'id'), static::administratorRoleIds(), true);
    }

    /**
     * 超级管理员角色的 ID 列表（字符串）.
     *
     * @return array
     */
    public static function administratorRoleIds(): array
    {
        $roleModel = config('admin.database.roles_model');

        if (static::$administratorRoleIdsResolver) {
            $ids = call_user_func(static::$administratorRoleIdsResolver);
        } else {
            try {
                $ids = $roleModel::query()->where('slug', $roleModel::ADMINISTRATOR)->pluck('id')->all();
            } catch (\Throwable $e) {
                $ids = [];
            }
        }

        $ids[] = $roleModel::ADMINISTRATOR_ID;

        return static::ids($ids);
    }

    /**
     * 自定义超级管理员角色 ID 的解析方式（主要用于测试）.
     *
     * @param  Closure|null  $resolver
     */
    public static function resolveAdministratorRoleIdsUsing(?Closure $resolver = null)
    {
        static::$administratorRoleIdsResolver = $resolver;
    }

    /**
     * 把角色 / 权限集合、ID 数组统一转成字符串 ID 数组.
     *
     * @param  mixed  $items
     * @return array
     */
    public static function ids($items): array
    {
        if ($items instanceof Arrayable) {
            $items = $items->toArray();
        } elseif (is_string($items)) {
            // 表单原始输入可能是 "1,2,3" 或 JSON 字符串.
            $items = Helper::array($items);
        }

        $ids = [];

        foreach ((array) $items as $item) {
            if (is_array($item) || is_object($item)) {
                $item = static::attribute($item, 'id');
            }

            if ($item === null || $item === '' || ! is_scalar($item)) {
                continue;
            }

            $ids[] = (string) $item;
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  mixed  $target
     * @param  string  $key
     * @return mixed
     */
    protected static function attribute($target, $key)
    {
        if (is_array($target)) {
            return $target[$key] ?? null;
        }

        if (is_object($target)) {
            return $target->{$key} ?? null;
        }

        return null;
    }
}
