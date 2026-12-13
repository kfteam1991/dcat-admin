<?php

namespace Dcat\Admin\Form\Field;

use Dcat\Admin\Exception\UploadException;
use Dcat\Admin\Support\Helper;
use Dcat\Admin\Support\ImageCompressor;
use Dcat\Admin\Support\UploadedFileRegistry;
use Dcat\Admin\Traits\HasUploadedFile;
use Illuminate\Http\File as HttpFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

trait UploadField
{
    use HasUploadedFile {
        disk as _disk;
    }

    /**
     * Upload directory.
     *
     * @var string
     */
    protected $directory = '';

    /**
     * File name.
     *
     * @var null
     */
    protected $name = null;

    /**
     * Storage instance.
     *
     * @var \Illuminate\Filesystem\Filesystem
     */
    protected $storage;

    /**
     * If use unique name to store upload file.
     *
     * @var bool
     */
    protected $useUniqueName = false;

    /**
     * If use sequence name to store upload file.
     *
     * @var bool
     */
    protected $useSequenceName = false;

    /**
     * Controls the storage permission. Could be 'private' or 'public'.
     *
     * @var string
     */
    protected $storagePermission;

    /**
     * @var string
     */
    protected $tempFilePath;

    /**
     * Retain file when delete record from DB.
     *
     * @var bool
     */
    protected $retainable = false;

    /**
     * @var bool
     */
    protected $saveFullUrl = false;

    /**
     * 当前字段的图片压缩覆写配置.
     *
     * @var array
     */
    protected $compressOptions = [];

    /**
     * Initialize the storage instance.
     *
     * @return void.
     */
    protected function initStorage()
    {
        $this->disk(config('admin.upload.disk'));

        if (! $this->storage) {
            $this->storage = false;
        }
    }

    /**
     * 若目标文件名已存在则自动重命名（兼容压缩转换后的新扩展名）.
     *
     * @param  UploadedFile  $file
     * @return void
     */
    public function renameIfExists(UploadedFile $file)
    {
        $path = $this->buildRelativePath((string) $this->getDirectory(), (string) $this->name);

        if ($this->getStorage()->exists($path)) {
            $ext = pathinfo((string) $this->name, PATHINFO_EXTENSION);
            $newName = $this->generateUniqueName($file);
            $this->name = $ext !== '' ? $this->replaceNameExtension($newName, $ext) : $newName;
        }
    }

    /**
     * @return string
     */
    protected function getUploadPath()
    {
        return $this->buildRelativePath((string) $this->getDirectory(), (string) $this->name);
    }

    /**
     * Get store name of upload file.
     *
     * @param  UploadedFile  $file
     * @return string
     */
    protected function getStoreName(UploadedFile $file)
    {
        if ($this->useUniqueName) {
            return $this->generateUniqueName($file);
        }

        if ($this->useSequenceName) {
            return $this->generateSequenceName($file);
        }

        if ($this->name instanceof \Closure) {
            $this->name = $this->name->call($this->values(), $file);
        }

        if ($this->name !== '' && is_string($this->name)) {
            return $this->name;
        }

        return $file->getClientOriginalName();
    }

    /**
     * Get directory for store file.
     *
     * @return mixed|string
     */
    public function getDirectory()
    {
        if ($this->directory instanceof \Closure) {
            $this->directory = $this->directory->call($this->values(), $this->form);
        }

        return $this->directory ?: $this->defaultDirectory();
    }

    /**
     * Indicates if the underlying field is retainable.
     *
     * @param  bool  $retainable
     * @return $this
     */
    public function retainable(bool $retainable = true)
    {
        $this->retainable = $retainable;

        return $this;
    }

    public function saveFullUrl(bool $value = true)
    {
        $this->saveFullUrl = $value;

        return $this;
    }

    /**
     * 配置当前字段的服务端图片压缩参数，传入 false 可关闭压缩.
     *
     * 注意：compress() 是 WebUploader 已有的前端压缩选项，这里使用不同的方法名以免 trait 方法冲突.
     *
     * @param  bool|array  $options
     * @return $this
     */
    public function imageCompress($options = true)
    {
        if (is_bool($options)) {
            $this->compressOptions['enable'] = $options;
        } elseif (is_array($options)) {
            $this->compressOptions = array_merge($this->compressOptions, $options);
        }

        return $this;
    }

