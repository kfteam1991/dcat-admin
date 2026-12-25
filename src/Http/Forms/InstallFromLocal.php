<?php

namespace Dcat\Admin\Http\Forms;

use Dcat\Admin\Admin;
use Dcat\Admin\Contracts\LazyRenderable;
use Dcat\Admin\Exception\RuntimeException;
use Dcat\Admin\Support\Helper;
use Dcat\Admin\Support\UploadedFileRegistry;
use Dcat\Admin\Traits\AuthorizesByRoutePermission;
use Dcat\Admin\Traits\LazyWidget;
use Dcat\Admin\Widgets\Form;

class InstallFromLocal extends Form implements LazyRenderable
{
    use LazyWidget;
    use AuthorizesByRoutePermission;

    /**
     * 安装扩展会执行扩展包中的代码，需要 auth/extensions 的新增权限.
     *
     * @param  mixed  $user
     * @return bool
     */
    protected function authorize($user): bool
    {
        return $this->userCanAccessAdminRoute($user, 'POST', 'auth/extensions');
    }

    public function handle(array $input)
    {
        $file = $input['extension'] ?? null;

        if (! $file || ! is_string($file)) {
            return $this->response()->error('Invalid arguments.');
        }

        try {
            $path = $this->getFilePath($file);

            $manager = Admin::extension();

            $extensionName = $manager->extract($path, true);

            if (! $extensionName) {
                return $this->response()->error(trans('admin.invalid_extension_package'));
            }

            $manager
                ->load()
                ->updateManager()
                ->update($extensionName);

            return $this->response()
                ->success(implode('<br>', $manager->updateManager()->notes))
                ->refresh();
        } catch (\Throwable $e) {
            Admin::reportException($e);

            return $this->response()->error($e->getMessage());
        } finally {
            if (! empty($path)) {
                @unlink($path);
            }
        }
    }

    public function form()
    {
        $this->file('extension')
            ->required()
            ->disk($this->disk())
            ->accept('zip', 'application/zip')
            ->autoUpload();
    }

    protected function getFilePath($file)
    {
        $root = config("filesystems.disks.{$this->disk()}.root");

        if (! $root) {
            throw new RuntimeException(sprintf('Missing \'root\' for disk [%s].', $this->disk()));
        }

        if (! is_string($file)) {
            throw new RuntimeException('Invalid extension file.');
        }

        $file = ltrim(str_replace('\\', '/', $file), '/');

        // 只接受磁盘根目录内、当前会话上传的 zip，防止通过 ../ 删除或解压任意文件
        if (! Helper::isSafeStoragePath($file)
            || strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'zip'
            || (UploadedFileRegistry::available() && ! UploadedFileRegistry::has($file))
        ) {
            throw new RuntimeException('Invalid extension file.');
        }

        $rootPath = realpath($root);
        $path = realpath(rtrim($root, '/\\').'/'.$file);

        if ($rootPath === false || $path === false || ! is_file($path)
            || strpos(str_replace('\\', '/', $path), rtrim(str_replace('\\', '/', $rootPath), '/').'/') !== 0
        ) {
            throw new RuntimeException('Invalid extension file.');
        }

        return $path;
    }

    protected function disk()
    {
        return config('admin.extension.disk') ?: 'local';
    }
}
