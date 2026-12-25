<?php

namespace Dcat\Admin\Http\Actions\Extensions;

use Dcat\Admin\Admin;
use Dcat\Admin\Grid\RowAction;
use Dcat\Admin\Traits\AuthorizesByRoutePermission;

class Update extends RowAction
{
    use AuthorizesByRoutePermission;

    public function title()
    {
        $replace = ['version' => $this->row->extension->getLocalLatestVersion()];

        return sprintf('<b>%s</b>', trans('admin.upgrade_to_version', $replace));
    }

    public function handle()
    {
        $manager = Admin::extension()
            ->updateManager()
            ->update($this->getKey());

        return $this
            ->response()
            ->success(implode('<br>', $manager->notes))
            ->refresh();
    }

    /**
     * 扩展管理需要 auth/extensions 的修改权限（dcat-api 不经过路由权限中间件）.
     *
     * @param  mixed  $user
     * @return bool
     */
    protected function authorize($user): bool
    {
        return $this->userCanAccessAdminRoute($user, 'PUT', 'auth/extensions/'.$this->getKey());
    }
}