    /**
     * 禁用当前字段的图片上传压缩与格式转换.
     *
     * @return $this
     */
    public function disableImageCompress()
    {
        return $this->imageCompress(false);
    }

    /**
     * Upload File.
     *
     * @param  UploadedFile  $file
     * @return Response
     */
    public function upload(UploadedFile $file)
    {
        $request = request();

        $id = $request->get('_id');

        if (! $id) {
            return $this->responseErrorMessage('Missing id');
        }

        if ($errors = $this->getValidationErrors($file)) {
            return $this->responseValidationMessage($errors);
        }

        $this->name = $this->getStoreName($file);

        // 禁止上传可执行脚本等危险文件（php/phtml/phar/html/svg ...），可通过 admin.upload.forbidden_extensions 配置
        if (Helper::isForbiddenUploadExtension($file->getClientOriginalName())
            || Helper::isForbiddenUploadExtension($this->name)
            || ! Helper::isSafeStoragePath($this->name)
            || strpos(str_replace('\\', '/', $this->name), '/') !== false
        ) {
            return $this->responseErrorMessage(trans('admin.uploader.Q_TYPE_DENIED'));
        }

        // 执行前置图片处理（如 ImageField 的 Intervention 裁剪/滤镜）
        $this->prepareFile($file);

        $originalName = $this->name;
        $compressResult = null;
        $fileToStore = $file;

        try {
            if ($this->isImage($file)) {
                $compressor = app()->bound(ImageCompressor::class)
                    ? app(ImageCompressor::class)
                    : new ImageCompressor();

                $compressResult = $compressor->compress($file, $this->compressOptions);

                if ($compressResult->isConverted()) {
                    $newName = $this->replaceNameExtension($this->name, $compressResult->getExtension());
                    if (! Helper::isForbiddenUploadExtension($newName) && Helper::isSafeStoragePath($newName)) {
                        $this->name = $newName;
                        $fileToStore = new HttpFile($compressResult->getPath());
                    }
                }
            }

            if ($this->options['override']) {
                $this->remove();
            }

            $this->renameIfExists($file);

            // 此时最终文件名与扩展名已确定，生成缩略图可与主图扩展名保持一致
            $this->afterFilePrepared($fileToStore);

            $directory = (string) $this->getDirectory();

            if (! is_null($this->storagePermission)) {
                $result = $this->getStorage()->putFileAs($directory, $fileToStore, $this->name, $this->storagePermission);
            } else {
                $result = $this->getStorage()->putFileAs($directory, $fileToStore, $this->name);
            }

            // 当显式配置保留原图且发生了格式转换时，额外存储一份原文件
            $deleteOriginal = $this->compressOptions['delete_original']
                ?? config('admin.upload.image_compress.delete_original', true);
            if ($result && ! $deleteOriginal && $originalName !== $this->name) {
                if (! is_null($this->storagePermission)) {
                    $this->getStorage()->putFileAs($directory, $file, $originalName, $this->storagePermission);
                } else {
                    $this->getStorage()->putFileAs($directory, $file, $originalName);
                }
            }
        } finally {
            if ($compressResult) {
                $compressResult->cleanup();
            }
        }

        if ($result) {
            $path = $this->getUploadPath();
            $url = $this->objectUrl($path);

            // 上传成功
            return $this->responseUploaded($this->saveFullUrl ? $url : $path, $url);
        }

        // 上传失败
        throw new UploadException(trans('admin.uploader.upload_failed'));
    }

    /**
     * 判断是否为可处理的位图图片（兼容 PHP 7.1+，排除 SVG）.
     *
     * @param  UploadedFile  $file
     * @return bool
     */
    protected function isImage($file)
    {
        $mimeType = (string) $file->getMimeType();

        return Str::startsWith($mimeType, 'image/') && $mimeType !== 'image/svg+xml';
    }

    /**
     * 文件压缩及最终命名确定后的钩子（用于生成与主图同扩展名的缩略图等）.
     *
     * @param  \SplFileInfo  $file
     * @return void
     */
    protected function afterFilePrepared($file)
    {
    }

