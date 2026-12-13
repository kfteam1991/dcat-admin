<?php

namespace Dcat\Admin\Support;

use Dcat\Admin\Exception\UploadException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Process\Process;

/**
 * 统一的图片压缩与 WebP 转换服务（优先使用 PHP 原生 GD，无需 php_imagick 即可运行）.
 */
class ImageCompressor
{
    /**
     * 默认配置.
     *
     * @var array
     */
    protected $defaultConfig = [
        'enable'            => true,
        'convert_to_webp'   => true,
        'quality'           => 80,
        'max_width'         => 2560,
        'max_height'        => 2560,
        'max_pixels'        => 25000000,
        'max_pixels_action' => 'skip',
        'max_file_size'     => 20971520,
        'drivers'           => ['gd', 'imagick'],
        'gif_strategy'      => 'skip_animated',
        'webp_strategy'     => 'skip',
        'keep_smaller_only' => true,
        'strip_metadata'    => true,
        'delete_original'   => true,
        'cwebp_binary'      => 'cwebp',
        'gif2webp_binary'   => 'gif2webp',
        'binary_timeout'    => 15,
        // 动图防护：最大帧数与"帧数 × 宽 × 高"总像素上限
        'max_frames'           => 300,
        'max_animation_pixels' => 100000000,
        // Imagick 资源上限（字节 / 秒），防止超大或恶意图片耗尽内存与磁盘
        'imagick_memory_limit' => 268435456,
        'imagick_disk_limit'   => 1073741824,
        'imagick_time_limit'   => 60,
    ];

    /**
     * 外部注入配置.
     *
     * @var array
     */
    protected $config = [];

    public function __construct(array $config = [])
    {
        $this->config = $config;
    }

