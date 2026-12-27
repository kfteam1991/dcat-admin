<?php

namespace Dcat\Admin\Http\Controllers;

use Dcat\Admin\Admin;
use Dcat\Admin\Form;
use Dcat\Admin\Grid;
use Dcat\Admin\Http\Auth\Permission;
use Dcat\Admin\Http\Auth\PrivilegeGuard;
use Dcat\Admin\Layout\Content;
use Dcat\Admin\Http\Repositories\Role;
use Dcat\Admin\Show;
use Dcat\Admin\Support\Helper;
use Dcat\Admin\Widgets\Tree;

class RoleController extends AdminController
{
    public function title()
    {
        return trans('admin.roles');
    }

    protected function grid()
    {
        return new Grid(new Role(), function (Grid $grid) {
            $grid->column('id', 'ID')->sortable();
            // $grid->column('slug')->label('primary');
            $grid->column('slug')->display(function ($slug) {
                // 使用 color 字段的值作为背景颜色，只接受颜色格式的值，避免注入样式或标签
                $color = is_string($this->color) && preg_match('/^(#[0-9a-f]{3,8}|[a-z]+|rgba?\([0-9.,%\s]+\))$/i', trim($this->color))
                    ? trim($this->color)
                    : '#d2d6de';
                $slug = Helper::escapeHtml($slug);

                return "<span class='label' style='background: {$color}; color: white;'>{$slug}</span>";
            });
            $grid->column('name');
            $grid->column('color');

            $grid->column('created_at');
            $grid->column('updated_at')->sortable();

            $grid->disableEditButton();
            $grid->showQuickEditButton();
            $grid->quickSearch(['id', 'name', 'slug']);
            $grid->enableDialogCreate();

            $grid->actions(function (Grid\Displayers\Actions $actions) {
                $roleModel = config('admin.database.roles_model');
                if ($roleModel::isAdministrator($actions->row->slug)) {
                    $actions->disableDelete();
                }
            });
        });
    }

    protected function detail($id)
    {
        return Show::make($id, new Role('permissions'), function (Show $show) {
            $show->field('id');
            $show->field('slug');
            $show->field('name');
            $show->field('color');

            $show->field('permissions')->unescape()->as(function ($permission) {
                $permissionModel = config('admin.database.permissions_model');
                $permissionModel = new $permissionModel();
                $nodes = $permissionModel->allNodes();

                $tree = Tree::make($nodes);

                $keyName = $permissionModel->getKeyName();
                $tree->check(
                    array_column(Helper::array($permission), $keyName)
                );

                return $tree->render();
            });

            $show->field('created_at');
            $show->field('updated_at');

            $roleModel = config('admin.database.roles_model');
            if ($show->getKey() == $roleModel::ADMINISTRATOR_ID) {
                $show->disableDeleteButton();
            }
        });
    }

    public function form()
    {
        $with = ['permissions'];

        if ($bindMenu = config('admin.menu.role_bind_menu', true)) {
            $with[] = 'menus';
        }

        return Form::make(Role::with($with), function (Form $form) use ($bindMenu) {
            $roleTable = config('admin.database.roles_table');
            $connection = config('admin.database.connection');

            $id = $form->getKey();

            $form->display('id', 'ID');

            $form->text('slug', trans('admin.slug'))
                ->required()
                ->creationRules(['required', "unique:{$connection}.{$roleTable}"])
                ->updateRules(['required', "unique:{$connection}.{$roleTable},slug,$id"]);

            $form->text('name', trans('admin.name'))->required();
            $form->color('color')->required();
            $form->tree('permissions')
                ->nodes(function () {
                    $permissionModel = config('admin.database.permissions_model');
                    $permissionModel = new $permissionModel();

                    return $permissionModel->allNodes();
                })
                ->customFormat(function ($v) {
                    if (! $v) {
                        return [];
                    }

                    return array_column($v, 'id');
                });

            if ($bindMenu) {
                $form->tree('menus', trans('admin.menu'))
                    ->treeState(false)
                    ->setTitleColumn('title')
                    ->nodes(function () {
                        $model = config('admin.database.menu_model');

                        return (new $model())->allNodes();
                    })
                    ->customFormat(function ($v) {
                        if (! $v) {
                            return [];
                        }

                        return array_column($v, 'id');
                    });
            }

            $form->display('created_at', trans('admin.created_at'));
            $form->display('updated_at', trans('admin.updated_at'));

            $roleModel = config('admin.database.roles_model');
            if ($id == $roleModel::ADMINISTRATOR_ID) {
                $form->disableDeleteButton();
            }
        })->saving(function (Form $form) {
            $user = Admin::user();

            if (PrivilegeGuard::isUnrestricted($user)) {
                return;
            }

            if (PrivilegeGuard::isAdministratorRole($form->input('slug'))) {
                return $form->response()->error(trans('admin.deny'));
            }

            if ($form->input('permissions') !== null) {
                $current = $form->isEditing() && $form->model() ? $form->model()->permissions : [];

                if (PrivilegeGuard::disallowedPermissionIds($user, $form->input('permissions'), $current)) {
                    return $form->response()->error(trans('admin.deny'));
                }
            }
        })->saved(function () {
            $model = config('admin.database.menu_model');
            (new $model())->flushCache();
        });
    }

    public function edit($id, Content $content)
    {
        $this->authorizeTargetRoles($id);

        return parent::edit($id, $content);
    }

    public function update($id)
    {
        $this->authorizeTargetRoles($id);

        return parent::update($id);
    }

    public function destroy($id)
    {
        $roleModel = config('admin.database.roles_model');
        if (in_array($roleModel::ADMINISTRATOR_ID, Helper::array($id))) {
            Permission::error();
        }

        $this->authorizeTargetRoles($id);

        return parent::destroy($id);
    }

    /**
     * 非超级管理员不能编辑或删除超级管理员角色.
     *
     * @param  mixed  $id
     * @return void
     */
    protected function authorizeTargetRoles($id)
    {
        $user = Admin::user();

        if (PrivilegeGuard::isUnrestricted($user)) {
            return;
        }

        $roleModel = config('admin.database.roles_model');

        foreach (Helper::array($id) as $key) {
            if (! PrivilegeGuard::canManageRole($user, $roleModel::find($key))) {
                Permission::error();
            }
        }
    }
}
