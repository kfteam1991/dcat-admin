<?php

namespace Dcat\Admin\Http\Actions\Extensions;

use Dcat\Admin\Admin;
use Dcat\Admin\Grid\RowAction;
use Dcat\Admin\Traits\AuthorizesByRoutePermission;

class Disable extends RowAction
{
    use AuthorizesByRoutePermission;

    public function title()
    {
        return sprintf('<span class="text-80">%s</span>', trans('admin.disable'));
    }

    public function handle()
    {
        Admin::extension()->enable($this->getKey(), false);

        return $this
            ->response()
            ->success(trans('admin.update_succeeded'))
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
