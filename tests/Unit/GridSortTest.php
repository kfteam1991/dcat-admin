<?php

namespace Dcat\Admin\Tests\Unit;

use Dcat\Admin\Grid;
use Dcat\Admin\Grid\Model;
use Illuminate\Http\Request;

class GridSortTest extends TestCase
{
    protected function makeModel(array $sort)
    {
        $model = new Model(Request::create('/', 'GET', ['_sort' => $sort]));

        $grid = $this->createStub(Grid::class);
        $grid->method('makeName')->willReturnArgument(0);
        $model->setGrid($grid);

        return $model;
    }

    public function test_unregistered_column_is_rejected_even_without_sortable_columns()
    {
        $model = $this->makeModel(['column' => 'password', 'type' => 'asc']);

        $this->assertSame([null, null, null], $model->getSort());
    }

    public function test_registered_column_is_accepted()
    {
        $model = $this->makeModel(['column' => 'name', 'type' => 'DESC']);
        $model->addSortableColumn('name');

        $this->assertSame(['name', 'desc', null], $model->getSort());
    }

    public function test_request_cast_is_replaced_by_registered_cast()
    {
        $model = $this->makeModel(['column' => 'price', 'type' => 'asc', 'cast' => 'CHAR']);
        $model->addSortableColumn('price', 'UNSIGNED');

        $this->assertSame(['price', 'asc', 'UNSIGNED'], $model->getSort());

        $model = $this->makeModel(['column' => 'name', 'type' => 'asc', 'cast' => 'SIGNED']);
        $model->addSortableColumn('name');

        $this->assertSame(['name', 'asc', null], $model->getSort());
    }

    public function test_invalid_cast_or_type_is_rejected()
    {
        $model = $this->makeModel(['column' => 'name', 'type' => 'asc', 'cast' => 'CHAR) desc, (select 1']);
        $model->addSortableColumn('name');
        $this->assertSame([null, null, null], $model->getSort());

        $model = $this->makeModel(['column' => 'name', 'type' => 'asc;drop']);
        $model->addSortableColumn('name');
        $this->assertSame([null, null, null], $model->getSort());
    }

    public function test_invalid_registered_cast_is_ignored()
    {
        $model = $this->makeModel(['column' => 'name', 'type' => 'asc']);
        $model->addSortableColumn('name', 'CHAR) desc');

        $this->assertSame(['name', 'asc', null], $model->getSort());
    }
}
