<?php

namespace Dcat\Admin\Tests\Unit;

use Dcat\Admin\Extend\Setting;
use Dcat\Admin\Http\Actions\Extensions\Disable;
use Dcat\Admin\Http\Actions\Extensions\Enable;
use Dcat\Admin\Http\Actions\Extensions\Uninstall;
use Dcat\Admin\Http\Actions\Extensions\Update;
use Dcat\Admin\Http\Actions\Menu\Show;
use Dcat\Admin\Http\Forms\InstallFromLocal;
use Dcat\Admin\Models\Permission;
use Dcat\Admin\Support\UploadedFileRegistry;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * dcat-api/* 接口不经过路由权限中间件，内置的扩展管理与菜单操作必须自行授权.
 */
class ApiActionAuthorizationTest extends TestCase
{
    /**
     * @param  bool  $admin
     * @param  array  $permissions  [[http_path, http_method], ...]
     * @return object
     */
    protected function makeUser(bool $admin, array $permissions = [])
    {
        $models = new Collection();
        foreach ($permissions as $i => [$path, $method]) {
            $permission = new Permission();
            $permission->setRawAttributes(['id' => $i + 1, 'http_path' => $path, 'http_method' => $method]);
            $models->push($permission);
        }

        return new class($admin, $models) {
            private $admin;

            private $permissions;

            public function __construct($admin, $permissions)
            {
                $this->admin = $admin;
                $this->permissions = $permissions;
            }

            public function isAdministrator(): bool
            {
                return $this->admin;
            }

            public function allPermissions()
            {
                return $this->permissions;
            }
        };
    }

    protected function authorize($target, $user): bool
    {
        $method = new \ReflectionMethod($target, 'authorize');

        return $method->invoke($target, $user);
    }

    public static function extensionActions()
    {
        return [
            'Enable'    => [Enable::class],
            'Disable'   => [Disable::class],
            'Update'    => [Update::class],
            'Uninstall' => [Uninstall::class],
        ];
    }

    #[DataProvider('extensionActions')]
    public function test_extension_actions_require_extension_permission($class)
    {
        $action = new $class();
        $action->setKey('vendor/demo');

        $this->assertFalse($this->authorize($action, null), 'Guests are denied');
        $this->assertFalse($this->authorize($action, $this->makeUser(false)), 'Users without permissions are denied');
        $this->assertFalse($this->authorize($action, $this->makeUser(false, [['/auth/users*', '']])), 'Unrelated permission is denied');
        $this->assertFalse($this->authorize($action, $this->makeUser(false, [['/auth/extensions*', 'GET']])), 'Read-only permission is denied');

        $this->assertTrue($this->authorize($action, $this->makeUser(false, [['/auth/extensions*', '']])));
        $this->assertTrue($this->authorize($action, $this->makeUser(false, [['/auth/extensions*', 'PUT']])));
        $this->assertTrue($this->authorize($action, $this->makeUser(true)));
    }

    public function test_install_from_local_requires_create_permission()
    {
        $form = new InstallFromLocal();

        $this->assertFalse($this->authorize($form, $this->makeUser(false)));
        $this->assertFalse($this->authorize($form, $this->makeUser(false, [['/auth/extensions*', 'GET,PUT']])));
        $this->assertTrue($this->authorize($form, $this->makeUser(false, [['/auth/extensions*', 'POST']])));
        $this->assertTrue($this->authorize($form, $this->makeUser(true)));
    }

    public function test_extension_setting_requires_extension_permission()
    {
        $setting = new class extends Setting {
            public function form()
            {
            }
        };

        $this->assertFalse($this->authorize($setting, $this->makeUser(false, [['/auth/menu*', '']])));
        $this->assertTrue($this->authorize($setting, $this->makeUser(false, [['/auth/extensions*', '']])));
    }

    public function test_menu_show_requires_menu_permission()
    {
        $action = new Show();
        $action->setKey(5);

        $this->assertFalse($this->authorize($action, $this->makeUser(false)));
        $this->assertFalse($this->authorize($action, $this->makeUser(false, [['/auth/menu*', 'GET']])));
        $this->assertTrue($this->authorize($action, $this->makeUser(false, [['/auth/menu*', '']])));
    }

    public function test_permission_disabled_allows_logged_in_users_only()
    {
        config(['admin.permission.enable' => false]);

        $action = new Enable();
        $action->setKey('vendor/demo');

        $this->assertTrue($this->authorize($action, $this->makeUser(false)));
        $this->assertFalse($this->authorize($action, null));
    }

    /**
     * @return array [form, getFilePath reflection]
     */
    protected function installForm()
    {
        config([
            'admin.extension.disk'         => 'admin',
            'filesystems.disks.admin.root' => $this->root.'/disk',
        ]);

        $form = new InstallFromLocal();
        $method = new \ReflectionMethod($form, 'getFilePath');

        return [$form, $method];
    }

    public function test_install_path_traversal_is_rejected_and_file_is_not_deleted()
    {
        file_put_contents($this->root.'/victim.env', 'APP_KEY=secret');
        [$form] = $this->installForm();

        $response = $form->handle(['extension' => '../victim.env']);

        $this->assertFileExists($this->root.'/victim.env', 'File outside the disk must not be deleted');
        $this->assertFalse($response->toArray()['status']);
    }

    public function test_install_rejects_files_not_uploaded_in_this_session()
    {
        $this->putDiskFile('files/other.zip', 'zip');
        $this->putDiskFile('files/mine.zip', 'zip');
        $this->putDiskFile('files/mine.txt', 'txt');
        UploadedFileRegistry::remember(['files/mine.zip', 'files/mine.txt']);

        [$form, $getFilePath] = $this->installForm();

        $this->assertSame(
            str_replace('\\', '/', realpath($this->root.'/disk/files/mine.zip')),
            str_replace('\\', '/', $getFilePath->invoke($form, 'files/mine.zip'))
        );

        foreach (['files/other.zip', 'files/mine.txt', '../victim.zip', 'files/missing.zip', ['files/mine.zip']] as $bad) {
            try {
                $getFilePath->invoke($form, $bad);
                $this->fail('Expected rejection for '.json_encode($bad));
            } catch (\Dcat\Admin\Exception\RuntimeException $e) {
                $this->assertSame('Invalid extension file.', $e->getMessage());
            }
        }

        // 被拒绝的文件不会被删除
        $form->handle(['extension' => 'files/other.zip']);
        $this->assertTrue($this->diskFileExists('files/other.zip'));
    }
}
