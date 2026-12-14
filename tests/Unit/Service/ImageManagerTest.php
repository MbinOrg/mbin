<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\ImageManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Validator\Validation;

class ImageManagerTest extends TestCase
{
    public function testDownloadAcceptsNormalImage(): void
    {
        $image = imagecreatetruecolor(10, 10);
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();

        $path = $this->createManager(new MockResponse($png))->download('https://example.com/ok.png');

        self::assertNotNull($path);
        self::assertFileExists($path);
        unlink($path);
    }

    public function testDownloadRejectsImageWithTooManyPixels(): void
    {
        // A tiny file that would need hundreds of megabytes once decoded.
        $path = $this->createManager(new MockResponse(self::pngHeaderOnly(20000, 20000)))->download('https://example.com/bomb.png');

        self::assertNull($path);
    }

    public function testDownloadRejectsTooLargeResponse(): void
    {
        $response = new MockResponse('x', ['response_headers' => ['Content-Length' => (string) (ImageManager::DOWNLOAD_MAX_BYTES + 1)]]);

        self::assertNull($this->createManager($response)->download('https://example.com/huge.png'));
    }

    private function createManager(MockResponse $response): ImageManager
    {
        $reflection = new \ReflectionClass(ImageManager::class);
        $manager = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('validator')->setValue($manager, Validation::createValidator());
        $reflection->getProperty('logger')->setValue($manager, new NullLogger());
        $reflection->getProperty('loggerEx')->setValue($manager, new NullLogger());
        $reflection->getProperty('httpClient')->setValue($manager, new MockHttpClient($response));

        return $manager;
    }

    /**
     * A valid PNG with the given dimensions and no pixel data to speak of: 1 bit per pixel, rows of zeros.
     */
    private static function pngHeaderOnly(int $width, int $height): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', \strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $context = deflate_init(ZLIB_ENCODING_DEFLATE);
        $row = str_repeat("\0", 1 + intdiv($width + 7, 8));
        $data = '';
        for ($i = 0; $i < $height; ++$i) {
            $data .= deflate_add($context, $row, ZLIB_NO_FLUSH);
        }
        $data .= deflate_add($context, '', ZLIB_FINISH);

        return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 1, 0, 0, 0, 0)).$chunk('IDAT', $data).$chunk('IEND', '');
    }
}