    /**
     * 安全替换文件扩展名.
     *
     * @param  string  $name
     * @param  string  $newExtension
     * @return string
     */
    protected function replaceNameExtension(string $name, string $newExtension): string
    {
        $ext = strtolower(ltrim($newExtension, '.'));
        if ($ext === '') {
            return $name;
        }

        if (strpos($name, '.') !== false) {
            return preg_replace('/\.[^.]+$/', '.'.$ext, $name);
        }

        return $name.'.'.$ext;
    }

    /**
     * 规范化拼接磁盘相对路径（统一使用正斜杠，兼容 Windows）.
     *
     * @param  string  $directory
     * @param  string  $name
     * @return string
     */
    protected function buildRelativePath(string $directory, string $name): string
    {
        $dir = trim(str_replace('\\', '/', $directory), '/');
        $file = ltrim(str_replace('\\', '/', $name), '/');

        return $dir === '' ? $file : $dir.'/'.$file;
    }

    public function remove()
    {
        if ($this->getStorage()->exists("{$this->getDirectory()}/$this->name")) {
            $this->getStorage()->delete("{$this->getDirectory()}/$this->name");
        }
    }

    /**
     * @param  UploadedFile  $file
     */
    protected function prepareFile(UploadedFile $file)
    {
    }

    /**
     * Specify the directory and name for upload file.
     *
     * @param  string|\Closure  $directory
     * @param  null|string  $name
     * @return $this
     */
    public function move($directory, $name = null)
    {
        $this->dir($directory);

        $this->name($name);

        return $this;
    }

    /**
     * Specify the directory upload file.
     *
     * @param  string|\Closure  $dir
     * @return $this
     */
    public function dir($dir)
    {
        if ($dir) {
            $this->directory = $dir;
        }

        return $this;
    }

    /**
     * Set name of store name.
     *
     * @param  string|callable  $name
     * @return $this
     */
    public function name($name)
    {
        if ($name) {
            $this->name = $name;
        }

        return $this;
    }

    /**
     * Use unique name for store upload file.
     *
     * @return $this
     */
    public function uniqueName()
    {
        $this->useUniqueName = true;

        return $this;
    }

    /**
     * Use sequence name for store upload file.
     *
     * @return $this
     */
    public function sequenceName()
    {
        $this->useSequenceName = true;

        return $this;
    }

    /**
     * Generate a unique name for uploaded file.
     *
     * @param  UploadedFile  $file
     * @return string
     */
    protected function generateUniqueName(UploadedFile $file)
    {
        return md5(uniqid()).'.'.$file->getClientOriginalExtension();
    }

    /**
     * Generate a sequence name for uploaded file.
     *
     * @param  UploadedFile  $file
     * @return string
     */
    protected function generateSequenceName(UploadedFile $file)
    {
        $index = 1;
        $extension = $file->getClientOriginalExtension();
        $originalName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $newName = $originalName.'_'.$index.'.'.$extension;

        while ($this->getStorage()->exists("{$this->getDirectory()}/$newName")) {
            $index++;
            $newName = $originalName.'_'.$index.'.'.$extension;
        }

        return $newName;
    }

    /**
     * @param  UploadedFile  $file
     * @return bool|\Illuminate\Support\MessageBag
     */
    protected function getValidationErrors(UploadedFile $file)
    {
        $data = $rules = $attributes = [];

        // 如果文件上传有错误，则直接返回错误信息
        if ($file->getError() !== UPLOAD_ERR_OK) {
            return $file->getErrorMessage();
        }

        if (! $fieldRules = $this->getRules()) {
            return false;
        }

        Arr::set($rules, $this->column, $fieldRules);
        Arr::set($attributes, $this->column, $this->label);
        Arr::set($data, $this->column, $file);

        /* @var \Illuminate\Validation\Validator $validator */
        $validator = Validator::make($data, $rules, $this->validationMessages, $attributes);

        if (! $validator->passes()) {
            $errors = $validator->errors()->getMessages()[$this->column];

            return implode('<br> ', $errors);
        }
    }

    /**
     * Destroy original files.
     *
     * @return void.
     */
    public function destroy()
    {
        $this->deleteFile($this->original);
    }

    /**
     * Destroy original files.
     *
     * @param $file
     */
    public function destroyIfChanged($file)
    {
        if (! $file || ! $this->original) {
            return $this->destroy();
        }

        $file = array_filter((array) $file);
        $original = (array) $this->original;

        $this->deleteFile(Arr::except(array_combine($original, $original), $file));
    }

