<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\ImageManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class ImageManagerTest extends TestCase
{
    public function testDownloadAcceptsImageAtByteAndPixelLimits(): void
    {
        $png = self::png();
        $path = $this->createManager(new MockHttpClient(new MockResponse($png)), \strlen($png), 100)->download('https://example.com/ok.png');

        try {
            self::assertNotNull($path);
            self::assertSame($png, file_get_contents($path));
        } finally {
            if (null !== $path) {
                unlink($path);
            }
        }
    }

    public function testDownloadRejectsTooManyPixelsBeforeValidation(): void
    {
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects(self::never())->method('validate');
        $manager = $this->createManager(new MockHttpClient(new MockResponse(self::png())), maxPixels: 99, validator: $validator);

        self::assertNull($manager->download('https://example.com/too-many-pixels.png'));
    }

    public function testDownloadRejectsTooLargeDeclaredResponse(): void
    {
        $png = self::png();
        // Both the body and its declared length are valid, so only the size guard should reject it.
        $bodyRead = false;
        $body = static function () use ($png, &$bodyRead): \Generator {
            $bodyRead = true;
            yield $png;
        };
        $response = new MockResponse($body(), ['response_headers' => ['Content-Length: '.\strlen($png)]]);
        $manager = $this->createManager(new MockHttpClient($response), \strlen($png) - 1);

        self::assertNull($manager->download('https://example.com/too-large.png'));
        self::assertFalse($bodyRead, 'Reject oversized Content-Length before reading the body');
    }

    public function testDownloadRejectsTooLargeResponseWithoutContentLength(): void
    {
        $png = self::png();
        $body = static function () use ($png): \Generator {
            yield substr($png, 0, 20);
            yield substr($png, 20);
        };
        $manager = $this->createManager(new MockHttpClient(new MockResponse($body())), \strlen($png) - 1);

        self::assertNull($manager->download('https://example.com/unknown-length.png'));
    }

    public function testDownloadLimitsDecodedContentIndependentlyOfTransferProgress(): void
    {
        $png = self::png();
        $inner = new MockHttpClient(new MockResponse($png));
        $client = $this->createMock(HttpClientInterface::class);
        $client->expects(self::once())->method('request')->willReturnCallback(static function (string $method, string $url, array $options) use ($inner) {
            // Model a small encoded transfer whose decoded body is larger than the configured limit.
            $options['on_progress'](1, 1);

            return $inner->request($method, $url);
        });
        $client->expects(self::once())->method('stream')->willReturnCallback($inner->stream(...));
        $manager = $this->createManager($client, \strlen($png) - 1);

        self::assertNull($manager->download('https://example.com/encoded.png'));
    }

    public function testDownloadRejectsInvalidImage(): void
    {
        $manager = $this->createManager(new MockHttpClient(new MockResponse('invalid image')));

        self::assertNull($manager->download('https://example.com/invalid.png'));
    }

    private function createManager(HttpClientInterface $client, int $maxBytes = 1024, int $maxPixels = 100, ?ValidatorInterface $validator = null): ImageManager
    {
        $reflection = new \ReflectionClass(ImageManager::class);
        $manager = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('validator')->setValue($manager, $validator ?? Validation::createValidator());
        $reflection->getProperty('logger')->setValue($manager, new NullLogger());
        $reflection->getProperty('loggerEx')->setValue($manager, new NullLogger());
        $reflection->getProperty('httpClient')->setValue($manager, $client);
        $reflection->getProperty('imageDownloadMaxBytes')->setValue($manager, $maxBytes);
        $reflection->getProperty('imageMaxPixels')->setValue($manager, $maxPixels);

        return $manager;
    }

    private static function png(): string
    {
        $image = imagecreatetruecolor(10, 10);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
