<?php

declare(strict_types=1);

namespace I18next\Tests;

use PHPUnit\Framework\TestCase;

final class ExamplesTest extends TestCase
{
    public function testSharedLocalesExampleRuns(): void
    {
        $out = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../examples/shared-locales.php') . ' 2>&1', $out, $status);
        $this->assertSame(0, $status, implode("\n", $out));
        $this->assertSame('Welcome back, Ada!', $out[0]);
        $this->assertSame('آپ کی ٹوکری میں 2 چیزیں ہیں (rtl)', end($out));
    }

    /** Runs every ```php block of the README in order, in one process, from the package folder. */
    public function testReadmeExamplesRun(): void
    {
        $readme = (string) file_get_contents(__DIR__ . '/../README.md');
        preg_match_all('/```php\n(.*?)```/s', $readme, $m);
        $this->assertNotEmpty($m[1]);
        $root = dirname(__DIR__);
        $code = "<?php\nrequire " . var_export("$root/vendor/autoload.php", true) . ";\nchdir(" . var_export($root, true) . ");\n";
        foreach ($m[1] as $block) {
            if (str_contains($block, "loadDirectory('public/locales')")) {
                continue; // needs an app's files
            }
            $code .= str_replace('__DIR__', var_export($root, true), $block) . "\n";
        }
        $file = tempnam(sys_get_temp_dir(), 'readme') . '.php';
        file_put_contents($file, $code);
        try {
            $out = [];
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1', $out, $status);
            $this->assertSame(0, $status, implode("\n", $out));
            $text = implode("\n", $out);
            $this->assertStringContainsString('Your cart is empty', $text);
            $this->assertStringContainsString('Hallo Ada', $text);
            $this->assertStringContainsString('zero one two few many other', $text);
        } finally {
            unlink($file);
        }
    }
}
