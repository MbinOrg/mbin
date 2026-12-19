<?php

declare(strict_types=1);

namespace App\Service;

use App\Factory\WwwHttpClientFactory;
use App\Utils\UrlUtils;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class VideoManager
{
    public const array VIDEO_MIMETYPES = ['video/mp4', 'video/webm', 'video/quicktime', 'video/ogg'];
    public const array VIDEO_FILE_EXTENSIONS = ['mp4', 'webm', 'mov', 'ogv', 'ogg'];
    public const array STREAM_MANIFEST_EXTENSIONS = ['m3u8', 'm3u', 'mpd', 'ism', 'isml'];

    private readonly HttpClientInterface $httpClient;

    public function __construct(
        private readonly CacheInterface $cache,
        WwwHttpClientFactory $httpClientFactory,
    ) {
        $this->httpClient = $httpClientFactory->getClient();
    }

    public function isVideoResource(string $url, bool $byPath = true, bool $byContentType = true): bool
    {
        return $this->cache->get(
            'video_check_res_'.hash('sha256', $url),
            function (ItemInterface $item) use ($url, $byPath, $byContentType) {
                $item->expiresAfter(600);

                if (str_starts_with($url, 'data:')) {
                    return self::isSupportedVideoMimeType(substr($url, 5));
                }

                /** @var ?string $extension */
                $extension = null;

                if ($byPath) {
                    $extension = UrlUtils::getFileExtension($url);
                }

                if (!$extension && $byContentType) {
                    $type = UrlUtils::getResourceContentType($this->httpClient, $url);
                    if (null !== $type && str_starts_with($type[0], 'video/') && '' !== $type[1]) {
                        $extension = $type[1];
                    }
                }

                if (!$extension) {
                    return false;
                }

                return \in_array($extension, self::VIDEO_FILE_EXTENSIONS, false);
            }
        );
    }

    public static function isVideoUrl(string $url): bool
    {
        if (str_starts_with($url, 'data:')) {
            return self::isSupportedVideoMimeType(substr($url, 5));
        }

        $urlExt = UrlUtils::getFileExtension($url);
        if (!$urlExt) {
            return false;
        }

        return \in_array($urlExt, self::VIDEO_FILE_EXTENSIONS, false);
    }

    public static function isStreamManifestUrl(string $url): bool
    {
        if (str_starts_with($url, 'data:')) {
            return false;
        }

        $urlPath = parse_url($url, PHP_URL_PATH);
        if (!$urlPath) {
            return false;
        }
        $urlExt = strtolower(pathinfo($urlPath, PATHINFO_EXTENSION));

        if (\in_array($urlExt, self::STREAM_MANIFEST_EXTENSIONS, true)) {
            return true;
        }

        return 1 === preg_match('/\.(?:ism|isml)\/manifest(?:\([^\/)]+\))?$/i', $urlPath);
    }

    public static function isSupportedVideoMimeType(?string $mimeType): bool
    {
        if (null === $mimeType) {
            return false;
        }

        $sepIdx = strpos($mimeType, ';');
        if (false !== $sepIdx) {
            $mimeType = substr($mimeType, 0, $sepIdx);
        }

        $normalizedMimeType = strtolower(trim($mimeType));

        return \in_array($normalizedMimeType, self::VIDEO_MIMETYPES, true);
    }
}