    /**
     * 判断请求传入的文件路径是否允许被当前字段删除（防止目录穿越或越权删除其他目录文件）.
     *
     * @param  mixed  $path
     * @return bool
     */
    public function isDeletablePath($path)
    {
        $path = $this->normalizeStoragePath($path);

        if ($path === null || ! Helper::isSafeStoragePath($path)) {
            return false;
        }

        $directory = trim(str_replace('\\', '/', (string) $this->getDirectory()), '/');

        return $directory === '' || strpos($path, $directory.'/') === 0;
    }

    /**
     * 判断请求传入的文件路径是否允许删除：必须位于字段目录下，
     * 且属于本条记录原有的文件或当前会话刚上传的文件（防止删除同目录下其他记录的文件）.
     *
     * @param  mixed  $path
     * @return bool
     */
    public function canDeletePath($path)
    {
        if (! $this->isDeletablePath($path)) {
            return false;
        }

        // 默认值通常是共享的公共文件，不允许通过删除接口删除；
        // 无 session 的场景（如无状态接口）无法追踪上传记录，退回到目录校验
        return $this->ownsPath($path, false) || ! UploadedFileRegistry::available();
    }

    /**
     * 判断路径是否属于当前字段：本条记录原有的值、（可选）字段默认值或当前会话上传的文件.
     *
     * @param  mixed  $path
     * @param  bool  $includeDefault
     * @return bool
     */
    public function ownsPath($path, bool $includeDefault = true)
    {
        $normalized = $this->normalizeStoragePath($path);

        if ($normalized === null) {
            return false;
        }

        foreach ($this->knownFilePaths($includeDefault) as $known) {
            if ($this->normalizeStoragePath($known) === $normalized) {
                return true;
            }
        }

        return UploadedFileRegistry::has($path) || UploadedFileRegistry::has($normalized);
    }

    /**
     * 当前字段已知的合法文件路径（原始值 + 可选默认值）.
     *
     * @param  bool  $includeDefault
     * @return array
     */
    protected function knownFilePaths(bool $includeDefault = true)
    {
        $paths = Helper::array($this->original, true);
        $default = null;

        if ($includeDefault) {
            try {
                $default = $this->default();
            } catch (\Throwable $e) {
                $default = null;
            }
        }

        if ($default) {
            $paths = array_merge($paths, Helper::array($default, true));
        }

        return array_filter($paths, 'is_string');
    }

    /**
     * 是否校验表单提交的文件路径（仅数据表单，工具表单不会自动删除文件）.
     *
     * @return bool
     */
    protected function shouldVerifySubmittedPaths()
    {
        return $this->form instanceof \Dcat\Admin\Form
            && config('admin.upload.verify_submitted_paths', true);
    }

    /**
     * 判断表单提交的文件路径是否可以保存.
     *
     * @param  mixed  $path
     * @return bool
     */
    public function isAcceptableSubmittedPath($path)
    {
        if (! $this->shouldVerifySubmittedPaths()) {
            return true;
        }

        if ($this->ownsPath($path)) {
            return true;
        }

        return ! UploadedFileRegistry::available() && $this->isDeletablePath($path);
    }

    /**
     * 找出表单提交值中不可接受的路径.
     *
     * @param  mixed  $value
     * @return array
     */
    public function rejectedSubmittedPaths($value)
    {
        if (! $this->shouldVerifySubmittedPaths()) {
            return [];
        }

        $rejected = [];

        foreach (Helper::array($value, true) as $path) {
            if (! is_string($path) || ! $this->isAcceptableSubmittedPath($path)) {
                $rejected[] = $path;
            }
        }

        return $rejected;
    }