    /**
     * 压缩或转换上传的图片（仅读取源临时文件，写入独立临时产物；调用方须在 finally 中调用 $result->cleanup()）.
     *
     * @param  UploadedFile|string  $source
     * @param  array  $options
     * @return ImageCompressResult
     *
     * @throws UploadException
     */
    public function compress($source, array $options = []): ImageCompressResult
    {
        $sourcePath = $source instanceof \SplFileInfo ? (string) $source->getRealPath() : (string) $source;
        $clientExt = $source instanceof UploadedFile
            ? strtolower((string) $source->getClientOriginalExtension())
            : strtolower((string) pathinfo($sourcePath, PATHINFO_EXTENSION));
        $originalSize = is_file($sourcePath) ? (int) @filesize($sourcePath) : 0;
        $originalMime = $this->detectMimeType($sourcePath, $source);

        $config = $this->resolveConfig($options);

        // 未启用或文件不存在，直接原样返回
        if (empty($config['enable']) || $sourcePath === '' || ! is_file($sourcePath)) {
            return $this->skippedResult($sourcePath, $clientExt, $originalMime, $originalSize);
        }

        // 文件体积超过同步压缩阈值，跳过防止超时/内存尖峰
        $maxFileSize = (int) ($config['max_file_size'] ?? 0);
        if ($maxFileSize > 0 && $originalSize > $maxFileSize) {
            return $this->skippedResult($sourcePath, $clientExt, $originalMime, $originalSize);
        }

        // 读取图片头信息，不信赖客户端后缀
        $imageInfo = @getimagesize($sourcePath);
        if (! is_array($imageInfo) || empty($imageInfo[0]) || empty($imageInfo[1]) || empty($imageInfo[2])) {
            return $this->skippedResult($sourcePath, $clientExt, $originalMime, $originalSize);
        }

        $width = (int) $imageInfo[0];
        $height = (int) $imageInfo[1];
        $imageType = (int) $imageInfo[2];
        $mimeType = ! empty($imageInfo['mime']) ? (string) $imageInfo['mime'] : $originalMime;
        $normalizedExt = $this->normalizeExtension($clientExt, $imageType);

        // 仅处理受支持的位图类型（排除 SVG/ICO 等）
        if (! in_array($imageType, $this->supportedImageTypes(), true)) {
            return $this->skippedResult($sourcePath, $normalizedExt, $mimeType, $originalSize);
        }

        // Decompression Bomb（像素炸弹）防护
        $maxPixels = (int) ($config['max_pixels'] ?? 0);
        if ($maxPixels > 0 && ($width * $height) > $maxPixels) {
            if (($config['max_pixels_action'] ?? 'skip') === 'reject') {
                throw new UploadException('Image resolution exceeds the maximum allowed limit.');
            }

            return $this->skippedResult($sourcePath, $normalizedExt, $mimeType, $originalSize);
        }

        $maxW = ! empty($config['max_width']) ? (int) $config['max_width'] : null;
        $maxH = ! empty($config['max_height']) ? (int) $config['max_height'] : null;
        [$targetW, $targetH] = $this->calculateTargetDimensions($width, $height, $maxW, $maxH);
        $needsResize = ($targetW !== $width || $targetH !== $height);

        // 处理 WebP 源图策略
        $isAnimated = false;
        if ($imageType === IMAGETYPE_WEBP) {
            $isAnimated = static::isAnimatedWebp($sourcePath);
            if ($isAnimated) {
                return $this->skippedResult($sourcePath, 'webp', 'image/webp', $originalSize);
            }

            if (($config['webp_strategy'] ?? 'skip') === 'skip' && ! $needsResize) {
                return $this->skippedResult($sourcePath, 'webp', 'image/webp', $originalSize);
            }
        }

        // 处理 GIF 源图策略
        if ($imageType === IMAGETYPE_GIF) {
            $gifStrategy = (string) ($config['gif_strategy'] ?? 'skip_animated');
            if ($gifStrategy === 'skip_all') {
                return $this->skippedResult($sourcePath, 'gif', 'image/gif', $originalSize);
            }

            $maxFrames = max(0, (int) ($config['max_frames'] ?? 0));
            $frames = static::countGifFrames($sourcePath, $maxFrames > 0 ? $maxFrames + 1 : 0);
            $isAnimated = $frames >= 2;

            // 动图展开后占用 = 帧数 × 宽 × 高，仅检查首帧尺寸会被多帧小体积 GIF 绕过
            $maxAnimationPixels = (int) ($config['max_animation_pixels'] ?? 0);
            if ($isAnimated && (
                ($maxFrames > 0 && $frames > $maxFrames)
                || ($maxAnimationPixels > 0 && ((float) $frames * (float) $width * (float) $height) > $maxAnimationPixels)
            )) {
                if (($config['max_pixels_action'] ?? 'skip') === 'reject') {
                    throw new UploadException('Animated image exceeds the maximum allowed frames or pixels.');
                }

                return $this->skippedResult($sourcePath, 'gif', 'image/gif', $originalSize);
            }

            if ($isAnimated && $gifStrategy === 'first_frame') {
                $isAnimated = false;
            }
        }

        // 确定目标输出格式
        $targetFormat = ! empty($config['convert_to_webp'])
            ? 'webp'
            : $this->imageTypeToFormat($imageType);

        if ($targetFormat === null) {
            return $this->skippedResult($sourcePath, $normalizedExt, $mimeType, $originalSize);
        }

        $targetExtension = $targetFormat === 'jpeg' ? 'jpg' : $targetFormat;
        $targetMime = $this->formatToMimeType($targetFormat);

        // 按驱动优先级依次尝试
        $drivers = (array) ($config['drivers'] ?? ['gd', 'imagick']);
        $tempOut = $this->createTemporaryOutputPath($targetExtension);
        if ($tempOut === null) {
            return $this->skippedResult($sourcePath, $normalizedExt, $mimeType, $originalSize);
        }

        $usedDriver = null;
        $transformed = false;
        $success = false;

        try {
            foreach ($drivers as $driver) {
                $driver = strtolower((string) $driver);
                if (! $this->supportsDriver($driver, $targetFormat, $isAnimated)) {
                    continue;
                }

                $driverTransformed = false;
                $ok = false;

                if ($driver === 'gd') {
                    $ok = $this->compressWithGd($sourcePath, $tempOut, $imageType, $targetFormat, $config, $driverTransformed);
                } elseif ($driver === 'imagick') {
                    $ok = $this->compressWithImagick($sourcePath, $tempOut, $imageType, $targetFormat, $isAnimated, $config, $driverTransformed);
                } elseif ($driver === 'cwebp') {
                    $ok = $this->compressWithCwebp($sourcePath, $tempOut, $imageType, $targetFormat, $isAnimated, $config);
                }

                if ($ok && is_file($tempOut) && @filesize($tempOut) > 0) {
                    $usedDriver = $driver;
                    $transformed = $driverTransformed || $needsResize;
                    $success = true;
                    break;
                }

                // 当前驱动失败时清理残余文件，尝试下一个驱动
                if (is_file($tempOut)) {
                    @unlink($tempOut);
                }
            }
        } catch (\Throwable $e) {
            $this->reportThrowable($e);
            $success = false;
        }

        if (! $success || ! is_file($tempOut)) {
            if (is_file($tempOut)) {
                @unlink($tempOut);
            }

            return $this->skippedResult($sourcePath, $normalizedExt, $mimeType, $originalSize);
        }

        $compressedSize = (int) @filesize($tempOut);
        if ($compressedSize <= 0) {
            @unlink($tempOut);

            return $this->skippedResult($sourcePath, $normalizedExt, $mimeType, $originalSize);
        }

        // 防止“越压越大”：未缩放且未发生 EXIF 旋转纠偏时，若产物不小于原图则回退原文件
        // 但源图含 EXIF 等元数据且要求清除时仍使用产物，避免 GPS 等隐私信息原样保留
        $mustStripMetadata = ! empty($config['strip_metadata']) && static::containsMetadata($sourcePath);
        if (! empty($config['keep_smaller_only']) && ! $transformed && ! $mustStripMetadata && $originalSize > 0 && $compressedSize >= $originalSize) {
            @unlink($tempOut);

            return $this->skippedResult($sourcePath, $normalizedExt, $mimeType, $originalSize);
        }

        return new ImageCompressResult(
            $tempOut,
            $targetExtension,
            $targetMime,
            true,
            false,
            $usedDriver,
            $originalSize,
            $compressedSize,
            true
        );
    }

