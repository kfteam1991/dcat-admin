<?php

namespace Dcat\Admin\Tests\Unit;

use Dcat\Admin\Http\Auth\PrivilegeGuard;
use Dcat\Admin\Models\Permission;
use Dcat\Admin\Models\Role;
use Illuminate\Support\Collection;

/**
 * 有“用户管理 / 角色管理”权限的非超级管理员不能借此提权.
 */
class PrivilegeGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['admin.permission.enable' => true]);

        PrivilegeGuard::resolveAdministratorRoleIdsUsing(function () {
            return [1];
        });
    }

    protected function tearDown(): void
    {
        PrivilegeGuard::resolveAdministratorRoleIdsUsing(null);

        parent::tearDown();
    }

    /**
     * @param  array  $roles  [[id, slug], ...]
     * @param  array  $permissionIds
     * @return object
     */
    protected function makeUser(array $roles, array $permissionIds = [])
    {
        $roleModels = new Collection();
        foreach ($roles as [$id, $slug]) {
            $role = new Role();
            $role->setRawAttributes(['id' => $id, 'slug' => $slug]);
            $roleModels->push($role);
        }

        $permissions = new Collection();
        foreach ($permissionIds as $id) {
            $permission = new Permission();
            $permission->setRawAttributes(['id' => $id]);
            $permissions->push($permission);
        }

        return new class($roleModels, $permissions) {
            public $id;

            public $roles;

            private $permissions;

            public function __construct($roles, $permissions)
            {
                $this->roles = $roles;
                $this->permissions = $permissions;
            }

            public function isAdministrator(): bool
            {
                return $this->roles->pluck('slug')->contains(Role::ADMINISTRATOR);
            }

            public function allPermissions()
            {
                return $this->permissions;
            }
        };
    }

    public function testAdministratorAndDisabledPermissionAreUnrestricted()
    {
        $admin = $this->makeUser([[1, 'administrator']]);
        $this->assertSame([], PrivilegeGuard::disallowedRoleIds($admin, [1, 2, 3]));
        $this->assertNull(PrivilegeGuard::selectableRoleIds($admin));

        config(['admin.permission.enable' => false]);
        $manager = $this->makeUser([[2, 'user-manager']]);
        $this->assertSame([], PrivilegeGuard::disallowedRoleIds($manager, [1]));
        $this->assertTrue(PrivilegeGuard::canManageUser($manager, ['id' => 1]));
    }

    public function testManagerCannotAssignAdministratorOrForeignRoles()
    {
        $manager = $this->makeUser([[2, 'user-manager'], [3, 'editor']]);

        // 自己拥有的角色可以分配
        $this->assertSame([], PrivilegeGuard::disallowedRoleIds($manager, ['2', '3']));
        // 超级管理员角色永远不行
        $this->assertSame(['1'], PrivilegeGuard::disallowedRoleIds($manager, ['1', '2']));
        // 自己没有的角色不能新增
        $this->assertSame(['4'], PrivilegeGuard::disallowedRoleIds($manager, [3, 4]));
        // 原始表单输入可能是逗号分隔字符串
        $this->assertSame(['1', '4'], PrivilegeGuard::disallowedRoleIds($manager, '1,2,4'));
        // 目标用户原本就有的角色可以保留
        $this->assertSame([], PrivilegeGuard::disallowedRoleIds($manager, [3, 4], [['id' => 4, 'slug' => 'finance']]));
        // 即使目标原本就是超管角色，也不能提交
        $this->assertSame(['1'], PrivilegeGuard::disallowedRoleIds($manager, [1], [['id' => 1]]));
    }

    public function testSelectableRolesExcludeAdministrator()
    {
        $manager = $this->makeUser([[2, 'user-manager']]);

        $this->assertSame(['2', '5'], PrivilegeGuard::selectableRoleIds($manager, [['id' => 5], ['id' => 1]]));
    }

    public function testManagerCannotGrantPermissionsTheyDoNotHold()
    {
        $manager = $this->makeUser([[2, 'role-manager']], [10, 11]);

        $this->assertSame([], PrivilegeGuard::disallowedPermissionIds($manager, '10,11'));
        $this->assertSame(['12'], PrivilegeGuard::disallowedPermissionIds($manager, [10, 12]));
        // 角色原本就有的权限可以保留
        $this->assertSame([], PrivilegeGuard::disallowedPermissionIds($manager, [10, 12], [['id' => 12]]));
        $this->assertSame([], PrivilegeGuard::disallowedPermissionIds($manager, []));
    }

    public function testManagerCannotManageSuperAdministrators()
    {
        $manager = $this->makeUser([[2, 'user-manager']]);

        $this->assertFalse(PrivilegeGuard::canManageUser($manager, ['id' => 1, 'roles' => []]));
        $this->assertFalse(PrivilegeGuard::canManageUser($manager, ['id' => 7, 'roles' => [['id' => 1, 'slug' => 'administrator']]]));
        $this->assertTrue(PrivilegeGuard::canManageUser($manager, ['id' => 7, 'roles' => [['id' => 3, 'slug' => 'editor']]]));

        $target = $this->makeUser([[1, 'administrator']]);
        $target->id = 9;
        $this->assertFalse(PrivilegeGuard::canManageUser($manager, $target));
    }

    public function testManagerCannotManageAdministratorRole()
    {
        $manager = $this->makeUser([[2, 'role-manager']]);

        $this->assertFalse(PrivilegeGuard::canManageRole($manager, ['id' => 1, 'slug' => 'administrator']));
        $this->assertFalse(PrivilegeGuard::canManageRole($manager, ['id' => 1, 'slug' => 'renamed']));
        $this->assertFalse(PrivilegeGuard::canManageRole($manager, ['id' => 8, 'slug' => 'Administrator']));
        $this->assertTrue(PrivilegeGuard::canManageRole($manager, ['id' => 8, 'slug' => 'editor']));
    }

    public function testAdministratorSlugDetection()
    {
        $this->assertTrue(PrivilegeGuard::isAdministratorRole('administrator'));
        $this->assertTrue(PrivilegeGuard::isAdministratorRole(' ADMINISTRATOR '));
        $this->assertFalse(PrivilegeGuard::isAdministratorRole('administrators'));
        $this->assertFalse(PrivilegeGuard::isAdministratorRole(null));
        $this->assertFalse(PrivilegeGuard::isAdministratorRole(['administrator']));
    }
}