    /**
     * 过滤表单提交值，去掉伪造的文件路径，防止把其他记录的文件挂到本记录后再通过修改字段删除.
     *
     * @param  mixed  $value
     * @return mixed
     */
    protected function filterSubmittedPaths($value)
    {
        if (! $this->shouldVerifySubmittedPaths() || $value === null || $value === '' || $value === []) {
            return $value;
        }

        // 只过滤来自请求的路径；saving 等回调中由开发者设置的值不在请求里，保持原样
        // 多文件字段在前端可能以逗号分隔字符串提交，需要将拆分后的路径一并纳入请求集合
        $requestValues = [];
        foreach (Arr::flatten(request()->all()) as $item) {
            if (! is_string($item) || $item === '') {
                continue;
            }

            $requestValues[$item] = true;

            if (strpos($item, ',') !== false) {
                foreach (explode(',', $item) as $part) {
                    $part = trim($part);
                    if ($part !== '') {
                        $requestValues[$part] = true;
                    }
                }
            }
        }

        $accept = function ($path) use ($requestValues) {
            return is_string($path)
                && (! isset($requestValues[$path]) || $this->isAcceptableSubmittedPath($path));
        };

        if (is_array($value)) {
            return array_values(array_filter($value, $accept));
        }

        if ($accept($value)) {
            return $value;
        }

        // 单文件字段被拒绝时保持原值（original 已被格式化为数组）
        $original = Helper::array($this->original, true);

        return $original ? reset($original) : null;
    }

    /**
     * 从当前会话的上传记录中清理指定路径（同时清理相对路径与完整 URL 两种 key，避免残留）.
     *
     * @param  string|array  $paths
     * @return void
     */
    public function forgetUploadedPaths($paths)
    {
        $targets = [];

        foreach ((array) $paths as $path) {
            if (! is_string($path) || $path === '') {
                continue;
            }

            $targets[] = $path;

            $normalized = $this->normalizeStoragePath($path);
            if ($normalized !== null) {
                $targets[] = $normalized;

                try {
                    $url = $this->objectUrl($normalized);
                    if (is_string($url) && $url !== '') {
                        $targets[] = $url;
                    }
                } catch (\Throwable $e) {
                    // 忽略不支持生成 URL 的存储驱动
                }
            }
        }

        if ($targets) {
            UploadedFileRegistry::forget($targets);
        }
    }

    /**
     * 将 URL 或路径规范化为磁盘相对路径.
     *
     * @param  mixed  $path
     * @return string|null
     */
    protected function normalizeStoragePath($path)
    {
        if (! is_string($path) || $path === '') {
            return null;
        }

        try {
            $prefix = (string) $this->getStorage()->url('');
        } catch (\Throwable $e) {
            // 部分驱动不支持生成 URL
            $prefix = '';
        }

        if ($prefix !== '' && strpos($path, $prefix) === 0) {
            $path = substr($path, strlen($prefix));
        }

        $path = ltrim(str_replace('\\', '/', $path), '/');

        return $path === '' ? null : $path;
    }

    /**
     * Destroy files.
     *
     * @param  string|array  $path
     */
    public function deleteFile($paths)
    {
        if (! $paths || $this->retainable) {
            return;
        }

        if (method_exists($this, 'destroyThumbnail')) {
            $this->destroyThumbnail($paths);
        }

        $storage = $this->getStorage();

        foreach ((array) $paths as $path) {
            if ($storage->exists($path)) {
                $storage->delete($path);
            } else {
                $prefix = $storage->url('');
                $path = str_replace($prefix, '', $path);

                if ($storage->exists($path)) {
                    $storage->delete($path);
                }
            }
        }
    }

    /**
     * Get storage instance.
     *
     * @return \Illuminate\Filesystem\Filesystem|null
     */
    public function getStorage()
    {
        if ($this->storage === null) {
            $this->initStorage();
        }

        return $this->storage;
    }

    /**
     * Set disk for storage.
     *
     * @param  string  $disk  Disks defined in `config/filesystems.php`.
     * @return $this
     *
     * @throws \Exception
     */
    public function disk($disk)
    {
        try {
            $this->storage = Storage::disk($disk);
        } catch (\Exception $exception) {
            if (! array_key_exists($disk, config('filesystems.disks'))) {
                admin_error(
                    'Config error.',
                    "Disk [$disk] not configured, please add a disk config in `config/filesystems.php`."
                );

                return $this;
            }

            throw $exception;
        }

        return $this;
    }

    /**
     * Get file visit url.
     *
     * @param  string  $path
     * @return string
     */
    public function objectUrl($path)
    {
        if (URL::isValidUrl($path)) {
            return $path;
        }

        return $this->getStorage()->url($path);
    }

    /**
     * @param $permission
     * @return $this
     */
    public function storagePermission($permission)
    {
        $this->storagePermission = $permission;

        return $this;
    }
}