    /**
     * 直接将本地输入文件转换为 WebP 并写入指定 $outputFile（供 Helper::convertToWebP 兼容调用）.
     *
     * @param  string  $inputFile
     * @param  string  $outputFile
     * @param  array  $options
     * @return bool
     */
    public function convertFileToWebp(string $inputFile, string $outputFile, array $options = []): bool
    {
        if ($inputFile === '' || $outputFile === '' || ! is_file($inputFile)) {
            return false;
        }

        $result = $this->compress($inputFile, array_merge([
            'enable'            => true,
            'convert_to_webp'   => true,
            'webp_strategy'     => 'recompress',
            'keep_smaller_only' => false,
        ], $options));

        try {
            if (! $result->isConverted() || $result->getExtension() !== 'webp') {
                return false;
            }

            $outputDir = dirname($outputFile);
            if (! is_dir($outputDir) && ! @mkdir($outputDir, 0755, true) && ! is_dir($outputDir)) {
                return false;
            }

            // 先复制到同目录临时文件再原子 rename，防止 $inputFile === $outputFile 时原地截断损坏
            $staging = $outputDir.DIRECTORY_SEPARATOR.'.'.uniqid('dcat_webp_', true).'.tmp';
            if (! @copy($result->getPath(), $staging) || ! is_file($staging) || (int) @filesize($staging) <= 0) {
                if (is_file($staging)) {
                    @unlink($staging);
                }

                return false;
            }

            if (! @rename($staging, $outputFile)) {
                // Windows 跨卷或目标已存在时回退覆盖写入
                $copied = @copy($staging, $outputFile);
                @unlink($staging);

                return $copied && is_file($outputFile) && (int) @filesize($outputFile) > 0;
            }

            return true;
        } catch (\Throwable $e) {
            $this->reportThrowable($e);

            return false;
        } finally {
            $result->cleanup();
        }
    }

    /**
     * 流式检测是否为多帧动态 GIF（常数内存占用，避免整文件读入内存）.
     *
     * @param  string  $path
     * @return bool
     */
    public static function isAnimatedGif(string $path): bool
    {
        return static::countGifFrames($path, 2) >= 2;
    }

    /**
     * 按 GIF 块结构流式统计帧数（图像描述符数量），不依赖可省略的图形控制扩展块.
     *
     * @param  string  $path
     * @param  int  $limit  达到该数量即停止统计，0 表示不限制
     * @return int
     */
    public static function countGifFrames(string $path, int $limit = 0): int
    {
        if (! is_file($path) || ! is_readable($path)) {
            return 0;
        }

        $fp = @fopen($path, 'rb');
        if (! $fp) {
            return 0;
        }

        $frames = 0;

        try {
            $header = fread($fp, 13);
            if (! is_string($header) || strlen($header) < 13 || ! in_array(substr($header, 0, 6), ['GIF87a', 'GIF89a'], true)) {
                return 0;
            }

            // 跳过全局颜色表
            $flags = ord($header[10]);
            if ($flags & 0x80) {
                fseek($fp, 3 * (2 << ($flags & 0x07)), SEEK_CUR);
            }

            while (! feof($fp)) {
                $introducer = fread($fp, 1);
                if ($introducer === false || $introducer === '' || $introducer === "\x3B") {
                    break;
                }

                if ($introducer === "\x21") {
                    // 扩展块：标签 + 数据子块
                    if (fread($fp, 1) === false || ! static::skipGifSubBlocks($fp)) {
                        break;
                    }

                    continue;
                }

                if ($introducer !== "\x2C") {
                    break; // 结构异常
                }

                $frames++;
                if ($limit > 0 && $frames >= $limit) {
                    break;
                }

                $descriptor = fread($fp, 9);
                if (! is_string($descriptor) || strlen($descriptor) < 9) {
                    break;
                }

                // 跳过局部颜色表与 LZW 最小码长
                $localFlags = ord($descriptor[8]);
                if ($localFlags & 0x80) {
                    fseek($fp, 3 * (2 << ($localFlags & 0x07)), SEEK_CUR);
                }
                fseek($fp, 1, SEEK_CUR);

                if (! static::skipGifSubBlocks($fp)) {
                    break;
                }
            }
        } finally {
            fclose($fp);
        }

        return $frames;
    }

    /**
     * 跳过 GIF 数据子块序列（以长度 0 的块结束）.
     *
     * @param  resource  $fp
     * @return bool
     */
    protected static function skipGifSubBlocks($fp): bool
    {
        while (true) {
            $size = fread($fp, 1);
            if ($size === false || $size === '') {
                return false;
            }

            $size = ord($size);
            if ($size === 0) {
                return true;
            }

            if (fseek($fp, $size, SEEK_CUR) !== 0) {
                return false;
            }
        }
    }

