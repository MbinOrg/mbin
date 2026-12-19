<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Factory\WwwHttpClientFactory;
use App\Service\VideoManager;
use App\Tests\Service\DummyCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class VideoManagerTest extends TestCase
{
    #[DataProvider('streamManifestUrlProvider')]
    public function testStreamManifestUrlIsDetected(string $url): void
    {
        self::assertTrue(VideoManager::isStreamManifestUrl($url));
    }

    /**
     * @return \Generator<string, array{string}, mixed, void>
     */
    public static function streamManifestUrlProvider(): iterable
    {
        yield 'HLS playlist' => ['https://example.com/video/master.m3u8'];
        yield 'legacy HLS playlist' => ['https://example.com/video/playlist.m3u'];
        yield 'DASH manifest' => ['https://example.com/video/manifest.mpd'];
        yield 'Smooth Streaming manifest file' => ['https://example.com/video/channel.ism'];
        yield 'Smooth Streaming live manifest file' => ['https://example.com/video/channel.isml'];
        yield 'case-insensitive extension with query and fragment' => [
            'https://example.com/video/MASTER.M3U8?token=abc#fragment',
        ];
        yield 'Smooth Streaming manifest path' => ['https://example.com/video/channel.ism/Manifest'];
        yield 'Smooth Streaming manifest path with format' => [
            'https://example.com/video/channel.isml/Manifest(format=m3u8-aapl)',
        ];
    }

    #[DataProvider('nonStreamManifestUrlProvider')]
    public function testNonStreamManifestUrlIsNotDetected(string $url): void
    {
        self::assertFalse(VideoManager::isStreamManifestUrl($url));
    }

    /**
     * @return \Generator<string, array{string}, mixed, void>
     */
    public static function nonStreamManifestUrlProvider(): iterable
    {
        yield 'YouTube embed' => ['https://www.youtube.com/embed/abc123'];
        yield 'ordinary webpage' => ['https://example.com/watch/video'];
        yield 'extension text in query' => ['https://example.com/player?source=master.m3u8'];
        yield 'similar extension' => ['https://example.com/video/file.m3u80'];
        yield 'data URI' => ['data:application/vnd.apple.mpegurl;base64,AAAA'];
    }

    public function testIsImageResource(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $httpFactory = $this->createMock(WwwHttpClientFactory::class);
        $httpFactory->expects($this->once())->method('getClient')->willReturn($http);
        $sut = new VideoManager(
            new DummyCache(),
            $httpFactory,
        );

        $urlPath1 = 'https://example.com/vid/vid1.mp4';
        $urlPath2 = 'https://example.com/vid/vid2.mp4?e=.wav';
        $urlPath3 = 'https://example.com/vid/vid3.mp4';
        $urlPathNoVid = 'https://example.com/doc/doc1.txt';
        $urlReqVid = 'https://example.com/vid/noext';
        $urlReqNoVid = 'https://example.com/doc/noext';
        $urlReqFake = 'https://example.com/vid/vid4.mp4';

        $http->expects($this->exactly(2))->method('request')->willReturnStrictMap([
            ['HEAD', $urlReqVid, new MockResponse('', ['response_headers' => ['content-type' => 'video/webm']])],
            ['HEAD', $urlReqNoVid, new MockResponse('', ['response_headers' => ['content-type' => 'text/plain']])],
            ['HEAD', $urlReqFake, new MockResponse('', ['response_headers' => ['content-type' => 'text/plain']])], // should not be called
        ]);

        self::assertTrue($sut->isVideoResource($urlPath1));
        self::assertTrue($sut->isVideoResource($urlPath2));
        self::assertTrue($sut->isVideoResource($urlPath3));
        self::assertFalse($sut->isVideoResource($urlPathNoVid));
        self::assertTrue($sut->isVideoResource($urlReqVid));
        self::assertFalse($sut->isVideoResource($urlReqNoVid));
        self::assertTrue($sut->isVideoResource($urlReqFake));
    }
}
