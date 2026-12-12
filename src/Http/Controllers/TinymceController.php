<?php

namespace Dcat\Admin\Http\Controllers;

use Dcat\Admin\Exception\UploadException;
use Dcat\Admin\Support\Helper;
use Dcat\Admin\Support\ImageCompressor;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\File as HttpFile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class TinymceController
{
    public function upload(Request $request)
    {
        $file = $request->file('file');

        // 只允许真实图片：后缀白名单 + 内容 MIME 检测，杜绝上传 php/html/svg 等可执行文件
        if (! Helper::isSafeImageUpload($file)) {
            return response()->json(['error' => ['message' => 'Invalid image file.']], 422);
        }

        // 服务端文件大小校验，防止绕过前端限制上传超大文件
        $maxSize = (int) config('admin.upload.editor_max_size', 2 * 1024 * 1024);
        if ($maxSize > 0 && $file->getSize() > $maxSize) {
            return response()->json(['error' => ['message' => 'File size exceeds the allowed limit.']], 422);
        }

        try {
            $dir = Helper::sanitizeUploadDirectory($request->input('dir'));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => ['message' => $e->getMessage()]], 422);
        }

        $disk = $this->disk();
        $originalName = $this->generateNewName($file);
        $newName = $originalName;
        $fileToStore = $file;
        $compressResult = null;

        try {
            // 先在本地临时目录完成压缩与格式转换，再统一通过目标 Storage Disk 写入，兼容本地盘与 OSS/S3
            $compressor = app()->bound(ImageCompressor::class)
                ? app(ImageCompressor::class)
                : new ImageCompressor();

            $compressResult = $compressor->compress($file);

            if ($compressResult->isConverted()) {
                $newName = pathinfo($originalName, PATHINFO_FILENAME).'.'.$compressResult->getExtension();
                $fileToStore = new HttpFile($compressResult->getPath());
            }

            $stored = $disk->putFileAs($dir, $fileToStore, $newName);
            if (! $stored) {
                return response()->json(['error' => ['message' => 'Failed to store uploaded image.']], 500);
            }

            // 若显式配置保留原图且发生了格式转换，额外存储一份原文件
            if (! config('admin.upload.image_compress.delete_original', true) && $originalName !== $newName) {
                $disk->putFileAs($dir, $file, $originalName);
            }

            $relativePath = ltrim(($dir !== '' ? $dir.'/' : '').$newName, '/');

            return ['location' => $disk->url($relativePath)];
        } catch (UploadException $e) {
            return response()->json(['error' => ['message' => $e->getMessage()]], 422);
        } finally {
            if ($compressResult) {
                $compressResult->cleanup();
            }
        }
    }

    protected function generateNewName(UploadedFile $file)
    {
        return uniqid(md5($file->getClientOriginalName())).'.'.strtolower($file->getClientOriginalExtension());
    }

    /**
     * @return \Illuminate\Contracts\Filesystem\Filesystem|FilesystemAdapter
     */
    protected function disk()
    {
        return Storage::disk(static::resolveDisk(request()->input('disk')));
    }

    /**
     * 只允许使用 config/filesystems.php 中已定义的磁盘.
     *
     * @param  mixed  $disk
     * @return string
     */
    public static function resolveDisk($disk)
    {
        $default = config('admin.upload.disk');

        if (! is_string($disk) || $disk === '' || ! is_array(config("filesystems.disks.{$disk}"))) {
            return $default;
        }

        $allowed = config('admin.upload.allowed_disks');

        if (is_array($allowed) && ! in_array($disk, $allowed, true) && $disk !== $default) {
            return $default;
        }

        return $disk;
    }
}