    /**
     * 粗略判断图片是否包含 EXIF / XMP 等元数据（只读取文件头部）.
     *
     * @param  string  $path
     * @return bool
     */
    public static function containsMetadata(string $path): bool
    {
        if (! is_file($path) || ! is_readable($path)) {
            return false;
        }

        $head = @file_get_contents($path, false, null, 0, 262144);
        if (! is_string($head) || $head === '') {
            return false;
        }

        return strpos($head, "Exif\x00\x00") !== false   // JPEG APP1 EXIF
            || strpos($head, 'http://ns.adobe.com/xap/1.0/') !== false // XMP
            || strpos($head, 'eXIf') !== false            // PNG EXIF chunk
            || (substr($head, 0, 4) === 'RIFF' && (strpos($head, 'EXIF') !== false || strpos($head, 'XMP ') !== false));
    }

    /**
     * 检测是否为动态 WebP（解析 RIFF/VP8X flags bit 0x02 或 ANIM chunk）.
     *
     * @param  string  $path
     * @return bool
     */
    public static function isAnimatedWebp(string $path): bool
    {
        if (! is_file($path) || ! is_readable($path)) {
            return false;
        }

        $fp = @fopen($path, 'rb');
        if (! $fp) {
            return false;
        }

        try {
            $header = fread($fp, 64);
        } finally {
            fclose($fp);
        }

        if (! is_string($header) || strlen($header) < 21) {
            return false;
        }

        if (substr($header, 0, 4) !== 'RIFF' || substr($header, 8, 4) !== 'WEBP') {
            return false;
        }

        // VP8X 扩展头：第 20 字节的 bit 1 (0x02) 表示 Animation 标志
        if (substr($header, 12, 4) === 'VP8X') {
            $flags = ord($header[20]);

            return ($flags & 0x02) === 0x02;
        }

        return strpos($header, 'ANIM') !== false;
    }

    /**
     * 检测指定驱动在当前运行环境是否支持目标格式与动图能力.
     *
     * @param  string  $driver
     * @param  string  $targetFormat
     * @param  bool  $isAnimated
     * @return bool
     */
    public function supportsDriver(string $driver, string $targetFormat, bool $isAnimated = false): bool
    {
        $driver = strtolower($driver);
        $targetFormat = strtolower($targetFormat);

        if ($driver === 'gd') {
            // PHP GD 不支持保留多帧动画
            if ($isAnimated || ! extension_loaded('gd')) {
                return false;
            }

            if ($targetFormat === 'webp') {
                return function_exists('imagewebp') && (imagetypes() & IMG_WEBP);
            }

            if ($targetFormat === 'jpeg') {
                return function_exists('imagejpeg') && (imagetypes() & IMG_JPG);
            }

            if ($targetFormat === 'png') {
                return function_exists('imagepng') && (imagetypes() & IMG_PNG);
            }

            if ($targetFormat === 'gif') {
                return function_exists('imagegif') && (imagetypes() & IMG_GIF);
            }

            if ($targetFormat === 'bmp') {
                return function_exists('imagebmp');
            }

            return false;
        }

        if ($driver === 'imagick') {
            if (! class_exists(\Imagick::class)) {
                return false;
            }

            if ($targetFormat === 'webp') {
                try {
                    return ! empty(\Imagick::queryFormats('WEBP'));
                } catch (\Throwable $e) {
                    return false;
                }
            }

            return true;
        }

        if ($driver === 'cwebp') {
            if ($targetFormat !== 'webp' || ! function_exists('proc_open') || ! class_exists(Process::class)) {
                return false;
            }

            return true;
        }

        return false;
    }

    /**
     * 合并最终生效配置.
     *
     * @param  array  $options
     * @return array
     */
    protected function resolveConfig(array $options = []): array
    {
        $global = [];
        if (function_exists('app') && app()->bound('config')) {
            $global = (array) app('config')->get('admin.upload.image_compress', []);
        }

        return array_merge($this->defaultConfig, $global, $this->config, $options);
    }

