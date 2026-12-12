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

class EditorMDController
{
    public function upload(Request $request)
    {
        $file = $request->file('editormd-image-file');

        // 只允许真实图片，杜绝上传 php/html/svg 等可执行文件
        if (! Helper::isSafeImageUpload($file)) {
            return ['success' => 0, 'message' => 'Invalid image file.'];
        }

        // 服务端文件大小校验，防止绕过前端限制上传超大文件
        $maxSize = (int) config('admin.upload.editor_max_size', 2 * 1024 * 1024);
        if ($maxSize > 0 && $file->getSize() > $maxSize) {
            return ['success' => 0, 'message' => 'File size exceeds the allowed limit.'];
        }

        try {
            $dir = Helper::sanitizeUploadDirectory($request->input('dir'));
        } catch (\InvalidArgumentException $e) {
            return ['success' => 0, 'message' => $e->getMessage()];
        }

        $disk = $this->disk();
        $originalName = $this->generateNewName($file);
        $newName = $originalName;
        $fileToStore = $file;
        $compressResult = null;

        try {
            // 与 TinymceController 统一走本地临时压缩管道，兼容多磁盘与云存储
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
                return ['success' => 0, 'message' => 'Failed to store uploaded image.'];
            }

            if (! config('admin.upload.image_compress.delete_original', true) && $originalName !== $newName) {
                $disk->putFileAs($dir, $file, $originalName);
            }

            $relativePath = ltrim(($dir !== '' ? $dir.'/' : '').$newName, '/');

            return ['success' => 1, 'url' => $disk->url($relativePath)];
        } catch (UploadException $e) {
            return ['success' => 0, 'message' => $e->getMessage()];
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
        return Storage::disk(TinymceController::resolveDisk(request()->input('disk')));
    }
}
