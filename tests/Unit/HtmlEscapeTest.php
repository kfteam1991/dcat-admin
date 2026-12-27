<?php

namespace Dcat\Admin\Tests\Unit;

use Dcat\Admin\Grid;
use Dcat\Admin\Grid\Column;
use Dcat\Admin\Grid\Displayers;
use Dcat\Admin\Show\Field;
use Dcat\Admin\Support\Helper;
use Illuminate\Support\Fluent;
use Illuminate\Support\HtmlString;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 数据库中的值输出到详情页、列表展示组件时必须转义，链接只允许安全协议.
 */
class HtmlEscapeTest extends TestCase
{
    const PAYLOAD = "x'><img src=x onerror=alert(1)>";

    public function testEscapeHtml()
    {
        $this->assertSame('&lt;b&gt;&#039;&quot;', Helper::escapeHtml('<b>\'"'));
        // 已有实体不重复转义
        $this->assertSame('&amp;lt;', Helper::escapeHtml('&amp;lt;'));
        $this->assertSame('<b>trusted</b>', Helper::escapeHtml(new HtmlString('<b>trusted</b>')));
        $this->assertSame('', Helper::escapeHtml(null));
        $this->assertSame('', Helper::escapeHtml(['a']));
        $this->assertSame('12', Helper::escapeHtml(12));
    }

    public static function urlProvider(): array
    {
        return [
            ['https://example.com/a?b=1', 'https://example.com/a?b=1'],
            ['/admin/users', '/admin/users'],
            ['//cdn.example.com/a.png', '//cdn.example.com/a.png'],
            ['mailto:a@example.com', 'mailto:a@example.com'],
            ['javascript:alert(1)', '#'],
            ['  JaVaScRiPt:alert(1)', '#'],
            ["java\tscript:alert(1)", '#'],
            ['jav&#x61;script:alert(1)', '#'],
            ['data:text/html;base64,PHNjcmlwdD4=', '#'],
            ['vbscript:msgbox(1)', '#'],
            ['', ''],
        ];
    }

    #[DataProvider('urlProvider')]
    public function testSafeUrl($url, $expected)
    {
        $this->assertSame($expected, Helper::safeUrl($url));
    }

    /**
     * @param  string  $class
     * @param  mixed  $value
     * @param  mixed  $original
     * @return Displayers\AbstractDisplayer
     */
    protected function displayer(string $class, $value, $original = null)
    {
        $column = $this->createStub(Column::class);
        $column->method('getOriginal')->willReturn($original ?? $value);
        $column->method('getName')->willReturn('name');

        return new $class($value, $this->createStub(Grid::class), $column, ['id' => 1, 'name' => $value]);
    }

    public function testLinkDisplayerEscapesTextAndBlocksJavascript()
    {
        $html = $this->displayer(Displayers\Link::class, self::PAYLOAD)->display();
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('&lt;img', $html);
        $this->assertStringNotContainsString("x'>", $html);

        $html = $this->displayer(Displayers\Link::class, 'javascript:alert(1)')->display();
        $this->assertStringContainsString("href='#'", $html);

        $html = $this->displayer(Displayers\Link::class, 'https://example.com')->display();
        $this->assertStringContainsString("href='https://example.com'", $html);
    }

    public function testTextDisplayersEscapeValue()
    {
        foreach ([
            $this->displayer(Displayers\Button::class, self::PAYLOAD)->display(),
            $this->displayer(Displayers\Label::class, self::PAYLOAD)->display(),
            $this->displayer(Displayers\Label::class, [self::PAYLOAD, 'ok'])->display(),
            $this->displayer(Displayers\Badge::class, self::PAYLOAD)->display(),
        ] as $html) {
            $this->assertStringNotContainsString('<img', $html);
            $this->assertStringContainsString('&lt;img', $html);
        }

        // 开发者显式标记为可信的 HTML 保留
        $html = $this->displayer(Displayers\Button::class, new HtmlString('<i class="fa"></i>'))->display();
        $this->assertStringContainsString('<i class="fa"></i>', $html);
    }

    public function testProgressBarOnlyAcceptsNumbers()
    {
        $html = $this->displayer(Displayers\ProgressBar::class, '50" onmouseover="alert(1)')->display();
        $this->assertStringNotContainsString('onmouseover', $html);
        $this->assertStringContainsString('width:0%', $html);

        $html = $this->displayer(Displayers\ProgressBar::class, '42')->display();
        $this->assertStringContainsString('width:42%', $html);
    }

    public function testImageAndDownloadableDisplayers()
    {
        $html = $this->displayer(Displayers\Image::class, "a.png' onerror='alert(1)")->display();
        $this->assertStringNotContainsString("' onerror='", $html);

        $html = $this->displayer(Displayers\Image::class, 'data:image/png;base64,AAAA')->display();
        $this->assertStringContainsString("src='data:image/png;base64,AAAA'", $html);

        $html = $this->displayer(Displayers\Downloadable::class, "files/<script>x</script>.txt")->display();
        $this->assertStringNotContainsString('<script>', $html);
    }

    /**
     * 执行 Show\Field 上注册的最后一个 as() 回调.
     */
    protected function showValue(Field $field, $value)
    {
        $showAs = (function () {
            return $this->showAs;
        })->call($field);

        [$callable, $params] = $showAs->last();

        return $callable->call(new Fluent(), $value, ...$params);
    }

    public function testShowFieldLinkEscapes()
    {
        $html = $this->showValue((new Field('url'))->link(), 'javascript:alert(1)');
        $this->assertStringContainsString("href='#'", $html);

        $html = $this->showValue((new Field('url'))->link(), self::PAYLOAD);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString("x'>", $html);

        $html = $this->showValue((new Field('url'))->link(), 'https://example.com/?a=1&b=2');
        $this->assertStringContainsString("href='https://example.com/?a=1&amp;b=2'", $html);
    }

    public function testShowFieldImageEscapes()
    {
        $html = $this->showValue((new Field('avatar'))->image(), "a.png' onerror='alert(1)");
        $this->assertStringNotContainsString("' onerror='", $html);
        $this->assertStringContainsString('&#039;', $html);

        $html = $this->showValue((new Field('avatar'))->image('', '100px;background:url(x)'), 'a.png');
        $this->assertStringContainsString('max-width:100px', $html);
        $this->assertStringNotContainsString('background:url', $html);
    }

    public function testShowFieldFileEscapes()
    {
        // Windows 文件名不能含 < >，用单引号和 & 验证文件名与链接都被转义
        $path = $this->putDiskFile("files/a' onclick='x&y.txt");

        $html = $this->showValue((new Field('file'))->file(), $path);
        $this->assertStringNotContainsString("' onclick='", $html);
        $this->assertStringContainsString('a&#039; onclick=&#039;x&amp;y.txt', $html);

        $html = $this->showValue((new Field('file'))->file(), 'javascript:alert(1)//a.txt');
        $this->assertStringNotContainsString('href="javascript:', $html);
    }
}