    /**
     * 使用 PHP 原生 GD 压缩与转换图片（无 php_imagick 依赖）.
     *
     * @param  string  $source
     * @param  string  $target
     * @param  int  $imageType
     * @param  string  $targetFormat
     * @param  array  $config
     * @param  bool  $transformed
     * @return bool
     */
    protected function compressWithGd(
        string $source,
        string $target,
        int $imageType,
        string $targetFormat,
        array $config,
        bool &$transformed
    ): bool {
        $info = @getimagesize($source);
        if (! is_array($info) || empty($info[0]) || empty($info[1])) {
            return false;
        }

        // 预估解码内存，防止大图触发 PHP Fatal OOM
        if (! $this->hasEnoughMemoryForGd((int) $info[0], (int) $info[1])) {
            return false;
        }

        $img = $this->createGdImage($source, $imageType);
        if (! $img) {
            return false;
        }

        $dst = null;

        try {
            // 1. JPEG EXIF 方向自动纠偏
            if ($imageType === IMAGETYPE_JPEG) {
                $oriented = $this->autoOrientGdImage($img, $source, $transformed);
                if ($oriented && $oriented !== $img) {
                    $this->destroyGdImage($img);
                    $img = $oriented;
                }
            }

            // 2. 调色板图像（如 PNG-8、GIF）必须转真彩色并保留 Alpha，否则 imagewebp 会报错
            if (function_exists('imageistruecolor') && ! imageistruecolor($img)) {
                if (function_exists('imagepalettetotruecolor')) {
                    imagepalettetotruecolor($img);
                }
            }
            imagealphablending($img, false);
            imagesavealpha($img, true);

            // 3. 按最大宽高进行等比缩放（仅缩小不放大）
            $srcW = imagesx($img);
            $srcH = imagesy($img);
            $maxW = ! empty($config['max_width']) ? (int) $config['max_width'] : null;
            $maxH = ! empty($config['max_height']) ? (int) $config['max_height'] : null;
            [$dstW, $dstH] = $this->calculateTargetDimensions($srcW, $srcH, $maxW, $maxH);

            if ($dstW !== $srcW || $dstH !== $srcH) {
                $dst = imagecreatetruecolor($dstW, $dstH);
                if (! $dst) {
                    return false;
                }

                // 填充透明背景以完整保留 PNG/GIF/WebP 的 Alpha 通道
                imagealphablending($dst, false);
                imagesavealpha($dst, true);
                $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
                imagefilledrectangle($dst, 0, 0, $dstW, $dstH, $transparent);

                if (! imagecopyresampled($dst, $img, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH)) {
                    return false;
                }

                $this->destroyGdImage($img);
                $img = $dst;
                $dst = null;
                $transformed = true;
            }

            // 4. 编码输出到临时文件
            $quality = max(1, min(100, (int) ($config['quality'] ?? 80)));

            if ($targetFormat === 'webp') {
                return @imagewebp($img, $target, $quality);
            }

            if ($targetFormat === 'jpeg') {
                @imageinterlace($img, true);

                return @imagejpeg($img, $target, $quality);
            }

            if ($targetFormat === 'png') {
                // 将 1-100 质量映射为 zlib 压缩等级 0-9（质量越高压缩率越低）
                $level = (int) round((100 - $quality) * 9 / 100);
                $level = max(0, min(9, $level));

                return @imagepng($img, $target, $level);
            }

            if ($targetFormat === 'gif') {
                return @imagegif($img, $target);
            }

            if ($targetFormat === 'bmp' && function_exists('imagebmp')) {
                return @imagebmp($img, $target, true);
            }

            return false;
        } finally {
            $this->destroyGdImage($img);
            $this->destroyGdImage($dst);
        }
    }

    /**
     * 使用 Imagick 压缩与转换图片（可选驱动，支持动态 GIF 转动态 WebP）.
     *
     * @param  string  $source
     * @param  string  $target
     * @param  int  $imageType
     * @param  string  $targetFormat
     * @param  bool  $isAnimated
     * @param  array  $config
     * @param  bool  $transformed
     * @return bool
     */
    protected function compressWithImagick(
        string $source,
        string $target,
        int $imageType,
        string $targetFormat,
        bool $isAnimated,
        array $config,
        bool &$transformed
    ): bool {
        $imagick = null;
        $coalesced = null;
        $deconstructed = null;
        $restoreLimits = $this->applyImagickResourceLimits($config);

        try {
            $imagick = new \Imagick($source);
            $quality = max(1, min(100, (int) ($config['quality'] ?? 80)));
            $maxW = ! empty($config['max_width']) ? (int) $config['max_width'] : null;
            $maxH = ! empty($config['max_height']) ? (int) $config['max_height'] : null;
            $strip = ! empty($config['strip_metadata']);
            $formatUpper = strtoupper($targetFormat);

            if ($isAnimated && $imageType === IMAGETYPE_GIF) {
                $coalesced = $imagick->coalesceImages();
                foreach ($coalesced as $frame) {
                    $srcW = $frame->getImageWidth();
                    $srcH = $frame->getImageHeight();
                    [$dstW, $dstH] = $this->calculateTargetDimensions($srcW, $srcH, $maxW, $maxH);
                    if ($dstW !== $srcW || $dstH !== $srcH) {
                        $frame->thumbnailImage($dstW, $dstH, true);
                        $transformed = true;
                    }
                    if ($strip) {
                        $frame->stripImage();
                    }
                    $frame->setImageFormat($formatUpper);
                    $frame->setImageCompressionQuality($quality);
                    if ($targetFormat === 'webp') {
                        $frame->setOption('webp:lossless', 'false');
                    }
                    $frame->setImageDelay($frame->getImageDelay());
                }

                $deconstructed = $coalesced->deconstructImages();

                return (bool) $deconstructed->writeImages($target, true);
            }

            // 静态图处理：先 EXIF 纠偏，再缩放，最后清除元数据
            if (method_exists($imagick, 'autoOrient')) {
                $beforeOrient = $imagick->getImageOrientation();
                $imagick->autoOrient();
                if ($beforeOrient > 1) {
                    $transformed = true;
                }
            }

            $srcW = $imagick->getImageWidth();
            $srcH = $imagick->getImageHeight();
            [$dstW, $dstH] = $this->calculateTargetDimensions($srcW, $srcH, $maxW, $maxH);
            if ($dstW !== $srcW || $dstH !== $srcH) {
                $imagick->thumbnailImage($dstW, $dstH, true);
                $transformed = true;
            }

            if ($strip) {
                $imagick->stripImage();
            }

            $imagick->setImageFormat($formatUpper);
            $imagick->setImageCompressionQuality($quality);
            if ($targetFormat === 'webp') {
                $imagick->setOption('webp:lossless', 'false');
            }

            return (bool) $imagick->writeImage($target);
        } finally {
            foreach ([$deconstructed, $coalesced, $imagick] as $instance) {
                if ($instance instanceof \Imagick) {
                    try {
                        $instance->clear();
                        $instance->destroy();
                    } catch (\Throwable $e) {
                        // 忽略清理阶段的异常
                    }
                }
            }

            $restoreLimits();
        }
    }

