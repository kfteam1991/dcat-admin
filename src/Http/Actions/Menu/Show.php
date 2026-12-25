<?php

namespace Dcat\Admin\Http\Actions\Menu;

use Dcat\Admin\Traits\AuthorizesByRoutePermission;
use Dcat\Admin\Tree\RowAction;

class Show extends RowAction
{
    use AuthorizesByRoutePermission;

    public function handle()
    {
        $key = $this->getKey();

        $menuModel = config('admin.database.menu_model');
        $menu = $menuModel::find($key);

        $menu->update(['show' => $menu->show ? 0 : 1]);

        return $this
            ->response()
            ->success(trans('admin.update_succeeded'))
            ->location('auth/menu');
    }

    /**
     * 切换菜单显示需要 auth/menu 的修改权限.
     *
     * @param  mixed  $user
     * @return bool
     */
    protected function authorize($user): bool
    {
        return $this->userCanAccessAdminRoute($user, 'PUT', 'auth/menu/'.$this->getKey());
    }

    public function title()
    {
        $icon = $this->getRow()->show ? 'icon-eye-off' : 'icon-eye';

        return "&nbsp;<i class='feather $icon'></i>&nbsp;";
    }
}
