<?php

namespace Dcat\Admin\Support;

use Illuminate\Http\Request;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * WebUploader文件上传处理.
 *
 * @property string $_id
 * @property int $chunk
 * @property int $chunks
 * @property string $upload_column
 * @property UploadedFile $file
 */
class WebUploader
{
    const FILE_NAME = '_file_';

    /**
     * 允许的最大分块数量.
     */
    const MAX_CHUNKS = 10000;

    // 显式声明属性：PHP 8.2+ 已弃用动态属性
    public $_id;

    public $chunk;

    public $chunks;

    public $upload_column;

    public $file;

    public $temporaryDirectory = 'tmp';

    protected $temporaryFilePath;

    protected $completeFile;

    public function __construct(?Request $request = null)
    {
        $request = $this->prepareRequest($request ?: request());

        // _id 会被拼接为临时目录名，chunk 会被拼接进分块文件名，必须严格校验，防止目录穿越
        $id = $request->input('_id');
        $this->_id = (is_string($id) && preg_match('/^[\w\-][\w\-.]{0,190}$/', $id) && strpos($id, '..') === false)
            ? $id
            : null;

        $chunk = $request->input('chunk');
        $chunks = $request->input('chunks');
        $this->chunk = is_numeric($chunk) ? max(0, (int) $chunk) : null;
        $this->chunks = is_numeric($chunks) ? min(max(0, (int) $chunks), static::MAX_CHUNKS) : null;

        $column = $request->input('upload_column');
        $this->upload_column = is_string($column) ? $column : null;
        $this->file = $request->file(static::FILE_NAME);
    }

    protected function prepareRequest($request)
    {
        $relation = $request->get('_relation');
        if (! $relation || ! is_string($relation)) {
            return $request;
        }

        return $request->merge([
            '_relation' => trim($relation, ','),
        ]);
    }

    /**
     * 判断是否是分块上传.
     *
     * @return bool
     */
    public function hasChunkFile()
    {
        return $this->chunks > 1;
    }

    /**
     * 判断是否是文件上传请求.
     *
     * @return bool
     */
    public function isUploading()
    {
        $file = $this->file;

        if (
            ! $file
            || ! $this->upload_column
            || ! $file instanceof UploadedFile
        ) {
            return false;
        }

        return true;
    }

    /**
     * 获取完整的上传文件.
     *
     * @return UploadedFile|void
     */
    public function getUploadedFile()
    {
        $file = $this->file;

        if (! $file || ! $file instanceof UploadedFile) {
            return;
        }

        if (! $this->hasChunkFile()) {
            return $file;
        }

        if ($this->completeFile !== null) {
            return $this->completeFile;
        }

        return $this->completeFile = $this->mergeChunks($file);
    }

    /**
     * 移除临时文件以及文件夹.
     */
    public function deleteTemporaryFile()
    {
        if (! $this->temporaryFilePath) {
            return;
        }
        @unlink($this->temporaryFilePath);

        if (
            ! Finder::create()
                ->in($dir = dirname($this->temporaryFilePath))
                ->files()
                ->count()
        ) {
            @rmdir($dir);
        }
    }

    /**
     * 合并分块文件.
     *
     * @param  UploadedFile  $file
     * @return UploadedFile|false
     */
    protected function mergeChunks(UploadedFile $file)
    {
        if (! $this->_id || $this->chunk === null || $this->chunk >= $this->chunks) {
            return false;
        }

        $tmpDir = $this->getTemporaryPath($this->_id);
        $newFilename = $this->generateChunkFileName($file);

        // 移动当前分块到临时目录.
        $this->moveChunk($file, $tmpDir, $newFilename);

        // 判断所有分块是否上传完毕.
        if (! $this->isComplete($tmpDir, $newFilename)) {
            return false;
        }

        $this->temporaryFilePath = $tmpDir.'/'.$newFilename.'.tmp';

        if (! $this->putTempFileContent($this->temporaryFilePath, $tmpDir, $newFilename)) {
            return false;
        }

        return new UploadedFile(
            $this->temporaryFilePath,
            $file->getClientOriginalName(),
            null,
            null,
            true
        );
    }

    /**
     * 判断所有分块是否上传完毕.
     *
     * @param  string  $tmpDir
     * @param  string  $newFilename
     * @return bool
     */
    protected function isComplete($tmpDir, $newFilename)
    {
        for ($index = 0; $index < $this->chunks; $index++) {
            if (! is_file("{$tmpDir}/{$newFilename}.{$index}.part")) {
                return false;
            }
        }

        return true;
    }

    /**
     * 移动分块文件到临时目录.
     *
     * @param  UploadedFile  $file
     * @param  string  $tmpDir
     * @param  string  $newFilename
     */
    protected function moveChunk(UploadedFile $file, $tmpDir, $newFilename)
    {
        $file->move($tmpDir, "{$newFilename}.{$this->chunk}.part");
    }

    /**
     * 合并所有分块到目标临时文件（先加锁再截断写入，防止并发请求提前截断为 0 字节）.
     *
     * @param  string  $path
     * @param  string  $tmpDir
     * @param  string  $newFilename
     * @return bool
     */
    protected function putTempFileContent($path, $tmpDir, $newFileame)
    {
        $out = @fopen($path, 'c+b');

        if (! $out) {
            return false;
        }

        $merged = false;

        try {
            if (flock($out, LOCK_EX)) {
                // 加锁后再次确认所有分块均存在，避免已被其他并发请求合并并清理后重复截断
                if ($this->isComplete($tmpDir, $newFileame)) {
                    ftruncate($out, 0);
                    rewind($out);

                    $merged = true;
                    for ($index = 0; $index < $this->chunks; $index++) {
                        $partPath = "{$tmpDir}/{$newFileame}.{$index}.part";
                        if (! $in = @fopen($partPath, 'rb')) {
                            $merged = false;
                            break;
                        }

                        while (($buff = fread($in, 4096)) !== false && $buff !== '') {
                            fwrite($out, $buff);
                        }

                        @fclose($in);
                        @unlink($partPath);
                    }
                }

                flock($out, LOCK_UN);
            }
        } finally {
            fclose($out);
        }

        return $merged;
    }

    /**
     * 生成分块文件名称.
     *
     * @param  UploadedFile  $file
     * @return string
     */
    protected function generateChunkFileName(UploadedFile $file)
    {
        return md5($file->getClientOriginalName());
    }

    /**
     * 获取临时文件路径.
     *
     * @param  mixed  $path
     * @return string
     */
    public function getTemporaryPath($path)
    {
        return $this->getTemporaryDirectory().'/'.$path;
    }

    /**
     * 获取临时文件目录.
     *
     * @return string
     */
    public function getTemporaryDirectory()
    {
        $dir = storage_path($this->temporaryDirectory);

        if (! is_dir($dir)) {
            app('files')->makeDirectory($dir, 0755, true);
        }

        return rtrim($dir, '/');
    }
}
