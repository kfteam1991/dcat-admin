<?php

namespace Dcat\Admin\Tests\Unit;

use Dcat\Admin\Http\Controllers\ScaffoldController;

/**
 * 脚手架读取表结构时，表名必须作为绑定参数传入，不能拼进 SQL.
 */
class ScaffoldTableQueryTest extends TestCase
{
    protected $db;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections' => [
            'mysql' => ['driver' => 'mysql', 'database' => 'app', 'prefix' => 'pre_'],
        ]]);

        $this->db = new class {
            public $calls = [];

            public function connection($name = null)
            {
                return $this;
            }

            public function select($sql, $bindings = [])
            {
                $this->calls[] = [$sql, $bindings];

                return [];
            }
        };

        $this->app->instance('db', $this->db);
    }

    public function testTableNameIsBound()
    {
        $payload = "x' UNION SELECT password FROM admin_users -- ";

        $this->setRequest(['db' => 'app', 'tb' => $payload]);

        $result = (new ScaffoldController())->table();

        $this->assertSame(['status' => 1, 'list' => null], $result);
        $this->assertCount(1, $this->db->calls);

        [$sql, $bindings] = $this->db->calls[0];

        $this->assertStringNotContainsString('UNION', $sql);
        $this->assertStringNotContainsString('app', $sql);
        $this->assertSame(['app', 'pre_'.$payload], $bindings);
    }

    public function testNonStringInputIsRejected()
    {
        $this->setRequest(['db' => 'app', 'tb' => ['a' => 'b']]);

        $this->assertSame(['status' => 1, 'list' => []], (new ScaffoldController())->table());
        $this->assertCount(0, $this->db->calls);
    }
}
