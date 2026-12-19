<?php

declare(strict_types=1);

namespace App\Utils;

use League\Uri\UriString;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class UrlUtils
{
    public static function isActivityPubRequest(?Request $request): bool
    {
        if (null === $request) {
            return true;
        }
        $acceptValue = $request->headers->get('Accept', default: 'html');

        return str_contains($acceptValue, 'application/activity+json')
            || str_contains($acceptValue, 'application/ld+json');
    }

    public static function getCacheKeyForMarkdownUrl(string $url): string
    {
        $key = preg_replace(RegPatterns::INVALID_TAG_CHARACTERS, '_', $url);

        return "markdown_url_$key";
    }

    public static function getCacheKeyForMarkdownUserMention(string $url): string
    {
        $key = preg_replace(RegPatterns::INVALID_TAG_CHARACTERS, '_', $url);

        return "markdown_user_mention_$key";
    }

    public static function getCacheKeyForMarkdownMagazineMention(string $url): string
    {
        $key = preg_replace(RegPatterns::INVALID_TAG_CHARACTERS, '_', $url);

        return "markdown_magazine_mention_$key";
    }

    public static function extractUrlsFromString(string $text): array
    {
        $words = preg_split(RegPatterns::URL_SEPARATOR_REGEX, $text);
        $urls = [];
        foreach ($words as $word) {
            if (filter_var($word, FILTER_VALIDATE_URL)) {
                $urls[] = $word;
            }
        }

        return $urls;
    }

    /**
     * Checks that a given sub-path will not change the absolute URL path of the url to a different parent when appended to the base URL.
     * An example for an ascending sub-path would be: baseUrl = https://example.com/parent/ subPath = ../otherParent/child.
     *
     * @param string $baseUrl The URL where the sub-path will be appended to. Must end with a '/'.
     * @param string $subPath the relative URL to be appended to $baseUrl
     */
    public static function checkUrlSubpathNotAscending(string $baseUrl, string $subPath): bool
    {
        $baseUri = UriString::normalize($baseUrl);
        $absoluteUri = UriString::normalize(UriString::resolve($subPath, $baseUri));

        return str_starts_with($absoluteUri, $baseUri);
    }

    /**
     * Checks if the given URL is a valid URL and has a scheme one would expect on links (so no js for example).
     *
     * @param string $url          URL to check
     * @param bool   $allowNonHttp if false, only HTTP and HTTPS are allowed schemes; if true other web protocols are allowed too (e.g. FTP)
     */
    public static function checkValidUrl(string $url, bool $allowNonHttp = false): bool
    {
        if (0 === \strlen(trim($url)) || str_starts_with($url, '//')) {
            return false;
        }

        $parsed = parse_url($url);
        if (!$parsed) {
            return false;
        }

        $allowedSchemes = ['http', 'https'];
        if ($allowNonHttp) {
            // TODO maybe add more
            $allowedSchemes = [...$allowedSchemes, 'ftp'];
        }
        if (!\in_array($parsed['scheme'] ?? 'http', $allowedSchemes)) {
            return false;
        }

        if (str_contains($url, "\t") || str_contains($url, "\n") || str_contains($url, "\r") || str_contains($url, "\0")) {
            return false;
        }

        return true;
    }

    /**
     * only for http / https URLs.
     */
    public static function getOrigin(string $url): ?string
    {
        $parsed = parse_url($url);
        if (!$parsed) {
            return null;
        }

        $host = $parsed['host'] ?? null;
        if (null === $host) {
            return null;
        }

        $scheme = strtolower($parsed['scheme'] ?? 'http');
        if ('http' !== $scheme && 'https' !== $scheme) {
            return null;
        }

        $port = $parsed['port'] ?? ('https' === $scheme ? 443 : 80);

        return $scheme.'://'.strtolower($host).':'.$port;
    }

    public static function getFileExtension(string $url): ?string
    {
        $parsed = parse_url($url);
        if (!$parsed || !isset($parsed['scheme'], $parsed['host'], $parsed['path'])) {
            return null;
        }
        if ('http' !== $parsed['scheme'] && 'https' !== $parsed['scheme']) {
            return null;
        }

        if ('cdn.bsky.app' === $parsed['host']) {
            // QUIRK Bluesky has a '?' before the extension
            $path = $parsed['path'].'?'.$parsed['query'];
            $markerIdx = strpos($path, '?.');
            if ($markerIdx) {
                return mb_strtolower(substr($path, $markerIdx + 2));
            }
        } elseif ('/api/v3/image_proxy' === $parsed['path'] && isset($parsed['query'])) {
            // QUIRK Lemmy image proxy has the real URL in a query param
            $query = [];
            parse_str($parsed['query'], $query);
            if (isset($query['url'])) {
                return self::getFileExtension(rawurldecode($query['url']));
            }
        } elseif (str_starts_with($parsed['path'], '/pictrs/image/') && isset($parsed['query'])) {
            // QUIRK Lemmy pictrs has a query param for requested image format
            $query = [];
            parse_str($parsed['query'], $query);
            if (isset($query['format'])) {
                return $query['format'];
            }
        } elseif ('external-content.duckduckgo.com' === $parsed['host'] && isset($parsed['query'])) {
            // QUIRK DDG has the real URL in a query param
            $query = [];
            parse_str($parsed['query'], $query);
            if (isset($query['u'])) {
                return self::getFileExtension(rawurldecode($query['u']));
            }
        }

        return mb_strtolower(pathinfo($parsed['path'], PATHINFO_EXTENSION));
    }

    /**
     * @return string[]|null
     */
    public static function getResourceContentType(HttpClientInterface $httpClient, string $url): ?array
    {
        try {
            $resp = $httpClient->request('HEAD', $url);
            if (200 === $resp->getStatusCode()) {
                foreach ($resp->getHeaders() as $header => $values) {
                    if (0 === strcasecmp($header, 'Content-Type') && \count($values) > 0) {
                        $value = $values[0];

                        $extStart = strpos($value, '/');
                        if (false !== $extStart) {
                            $ext = substr($value, $extStart + 1);
                            $extEnd = stripos($ext, ';');
                            if (false !== $extEnd) {
                                $ext = substr($ext, 0, $extEnd);
                            }
                        } else {
                            $ext = '';
                        }

                        return [$value, $ext];
                    }
                }
            }
        } catch (\Throwable) {
        }

        return null;
    }
}
