<?php

namespace Dcat\Admin\Tests\Unit;

use Dcat\Admin\Exception\UploadException;
use Dcat\Admin\Support\ImageCompressor;

class ImageCompressorTest extends TestCase
{
    /**
     * 构造一个最小的多帧 GIF（每帧 1 个像素数据，体积很小但逻辑尺寸可以很大）.
     *
     * @param  int  $frames
     * @param  int  $width
     * @param  int  $height
     * @param  bool  $withControlExtension
     * @return string
     */
    protected function makeGif(int $frames, int $width = 1, int $height = 1, bool $withControlExtension = true)
    {
        $gif = 'GIF89a'.pack('vv', $width, $height)."\x80\x00\x00"; // 全局颜色表 2 色
        $gif .= "\x00\x00\x00\xFF\xFF\xFF";

        for ($i = 0; $i < $frames; $i++) {
            if ($withControlExtension) {
                $gif .= "\x21\xF9\x04\x00\x0A\x00\x00\x00";
            } else {
                // 用注释扩展块代替图形控制扩展，旧的正则检测会漏掉这种帧
                $gif .= "\x21\xFE\x03abc\x00";
            }

            $gif .= "\x2C".pack('vvvv', 0, 0, 1, 1)."\x00";
            $gif .= "\x02\x02\x44\x01\x00"; // LZW: 1 个像素
        }

        $path = $this->root.'/'.uniqid('gif_').'.gif';
        file_put_contents($path, $gif.';');

        return $path;
    }

    protected function requireGd()
    {
        if (! function_exists('imagewebp') || ! function_exists('imagecreatefromjpeg')) {
            $this->markTestSkipped('GD with WebP/JPEG support is required.');
        }
    }

    public function test_counts_gif_frames_by_image_descriptors()
    {
        $this->assertSame(1, ImageCompressor::countGifFrames($this->makeGif(1)));
        $this->assertSame(5, ImageCompressor::countGifFrames($this->makeGif(5)));
        $this->assertSame(5, ImageCompressor::countGifFrames($this->makeGif(5, 1, 1, false)));
        $this->assertSame(3, ImageCompressor::countGifFrames($this->makeGif(10), 3));

        $this->assertTrue(ImageCompressor::isAnimatedGif($this->makeGif(2, 1, 1, false)));
        $this->assertFalse(ImageCompressor::isAnimatedGif($this->makeGif(1)));

        $notGif = $this->root.'/x.gif';
        file_put_contents($notGif, '<?php echo 1;');
        $this->assertSame(0, ImageCompressor::countGifFrames($notGif));
    }

    public function test_truncated_gif_does_not_loop()
    {
        $path = $this->makeGif(3);
        file_put_contents($path, substr(file_get_contents($path), 0, -12));

        $this->assertLessThanOrEqual(3, ImageCompressor::countGifFrames($path));
    }

    public function test_animated_gif_frame_bomb_is_skipped_or_rejected()
    {
        // 首帧尺寸 2000x2000 = 400 万像素，低于 max_pixels，但 400 帧展开后有 16 亿像素
        $path = $this->makeGif(400, 2000, 2000);
        $compressor = new ImageCompressor();

        $result = $compressor->compress($path);
        $this->assertFalse($result->isConverted());
        $this->assertSame($path, $result->getPath());

        $this->expectException(UploadException::class);
        $compressor->compress($path, ['max_pixels_action' => 'reject']);
    }

    public function test_animated_gif_total_pixels_limit()
    {
        $path = $this->makeGif(30, 2000, 2000); // 30 帧 x 400 万 = 1.2 亿像素

        $this->expectException(UploadException::class);
        (new ImageCompressor())->compress($path, ['max_pixels_action' => 'reject']);
    }

    public function test_detects_exif_metadata()
    {
        $jpeg = "\xFF\xD8\xFF\xE1\x00\x10Exif\x00\x00MM\x00\x2A\x00\x00\x00\x08\xFF\xD9";
        $path = $this->root.'/exif.jpg';
        file_put_contents($path, $jpeg);

        $this->assertTrue(ImageCompressor::containsMetadata($path));

        $plain = $this->root.'/plain.jpg';
        file_put_contents($plain, "\xFF\xD8\xFF\xD9");
        $this->assertFalse(ImageCompressor::containsMetadata($plain));
    }

    public function test_metadata_is_stripped_even_when_output_is_not_smaller()
    {
        $this->requireGd();

        // 生成一张很小的 JPEG 并插入 EXIF（含模拟的 GPS 信息）
        $img = imagecreatetruecolor(8, 8);
        ob_start();
        imagejpeg($img, null, 10);
        $jpeg = ob_get_clean();

        $exif = 'Exif'."\x00\x00".'MM'."\x00\x2A\x00\x00\x00\x08".str_repeat('GPS', 10);
        $app1 = "\xFF\xE1".pack('n', strlen($exif) + 2).$exif;
        $path = $this->root.'/gps.jpg';
        file_put_contents($path, substr($jpeg, 0, 2).$app1.substr($jpeg, 2));

        $compressor = new ImageCompressor();

        // quality 100 的 WebP 通常不会比 10 质量的 8x8 JPEG 更小，旧逻辑会回退到带 EXIF 的原图
        $result = $compressor->compress($path, ['quality' => 100, 'drivers' => ['gd']]);
        $this->assertTrue($result->isConverted());
        $this->assertFalse(ImageCompressor::containsMetadata($result->getPath()));
        $result->cleanup();

        // 不要求清除元数据时，保持"只保留更小产物"的行为
        $kept = $compressor->compress($path, ['quality' => 100, 'drivers' => ['gd'], 'strip_metadata' => false]);
        if ($kept->isConverted()) {
            $this->assertLessThan(filesize($path), $kept->getCompressedSize());
        } else {
            $this->assertSame($path, $kept->getPath());
        }
        $kept->cleanup();
    }

    public function test_static_image_is_converted_with_gd()
    {
        $this->requireGd();

        $img = imagecreatetruecolor(3000, 1000);
        for ($i = 0; $i < 3000; $i++) {
            imagesetpixel($img, $i, $i % 1000, 0xFFFFFF);
        }
        $path = $this->root.'/big.jpg';
        imagejpeg($img, $path, 95);

        $result = (new ImageCompressor())->compress($path, ['drivers' => ['gd']]);

        $this->assertTrue($result->isConverted());
        $this->assertSame('webp', $result->getExtension());
        [$w, $h] = getimagesize($result->getPath());
        $this->assertSame([2560, 853], [$w, $h]);

        $tmp = $result->getPath();
        $result->cleanup();
        $this->assertFileDoesNotExist($tmp);
    }

    public function test_imagick_resource_limits_are_restored()
    {
        if (! class_exists(\Imagick::class)) {
            $this->markTestSkipped('Imagick is not installed.');
        }

        $before = \Imagick::getResourceLimit(\Imagick::RESOURCELIMIT_MEMORY);

        $img = imagecreatetruecolor(20, 20);
        $path = $this->root.'/small.png';
        imagepng($img, $path);

        (new ImageCompressor())->compress($path, ['drivers' => ['imagick'], 'keep_smaller_only' => false]);

        $this->assertSame($before, \Imagick::getResourceLimit(\Imagick::RESOURCELIMIT_MEMORY));
    }
}
