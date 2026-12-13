<?php

namespace Dcat\Admin\Support;

use Illuminate\Contracts\Support\Arrayable;
use Symfony\Component\HttpFoundation\JsonResponse as SymfonyJsonResponse;

/**
 * 记录当前会话中通过后台上传成功的文件路径.
 *
 * 新增页面删除文件、以及表单提交的文件字段值，只允许是"本条记录原有的文件"或"当前会话刚上传的文件"，
 * 防止通过伪造路径删除或挂接其他记录的文件。
 */
class UploadedFileRegistry
{
    const SESSION_KEY = 'admin.uploaded_files';

    /**
     * 会话中最多保留的路径数量，防止 session 无限增长.
     */
    const MAX_ENTRIES = 500;

    /**
     * 当前请求是否可以使用 session.
     *
     * @return bool
     */
    public static function available()
    {
        if (! function_exists('app') || ! app()->bound('request')) {
            return false;
        }

        $request = app('request');

        return method_exists($request, 'hasSession') && $request->hasSession();
    }

    /**
     * 记录上传成功的文件路径（相对路径与 URL 都可以传入）.
     *
     * @param  string|array  $paths
     * @return void
     */
    public static function remember($paths)
    {
        if (! static::available()) {
            return;
        }

        $session = app('request')->session();
        $stored = (array) $session->get(static::SESSION_KEY, []);

        foreach ((array) $paths as $path) {
            $key = static::key($path);

            if ($key === null) {
                continue;
            }

            unset($stored[$key]);
            $stored[$key] = time();
        }

        if (count($stored) > static::MAX_ENTRIES) {
            $stored = array_slice($stored, -static::MAX_ENTRIES, null, true);
        }

        $session->put(static::SESSION_KEY, $stored);
    }

    /**
     * 从上传接口的响应中提取文件路径并记录（兼容自定义 uploading/uploaded 回调返回的结果）.
     *
     * @param  mixed  $response
     * @return void
     */
    public static function rememberFromResponse($response)
    {
        $data = null;

        if ($response instanceof \Dcat\Admin\Http\JsonResponse) {
            $data = $response->toArray();
        } elseif ($response instanceof SymfonyJsonResponse) {
            $data = json_decode((string) $response->getContent(), true);
        } elseif ($response instanceof Arrayable) {
            $data = $response->toArray();
        } elseif (is_array($response)) {
            $data = $response;
        }

        if (! is_array($data)) {
            return;
        }

        $payload = isset($data['data']) && is_array($data['data']) ? $data['data'] : $data;

        $paths = [];
        foreach (['id', 'url', 'path'] as $name) {
            if (isset($payload[$name]) && is_string($payload[$name])) {
                $paths[] = $payload[$name];
            }
        }

        static::remember($paths);
    }

    /**
     * 判断路径是否为当前会话上传的文件.
     *
     * @param  mixed  $path
     * @return bool
     */
    public static function has($path)
    {
        if (! static::available()) {
            return false;
        }

        $key = static::key($path);

        if ($key === null) {
            return false;
        }

        return array_key_exists($key, (array) app('request')->session()->get(static::SESSION_KEY, []));
    }

    /**
     * 删除记录.
     *
     * @param  string|array  $paths
     * @return void
     */
    public static function forget($paths)
    {
        if (! static::available()) {
            return;
        }

        $session = app('request')->session();
        $stored = (array) $session->get(static::SESSION_KEY, []);

        foreach ((array) $paths as $path) {
            if (($key = static::key($path)) !== null) {
                unset($stored[$key]);
            }
        }

        $session->put(static::SESSION_KEY, $stored);
    }

    /**
     * @param  mixed  $path
     * @return string|null
     */
    protected static function key($path)
    {
        if (! is_string($path) || $path === '') {
            return null;
        }

        $path = str_replace('\\', '/', $path);

        // URL 只保留 path 部分，与磁盘相对路径统一比较
        if (preg_match('#^[a-z][a-z0-9+.\-]*://#i', $path)) {
            $path = (string) parse_url($path, PHP_URL_PATH);
        }

        $path = ltrim($path, '/');

        return $path === '' ? null : $path;
    }
}
