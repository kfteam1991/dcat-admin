<?php

namespace Dcat\Admin\Tests\Unit;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\RoutingServiceProvider;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\TranslationServiceProvider;
use Illuminate\Validation\ValidationServiceProvider;
use PHPUnit\Framework\TestCase as BaseTestCase;

/**
 * 不依赖宿主应用与数据库的轻量单元测试基类.
 */
abstract class TestCase extends BaseTestCase
{
    /**
     * @var Application
     */
    protected $app;

    /**
     * 临时目录.
     *
     * @var string
     */
    protected $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = str_replace('\\', '/', sys_get_temp_dir()).'/dcat-unit-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/disk', 0777, true);

        $this->app = $app = new Application($this->root);
        $app->useLangPath(dirname(__DIR__, 2).'/resources/lang');

        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $admin = require dirname(__DIR__, 2).'/config/admin.php';
        $admin['upload']['disk'] = 'admin';

        $app->instance('config', new Repository([
            'app' => [
                'locale'          => 'en',
                'fallback_locale' => 'en',
                'key'             => 'base64:'.base64_encode(str_repeat('a', 32)),
                'url'             => 'http://localhost',
            ],
            'admin'       => $admin,
            'filesystems' => [
                'default' => 'admin',
                'disks'   => [
                    'admin' => [
                        'driver' => 'local',
                        'root'   => $this->root.'/disk',
                        'url'    => 'http://localhost/uploads',
                    ],
                ],
            ],
        ]));

        (new FilesystemServiceProvider($app))->register();
        (new TranslationServiceProvider($app))->register();
        (new ValidationServiceProvider($app))->register();
        (new RoutingServiceProvider($app))->register();

        $app->singleton('admin.context', \Dcat\Admin\Support\Context::class);
        $app->singleton('admin.translator', \Dcat\Admin\Support\Translator::class);
        $app->singleton('admin.app', \Dcat\Admin\Application::class);
        $app->singleton('admin.color', \Dcat\Admin\Color::class);
        $app->singleton(\Dcat\Admin\Contracts\ExceptionHandler::class, \Dcat\Admin\Exception\Handler::class);
        $app->instance(\Illuminate\Contracts\Debug\ExceptionHandler::class, new class implements \Illuminate\Contracts\Debug\ExceptionHandler {
            public function report(\Throwable $e)
            {
            }

            public function shouldReport(\Throwable $e)
            {
                return false;
            }

            public function render($request, \Throwable $e)
            {
                throw $e;
            }

            public function renderForConsole($output, \Throwable $e)
            {
            }
        });
        $app->bind('admin.web-uploader', \Dcat\Admin\Support\WebUploader::class);

        $this->setRequest([]);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->root);

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);

        parent::tearDown();
    }

    /**
     * 设置当前请求（可选择是否带 session）.
     *
     * @param  array  $input
     * @param  bool  $withSession
     * @return Request
     */
    protected function setRequest(array $input, bool $withSession = true)
    {
        $previous = $this->app->bound('request') ? $this->app['request'] : null;

        $request = Request::create('/admin/test', 'POST', $input);

        $session = $previous && $previous->hasSession()
            ? $previous->session()
            : ($this->app->bound('session') ? $this->app['session'] : new Store('dcat_test', new ArraySessionHandler(10)));

        $session->start();
        $this->app->instance('session', $session);
        $this->app->instance('session.store', $session);

        // 不附加 session 时模拟无状态请求（如 API），csrf_token() 等仍可用
        if ($withSession) {
            $request->setLaravelSession($session);
        }

        $this->app->instance('request', $request);

        return $request;
    }

    /**
     * 在测试磁盘上创建文件.
     *
     * @param  string  $path
     * @param  string  $content
     * @return string
     */
    protected function putDiskFile(string $path, string $content = 'x')
    {
        $full = $this->root.'/disk/'.$path;

        if (! is_dir(dirname($full))) {
            mkdir(dirname($full), 0777, true);
        }

        file_put_contents($full, $content);

        return $path;
    }

    protected function diskFileExists(string $path): bool
    {
        return is_file($this->root.'/disk/'.$path);
    }
}