    /**
     * 设置 Imagick 资源上限（像素面积、内存、映射、磁盘、时间），返回恢复原值的回调.
     *
     * Imagick 的资源限制是进程级的，处理完成后需要恢复，避免影响同一进程中的其他代码.
     *
     * @param  array  $config
     * @return \Closure
     */
    protected function applyImagickResourceLimits(array $config): \Closure
    {
        $limits = [];
        $maxPixels = (int) ($config['max_pixels'] ?? 0);
        $memory = (int) ($config['imagick_memory_limit'] ?? 0);
        $disk = (int) ($config['imagick_disk_limit'] ?? 0);
        $time = (int) ($config['imagick_time_limit'] ?? 0);

        $wanted = [
            'RESOURCELIMIT_AREA'   => $maxPixels > 0 ? $maxPixels * 8 : 0,
            'RESOURCELIMIT_MEMORY' => $memory,
            'RESOURCELIMIT_MAP'    => $memory > 0 ? $memory * 2 : 0,
            'RESOURCELIMIT_DISK'   => $disk,
            'RESOURCELIMIT_TIME'   => $time,
        ];

        foreach ($wanted as $name => $value) {
            $constant = '\Imagick::'.$name;
            if ($value <= 0 || ! defined($constant)) {
                continue;
            }

            $type = constant($constant);

            try {
                $limits[$type] = \Imagick::getResourceLimit($type);
                \Imagick::setResourceLimit($type, $value);
            } catch (\Throwable $e) {
                unset($limits[$type]);
            }
        }

        return function () use ($limits) {
            foreach ($limits as $type => $previous) {
                try {
                    \Imagick::setResourceLimit($type, $previous);
                } catch (\Throwable $e) {
                    // 忽略恢复失败
                }
            }
        };
    }

    /**
     * 使用系统命令行 cwebp / gif2webp 转换图片（可选驱动，严格数组传参防命令注入）.
     *
     * @param  string  $source
     * @param  string  $target
     * @param  int  $imageType
     * @param  string  $targetFormat
     * @param  bool  $isAnimated
     * @param  array  $config
     * @return bool
     */
    protected function compressWithCwebp(
        string $source,
        string $target,
        int $imageType,
        string $targetFormat,
        bool $isAnimated,
        array $config
    ): bool {
        if ($targetFormat !== 'webp') {
            return false;
        }

        $binaryKey = ($isAnimated && $imageType === IMAGETYPE_GIF) ? 'gif2webp_binary' : 'cwebp_binary';
        $binary = trim((string) ($config[$binaryKey] ?? ''));
        if ($binary === '' || preg_match('/[\x00-\x1F\x7F]/', $binary)) {
            return false;
        }

        $quality = max(1, min(100, (int) ($config['quality'] ?? 80)));
        $timeout = max(1, (int) ($config['binary_timeout'] ?? 15));

        if ($isAnimated && $imageType === IMAGETYPE_GIF) {
            $command = [$binary, '-mixed', '-q', (string) $quality, $source, '-o', $target];
        } else {
            $command = [$binary, '-q', (string) $quality];
            if (! empty($config['strip_metadata'])) {
                $command[] = '-metadata';
                $command[] = 'none';
            }

            $info = @getimagesize($source);
            if (is_array($info) && ! empty($info[0]) && ! empty($info[1])) {
                $maxW = ! empty($config['max_width']) ? (int) $config['max_width'] : null;
                $maxH = ! empty($config['max_height']) ? (int) $config['max_height'] : null;
                [$dstW, $dstH] = $this->calculateTargetDimensions((int) $info[0], (int) $info[1], $maxW, $maxH);
                if ($dstW !== (int) $info[0] || $dstH !== (int) $info[1]) {
                    $command[] = '-resize';
                    $command[] = (string) $dstW;
                    $command[] = (string) $dstH;
                }
            }

            $command[] = $source;
            $command[] = '-o';
            $command[] = $target;
        }

        $process = new Process($command);
        $process->setTimeout($timeout);
        $process->run();

        return $process->isSuccessful();
    }

