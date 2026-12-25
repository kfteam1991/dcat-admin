<?php

namespace Dcat\Admin\Traits;

use Illuminate\Http\Request;

/**
 * dcat-api/* 通用接口不经过路由权限中间件，内置的敏感 Action / Form
 * 通过本 trait 复用对应管理页面的路由权限进行授权.
 */
trait AuthorizesByRoutePermission
{
    /**
     * 判断用户是否有权访问指定的后台路由.
     *
     * @param  mixed  $user
     * @param  string  $method  HTTP 方法
     * @param  string  $path  相对后台前缀的路径，如 auth/extensions
     * @return bool
     */
    protected function userCanAccessAdminRoute($user, string $method, string $path): bool
    {
        if (! $user) {
            return false;
        }

        // 未开启权限控制时，所有已登录用户都可访问后台路由
        if (! config('admin.permission.enable')) {
            return true;
        }

        if (method_exists($user, 'isAdministrator') && $user->isAdministrator()) {
            return true;
        }

        if (! method_exists($user, 'allPermissions')) {
            return false;
        }

        $request = Request::create('/'.trim(admin_base_path($path), '/'), strtoupper($method));

        foreach ($user->allPermissions() as $permission) {
            if (method_exists($permission, 'shouldPassThrough') && $permission->shouldPassThrough($request)) {
                return true;
            }
        }

        return false;
    }
}
