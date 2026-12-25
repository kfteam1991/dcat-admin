<?php

namespace Dcat\Admin\Http\Actions\Extensions;

use Dcat\Admin\Admin;
use Dcat\Admin\Grid\RowAction;
use Dcat\Admin\Traits\AuthorizesByRoutePermission;

class Uninstall extends RowAction
{
    use AuthorizesByRoutePermission;

    public function title()
    {
        $label = trans('admin.uninstall');

        return "<span class='text-danger'>{$label}</span>";
    }

    public function confirm()
    {
        return [trans('admin.confirm_uninstall'), $this->getKey()];
    }

    public function handle()
    {
        $manager = Admin::extension()
            ->updateManager()
            ->rollback($this->getKey());

        Admin::extension()->get($this->getKey())->uninstall();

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