    /**
     * 按源图类型创建 GD 图像资源/对象.
     *
     * @param  string  $source
     * @param  int  $imageType
     * @return resource|\GdImage|false
     */
    protected function createGdImage(string $source, int $imageType)
    {
        if ($imageType === IMAGETYPE_JPEG && function_exists('imagecreatefromjpeg')) {
            return @imagecreatefromjpeg($source);
        }

        if ($imageType === IMAGETYPE_PNG && function_exists('imagecreatefrompng')) {
            return @imagecreatefrompng($source);
        }

        if ($imageType === IMAGETYPE_GIF && function_exists('imagecreatefromgif')) {
            return @imagecreatefromgif($source);
        }

        if ($imageType === IMAGETYPE_WEBP && function_exists('imagecreatefromwebp')) {
            return @imagecreatefromwebp($source);
        }

        if ($imageType === IMAGETYPE_BMP && function_exists('imagecreatefrombmp')) {
            return @imagecreatefrombmp($source);
        }

        return false;
    }

    /**
     * 根据 JPEG EXIF Orientation 自动旋转/翻转 GD 图像.
     *
     * @param  resource|\GdImage  $img
     * @param  string  $source
     * @param  bool  $transformed
     * @return resource|\GdImage
     */
    protected function autoOrientGdImage($img, string $source, bool &$transformed)
    {
        if (! function_exists('exif_read_data')) {
            return $img;
        }

        $exif = @exif_read_data($source);
        $orientation = is_array($exif) && isset($exif['Orientation']) ? (int) $exif['Orientation'] : 1;

        if ($orientation <= 1 || $orientation > 8) {
            return $img;
        }

        $result = $img;

        switch ($orientation) {
            case 2:
                imageflip($result, IMG_FLIP_HORIZONTAL);
                $transformed = true;
                break;
            case 3:
                $rotated = @imagerotate($result, 180, 0);
                if ($rotated) {
                    $result = $rotated;
                    $transformed = true;
                }
                break;
            case 4:
                imageflip($result, IMG_FLIP_VERTICAL);
                $transformed = true;
                break;
            case 5:
                $rotated = @imagerotate($result, -90, 0);
                if ($rotated) {
                    imageflip($rotated, IMG_FLIP_HORIZONTAL);
                    $result = $rotated;
                    $transformed = true;
                }
                break;
            case 6:
                $rotated = @imagerotate($result, -90, 0);
                if ($rotated) {
                    $result = $rotated;
                    $transformed = true;
                }
                break;
            case 7:
                $rotated = @imagerotate($result, 90, 0);
                if ($rotated) {
                    imageflip($rotated, IMG_FLIP_HORIZONTAL);
                    $result = $rotated;
                    $transformed = true;
                }
                break;
            case 8:
                $rotated = @imagerotate($result, 90, 0);
                if ($rotated) {
                    $result = $rotated;
                    $transformed = true;
                }
                break;
        }

        return $result;
    }

    /**
     * 计算等比缩放后的目标宽高（仅缩小，绝不放大）.
     *
     * @param  int  $srcW
     * @param  int  $srcH
     * @param  int|null  $maxW
     * @param  int|null  $maxH
     * @return array
     */
    protected function calculateTargetDimensions(int $srcW, int $srcH, ?int $maxW, ?int $maxH): array
    {
        if ($srcW <= 0 || $srcH <= 0) {
            return [$srcW, $srcH];
        }

        $ratioW = ($maxW && $srcW > $maxW) ? ($maxW / $srcW) : 1.0;
        $ratioH = ($maxH && $srcH > $maxH) ? ($maxH / $srcH) : 1.0;
        $ratio = min($ratioW, $ratioH);

        if ($ratio >= 1.0) {
            return [$srcW, $srcH];
        }

        return [
            max(1, (int) round($srcW * $ratio)),
            max(1, (int) round($srcH * $ratio)),
        ];
    }

    /**
     * 预估 GD 解码与重采样所需内存，低于安全阈值才允许解码，防 Fatal OOM.
     *
     * @param  int  $width
     * @param  int  $height
     * @return bool
     */
    protected function hasEnoughMemoryForGd(int $width, int $height): bool
    {
        $limit = $this->parseMemoryLimitToBytes(ini_get('memory_limit'));
        if ($limit <= 0) {
            return true;
        }

        // RGBA 4 字节 × 2.2 倍缓冲（考虑缩放时的源+目标双画布）
        $estimated = (float) $width * (float) $height * 4.0 * 2.2;

        return (memory_get_usage(true) + $estimated) <= ($limit * 0.85);
    }

