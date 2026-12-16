<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Factory\WwwHttpClientFactory;
use App\Service\ImageManager;
use App\Service\SettingsManager;
use App\Tests\Service\DummyCache;
use App\Twig\Runtime\FormattingExtensionRuntime;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mime\MimeTypesInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class ImageManagerTest extends TestCase
{
    public function testIsImageUrlSpecialCases(): void
    {
        self::assertTrue(ImageManager::isImageUrl('https://cdn.bsky.app/img/feed_fullsize/plain/did:plc:muhehst7nbbjw6hsg7hazwia/bafkreiblcomkw3jbagjxps72ugw37xs6osotf5uhvmkr3tdclaisrq2wta'));
    }

    public function testIsImageResource(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $httpFactory = $this->createMock(WwwHttpClientFactory::class);
        $httpFactory->expects($this->once())->method('getClient')->willReturn($http);
        $sut = new ImageManager(
            '',
            $this->createStub(FilesystemOperator::class),
            $this->createStub(MimeTypesInterface::class),
            $this->createStub(ValidatorInterface::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(SettingsManager::class),
            $this->createStub(FormattingExtensionRuntime::class),
            0.0,
            $this->createStub(CacheManager::class),
            $this->createStub(EntityManagerInterface::class),
            new DummyCache(),
            $httpFactory,
        );

        $urlPath1 = 'https://example.com/img/img1.png';
        $urlPath2 = 'https://example.com/img/img2.png?e=.wav';
        $urlPath3 = 'https://example.com/img/img3.png';
        $urlPathNoImg = 'https://example.com/doc/doc1.txt';
        $urlReqImg = 'https://example.com/img/noext';
        $urlReqNoImg = 'https://example.com/doc/noext';
        $urlReqFake = 'https://example.com/img/img4.png';

        $http->expects($this->exactly(2))->method('request')->willReturnStrictMap([
            ['HEAD', $urlReqImg, new MockResponse('', ['response_headers' => ['content-type' => 'image/png']])],
            ['HEAD', $urlReqNoImg, new MockResponse('', ['response_headers' => ['content-type' => 'text/plain']])],
            ['HEAD', $urlReqFake, new MockResponse('', ['response_headers' => ['content-type' => 'text/plain']])], // should not be called
        ]);

        self::assertTrue($sut->isImageResource($urlPath1));
        self::assertTrue($sut->isImageResource($urlPath2));
        self::assertTrue($sut->isImageResource($urlPath3));
        self::assertFalse($sut->isImageResource($urlPathNoImg));
        self::assertTrue($sut->isImageResource($urlReqImg));
        self::assertFalse($sut->isImageResource($urlReqNoImg));
        self::assertTrue($sut->isImageResource($urlReqFake));
    }
}
