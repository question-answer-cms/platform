<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Security;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Security\FileDelivery;
use QuestionAnswer\Core\Security\HtmlSanitizer;
use QuestionAnswer\Core\Security\StoredFile;
use QuestionAnswer\Core\Security\UploadGuard;
use QuestionAnswer\Core\Security\UploadRejected;
use QuestionAnswer\Core\Security\UploadedFile;

#[CoversClass(UploadGuard::class)]
#[CoversClass(UploadRejected::class)]
#[CoversClass(UploadedFile::class)]
#[CoversClass(StoredFile::class)]
#[CoversClass(FileDelivery::class)]
#[CoversClass(HtmlSanitizer::class)]
final class UploadGuardTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/qa-uploads-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0775, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
        }

        @rmdir($this->directory);
    }

    private function guard(int $maxBytes = 1_048_576): UploadGuard
    {
        return new UploadGuard($this->directory . '/files', $maxBytes);
    }

    private function pngBytes(): string
    {
        $image = imagecreatetruecolor(4, 4);
        $colour = imagecolorallocate($image, 10, 20, 30);
        self::assertIsInt($colour);
        imagefill($image, 0, 0, $colour);
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();

        return $bytes;
    }

    private function upload(string $bytes, string $name, string $mime = 'image/png', int $size = -1): UploadedFile
    {
        $path = $this->directory . '/tmp-' . bin2hex(random_bytes(6));
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, $mime, $size >= 0 ? $size : strlen($bytes));
    }

    public function testAPngIsStoredUnderARandomName(): void
    {
        $stored = $this->guard()->accept($this->upload($this->pngBytes(), 'holiday.png'));

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}\.png$/', $stored->id);
        self::assertStringNotContainsString('holiday', $stored->path);
        self::assertFileExists($stored->path);
        self::assertSame('image/png', $stored->mimeType);
        self::assertSame('holiday.png', $stored->originalName);
    }

    public function testTwoUploadsOfTheSameNameGetDifferentNames(): void
    {
        $guard = $this->guard();
        $bytes = $this->pngBytes();

        self::assertNotSame(
            $guard->accept($this->upload($bytes, 'a.png'))->id,
            $guard->accept($this->upload($bytes, 'a.png'))->id
        );
    }

    public function testAPhpFileRenamedJpgIsRefused(): void
    {
        $this->expectException(UploadRejected::class);

        $this->guard()->accept($this->upload('<?php echo "pwned"; ?>', 'avatar.jpg', 'image/jpeg'));
    }

    public function testAPolyglotImageWithAnAppendedScriptIsRefused(): void
    {
        $polyglot = $this->pngBytes() . '<?php system($_GET["c"]); ?>';

        $this->expectException(UploadRejected::class);

        $this->guard()->accept($this->upload($polyglot, 'photo.png'));
    }

    public function testAnOversizedFileIsRefused(): void
    {
        $this->expectException(UploadRejected::class);

        $this->guard(maxBytes: 10)->accept($this->upload($this->pngBytes(), 'big.png'));
    }

    public function testAContentTypeMismatchIsRefused(): void
    {
        $this->expectException(UploadRejected::class);

        $this->guard()->accept($this->upload($this->pngBytes(), 'actually-a-png.jpg', 'image/jpeg'));
    }

    public function testAnUnlistedTypeIsRefused(): void
    {
        $this->expectException(UploadRejected::class);

        $this->guard()->accept($this->upload('#!/bin/sh' . "\n" . 'rm -rf /', 'evil.sh', 'application/x-sh'));
    }

    public function testAnEmptyFileIsRefused(): void
    {
        $this->expectException(UploadRejected::class);

        $this->guard()->accept($this->upload('', 'empty.png', 'image/png', 0));
    }

    public function testAFailedUploadIsRefused(): void
    {
        $this->expectException(UploadRejected::class);

        $file = new UploadedFile(
            temporaryPath: $this->directory . '/missing',
            originalName: 'a.png',
            clientMimeType: 'image/png',
            size: 100,
            error: UPLOAD_ERR_INI_SIZE,
        );

        $this->guard()->accept($file);
    }

    public function testAnImageIsReEncodedSoTrailingDataIsDropped(): void
    {
        $withTrailingJunk = $this->pngBytes() . 'EVIL-TRAILING-MARKER';

        $stored = $this->guard()->accept($this->upload($withTrailingJunk, 'photo.png'));

        self::assertStringNotContainsString(
            'EVIL-TRAILING-MARKER',
            (string) file_get_contents($stored->path),
            'the stored file is the decoded image, not the bytes that were uploaded'
        );
    }

    public function testTheStoredFileIsNotWorldReadable(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX file modes are not meaningful on Windows.');
        }

        $stored = $this->guard()->accept($this->upload($this->pngBytes(), 'photo.png'));

        clearstatcache(true, $stored->path);

        self::assertSame(0640, fileperms($stored->path) & 0777);
    }

    public function testDeliverySetsTheHardeningHeaders(): void
    {
        $stored = $this->guard()->accept($this->upload($this->pngBytes(), 'photo.png'));

        $response = (new FileDelivery())->response($stored);

        self::assertSame(200, $response->status);
        self::assertSame('image/png', $this->header($response, 'Content-Type'));
        self::assertSame('nosniff', $this->header($response, 'X-Content-Type-Options'));
        self::assertStringStartsWith('inline;', $this->header($response, 'Content-Disposition'));
        self::assertStringContainsString('sandbox', $this->header($response, 'Content-Security-Policy'));
    }


    /**
     * Response header values are `string|list<string>`; assertions want one string.
     */
    private function header(\QuestionAnswer\Contracts\Http\Response $response, string $name): string
    {
        $value = $response->headers[$name] ?? '';

        return is_array($value) ? implode(', ', $value) : $value;
    }
    public function testAPdfIsDeliveredAsAnAttachment(): void
    {
        $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
        $stored = $this->guard()->accept($this->upload($pdf, 'report.pdf', 'application/pdf'));

        $response = (new FileDelivery())->response($stored);

        self::assertStringStartsWith('attachment;', $this->header($response, 'Content-Disposition'));
    }

    public function testAHostileFilenameCannotBreakTheHeader(): void
    {
        $stored = new StoredFile('id.png', $this->directory . '/id.png', 'image/png', 3, "a\"b\r\nX-Injected: 1.png");
        file_put_contents($stored->path, 'png');

        $response = (new FileDelivery())->response($stored, forceDownload: true);
        $disposition = $this->header($response, 'Content-Disposition');

        self::assertStringNotContainsString("\r", $disposition);
        self::assertStringNotContainsString("\n", $disposition);
        self::assertStringNotContainsString('X-Injected:', $disposition);
    }

    public function testTheSanitizerKeepsBasicFormatting(): void
    {
        $result = (new HtmlSanitizer())->sanitize('<p>Hello <strong>world</strong></p>');

        self::assertSame('<p>Hello <strong>world</strong></p>', $result->toString());
    }

    public function testTheSanitizerRemovesScriptWithItsContents(): void
    {
        $result = (new HtmlSanitizer())->sanitize('<p>ok</p><script>alert(1)</script>');

        self::assertStringNotContainsString('script', $result->toString());
        self::assertStringNotContainsString('alert', $result->toString());
        self::assertStringContainsString('<p>ok</p>', $result->toString());
    }

    public function testTheSanitizerRemovesEventHandlers(): void
    {
        $result = (new HtmlSanitizer())->sanitize('<img src="https://example.com/a.png" onerror="alert(1)">');

        self::assertStringNotContainsString('onerror', $result->toString());
        self::assertStringContainsString('src="https://example.com/a.png"', $result->toString());
    }

    public function testTheSanitizerRemovesJavascriptUrls(): void
    {
        $result = (new HtmlSanitizer())->sanitize('<a href="javascript:alert(1)">click</a>');

        self::assertStringNotContainsString('javascript', $result->toString());
        self::assertStringContainsString('click', $result->toString());
    }

    public function testTheSanitizerRemovesObfuscatedJavascriptUrls(): void
    {
        $result = (new HtmlSanitizer())->sanitize('<a href="jav&#x09;ascript:alert(1)">click</a>');

        self::assertStringNotContainsString('script:', strtolower($result->toString()));
    }

    public function testTheSanitizerDropsIframesAndForms(): void
    {
        $output = (new HtmlSanitizer())->sanitize('<iframe src="https://evil.example"></iframe><form action="/x"><input name="a"></form>')->toString();

        self::assertStringNotContainsString('iframe', $output);
        self::assertStringNotContainsString('form', $output);
        self::assertStringNotContainsString('input', $output);
    }

    public function testTheSanitizerUnwrapsUnknownElementsAndKeepsTheirText(): void
    {
        $result = (new HtmlSanitizer())->sanitize('<div><custom-tag>kept text</custom-tag></div>');

        self::assertStringNotContainsString('custom-tag', $result->toString());
        self::assertStringContainsString('kept text', $result->toString());
    }

    public function testTheSanitizerAddsRelToLinks(): void
    {
        $result = (new HtmlSanitizer())->sanitize('<a href="https://example.com">x</a>');

        self::assertStringContainsString('rel="nofollow noopener noreferrer"', $result->toString());
    }

    public function testTheSanitizerReturnsSafeHtmlAndNeverTheRawInput(): void
    {
        $result = (new HtmlSanitizer())->sanitize('<script>alert(1)</script>');

        self::assertInstanceOf(\QuestionAnswer\Contracts\Rendering\SafeHtml::class, $result);
        self::assertSame('', $result->toString());
    }
}