    /**
     * 将 php.ini 的 memory_limit 字符串转换为字节数（-1 返回 -1）.
     *
     * @param  mixed  $limit
     * @return int
     */
    protected function parseMemoryLimitToBytes($limit): int
    {
        $limit = trim((string) $limit);
        if ($limit === '' || $limit === '-1') {
            return -1;
        }

        $unit = strtolower(substr($limit, -1));
        $value = (int) $limit;

        if ($unit === 'g') {
            return $value * 1024 * 1024 * 1024;
        }

        if ($unit === 'm') {
            return $value * 1024 * 1024;
        }

        if ($unit === 'k') {
            return $value * 1024;
        }

        return $value;
    }

    /**
     * 释放 GD 图像资源（兼容 PHP 7.x resource 与 PHP 8.x GdImage）.
     *
     * @param  mixed  $img
     * @return void
     */
    protected function destroyGdImage(&$img): void
    {
        if (is_resource($img)) {
            @imagedestroy($img);
        }

        $img = null;
    }

    /**
     * 生成系统临时目录下的独立输出文件路径.
     *
     * @param  string  $extension
     * @return string|null
     */
    protected function createTemporaryOutputPath(string $extension): ?string
    {
        $tmp = @tempnam(sys_get_temp_dir(), 'dcat_img_');
        if ($tmp === false) {
            return null;
        }

        $target = $tmp.'.'.strtolower(ltrim($extension, '.'));
        if (@rename($tmp, $target)) {
            return $target;
        }

        return $tmp;
    }

    /**
     * 构造跳过处理的结果对象（直接指向原文件，isTemporary = false）.
     *
     * @param  string  $path
     * @param  string  $extension
     * @param  string  $mimeType
     * @param  int  $size
     * @return ImageCompressResult
     */
    protected function skippedResult(string $path, string $extension, string $mimeType, int $size): ImageCompressResult
    {
        return new ImageCompressResult($path, $extension, $mimeType, false, true, null, $size, $size, false);
    }

    /**
     * 允许处理的位图 IMAGETYPE 列表.
     *
     * @return array
     */
    protected function supportedImageTypes(): array
    {
        return [
            IMAGETYPE_JPEG,
            IMAGETYPE_PNG,
            IMAGETYPE_GIF,
            IMAGETYPE_WEBP,
            IMAGETYPE_BMP,
        ];
    }

    /**
     * 将 IMAGETYPE 常量映射为标准格式名.
     *
     * @param  int  $imageType
     * @return string|null
     */
    protected function imageTypeToFormat(int $imageType): ?string
    {
        $map = [
            IMAGETYPE_JPEG => 'jpeg',
            IMAGETYPE_PNG  => 'png',
            IMAGETYPE_GIF  => 'gif',
            IMAGETYPE_WEBP => 'webp',
            IMAGETYPE_BMP  => 'bmp',
        ];

        return $map[$imageType] ?? null;
    }

    /**
     * 规范化扩展名（无客户端后缀时根据真实图像类型推导）.
     *
     * @param  string  $extension
     * @param  int  $imageType
     * @return string
     */
    protected function normalizeExtension(string $extension, int $imageType): string
    {
        $extension = strtolower(ltrim($extension, '.'));
        if ($extension !== '') {
            return $extension;
        }

        $format = $this->imageTypeToFormat($imageType);

        return $format === 'jpeg' ? 'jpg' : (string) $format;
    }

    /**
     * 格式名转 MIME 类型.
     *
     * @param  string  $format
     * @return string
     */
    protected function formatToMimeType(string $format): string
    {
        $map = [
            'webp' => 'image/webp',
            'jpeg' => 'image/jpeg',
            'jpg'  => 'image/jpeg',
            'png'  => 'image/png',
            'gif'  => 'image/gif',
            'bmp'  => 'image/bmp',
        ];

        return $map[strtolower($format)] ?? 'application/octet-stream';
    }

    /**
     * 探测原始文件 MIME 类型.
     *
     * @param  string  $path
     * @param  mixed  $source
     * @return string
     */
    protected function detectMimeType(string $path, $source): string
    {
        if ($source instanceof UploadedFile) {
            try {
                if ($mime = $source->getMimeType()) {
                    return (string) $mime;
                }
            } catch (\Throwable $e) {
                // 忽略并降级使用 finfo
            }
        }

        if ($path !== '' && is_file($path) && class_exists(\finfo::class)) {
            $mime = @(new \finfo(FILEINFO_MIME_TYPE))->file($path);
            if (is_string($mime) && $mime !== '') {
                return $mime;
            }
        }

        return 'application/octet-stream';
    }

    /**
     * 安全上报异常，避免泄露路径或破坏 JSON 响应.
     *
     * @param  \Throwable  $e
     * @return void
     */
    protected function reportThrowable(\Throwable $e): void
    {
        if (function_exists('report')) {
            try {
                report($e);
            } catch (\Throwable $ignored) {
                // 忽略未初始化 Laravel 容器时的异常上报错误
            }
        }
    }
}
