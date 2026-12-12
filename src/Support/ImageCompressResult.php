<?php

namespace Dcat\Admin\Support;

/**
 * 图片压缩与格式转换结果值对象.
 */
class ImageCompressResult
{
    /**
     * 最终文件路径（临时产物路径或原始文件路径）.
     *
     * @var string
     */
    protected $path;

    /**
     * 最终小写扩展名（不含点，例如 webp、jpg、png、gif）.
     *
     * @var string
     */
    protected $extension;

    /**
     * 最终 MIME 类型（例如 image/webp）.
     *
     * @var string
     */
    protected $mimeType;

    /**
     * 是否实际执行了压缩或格式转换.
     *
     * @var bool
     */
    protected $converted;

    /**
     * 是否跳过处理并保留原文件.
     *
     * @var bool
     */
    protected $skipped;

    /**
     * 实际生效的驱动名称（gd、imagick、cwebp 或 null）.
     *
     * @var string|null
     */
    protected $driver;

    /**
     * 原始文件字节大小.
     *
     * @var int
     */
    protected $originalSize;

    /**
     * 最终文件字节大小.
     *
     * @var int
     */
    protected $compressedSize;

    /**
     * 当前路径是否为内部生成的临时文件（仅临时文件允许被 cleanup 清理）.
     *
     * @var bool
     */
    protected $isTemporary;

    /**
     * 是否已执行过清理.
     *
     * @var bool
     */
    protected $cleaned = false;

    public function __construct(
        string $path,
        string $extension,
        string $mimeType,
        bool $converted,
        bool $skipped,
        ?string $driver,
        int $originalSize,
        int $compressedSize,
        bool $isTemporary
    ) {
        $this->path = $path;
        $this->extension = strtolower(ltrim($extension, '.'));
        $this->mimeType = $mimeType;
        $this->converted = $converted;
        $this->skipped = $skipped;
        $this->driver = $driver;
        $this->originalSize = $originalSize;
        $this->compressedSize = $compressedSize;
        $this->isTemporary = $isTemporary;
    }

    public function __destruct()
    {
        $this->cleanup();
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getExtension(): string
    {
        return $this->extension;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }

    public function isConverted(): bool
    {
        return $this->converted;
    }

    public function isSkipped(): bool
    {
        return $this->skipped;
    }

    public function getDriver(): ?string
    {
        return $this->driver;
    }

    public function getOriginalSize(): int
    {
        return $this->originalSize;
    }

    public function getCompressedSize(): int
    {
        return $this->compressedSize;
    }

    public function isTemporary(): bool
    {
        return $this->isTemporary;
    }

    /**
     * 幂等清理内部生成的临时产物（绝不删除原始文件）.
     *
     * @return void
     */
    public function cleanup(): void
    {
        if ($this->cleaned || ! $this->isTemporary) {
            return;
        }

        $this->cleaned = true;

        if ($this->path !== '' && is_file($this->path)) {
            @unlink($this->path);
        }
    }
}
