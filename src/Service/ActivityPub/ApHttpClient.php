<?php

declare(strict_types=1);

namespace App\Service\ActivityPub;

use App\Entity\Magazine;
use App\Entity\User;
use App\Event\ActivityPub\CurlRequestBeginningEvent;
use App\Event\ActivityPub\CurlRequestFinishedEvent;
use App\Exception\InvalidApPostException;
use App\Exception\InvalidWebfingerException;
use App\Factory\ActivityPub\GroupFactory;
use App\Factory\ActivityPub\PersonFactory;
use App\Factory\ActivityPub\TombstoneFactory;
use App\Factory\WwwHttpClientFactory;
use App\Repository\MagazineRepository;
use App\Repository\SiteRepository;
use App\Repository\UserRepository;
use App\Service\ProjectInfoService;
use App\Utils\LogContext;
use JetBrains\PhpStorm\ArrayShape;
use Psr\Cache\InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\RedirectionExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/*
 * source:
 * https://github.com/aaronpk/Nautilus/blob/master/app/ActivityPub/HTTPSignature.php
 * https://github.com/pixelfed/pixelfed/blob/dev/app/Util/ActivityPub/HttpSignature.php
 */

enum ApRequestType
{
    case ActivityPub;
    case WebFinger;
    case NodeInfo;
}

class ApHttpClient implements ApHttpClientInterface
{
    public const int TIMEOUT = 8;
    public const int MAX_DURATION = 15;

    /**
     * useful when running a local dev instance as it can be treated as invalid.
     */
    private const bool SKIP_HTTP_SIGNATURE = false;

    public function __construct(
        private readonly string $kbinDomain,
        private readonly TombstoneFactory $tombstoneFactory,
        private readonly PersonFactory $personFactory,
        private readonly GroupFactory $groupFactory,
        private readonly WwwHttpClientFactory $httpClientFactory,
        private readonly LoggerInterface $logger,
        private readonly CacheInterface $cache,
        private readonly UserRepository $userRepository,
        private readonly MagazineRepository $magazineRepository,
        private readonly SiteRepository $siteRepository,
        private readonly ProjectInfoService $projectInfo,
        private readonly EventDispatcherInterface $dispatcher,
    ) {
    }

    /**
     * Retrieve a remote activity object from an URL. And cache the result.
     *
     * @param bool $decoded (optional)
     *
     * @return array|string|null JSON Response body (as PHP Object)
     */
    #[\Override]
    public function getActivityObject(string $url, bool $decoded = true): array|string|null
    {
        $key = $this->getActivityObjectCacheKey($url);
        if ($this->cache->hasItem($key)) {
            /** @var CacheItem $item */
            $item = $this->cache->getItem($key);
            $resp = $item->get();

            return $decoded ? json_decode($resp, true) : $resp;
        }

        $resp = $this->getActivityObjectImpl($url);

        if (!$resp) {
            return null;
        }

        /** @var CacheItem $item */
        $item = $this->cache->getItem($key);
        $item->expiresAt(new \DateTime('+1 hour'));
        $item->set($resp);
        $this->cache->save($item);

        return $decoded ? json_decode($resp, true) : $resp;
    }

    /**
     * Do a GET request for an ActivityPub object and return the response content.
     *
     * @return string|null returns the response content or null if the request failed
     *
     * @throws InvalidApPostException
     */
    private function getActivityObjectImpl(string $url): ?string
    {
        $content = null;
        try {
            $this->dispatcher->dispatch(new CurlRequestBeginningEvent($url));
        } catch (\Throwable) {
        }

        try {
            $client = $this->httpClientFactory->getClient(new CurlHttpClient());
            $response = $client->request('GET', $url, [
                'max_duration' => self::MAX_DURATION,
                'timeout' => self::TIMEOUT,
                'headers' => $this->getInstanceHeaders($url),
            ]);

            $statusCode = $response->getStatusCode();
            // Accepted status code are 2xx or 410 (used Tombstone types)
            if (!str_starts_with((string) $statusCode, '2') && 410 !== $statusCode) {
                // Do NOT include the response content in the error message, this will be often a full HTML page
                throw new InvalidApPostException('Invalid status code while getting', $url, $statusCode);
            }

            // Read also non-OK responses (like 410) by passing 'false'
            $content = $response->getContent(false);
            $this->logger->debug('[ApHttpClient::getActivityObjectImpl] Fetched federation object {object_id} ({response_bytes} bytes)', ['object_id' => LogContext::identifier($url) ?? 'with unknown ID', 'response_bytes' => \strlen($content)]);
            try {
                $this->dispatcher->dispatch(new CurlRequestFinishedEvent($url, true, $content));
            } catch (\Throwable) {
            }
        } catch (\Exception $e) {
            $this->logRequestException($response ?? null, $url, 'activity lookup', $e);
        }

        return $content;
    }

    #[\Override]
    public function getActivityObjectCacheKey(string $url): string
    {
        return 'ap_object_'.hash('sha256', $url);
    }

    #[\Override]
    public function invalidateActivityObjectCache(string $url): void
    {
        $this->cache->delete($this->getActivityObjectCacheKey($url));
    }

    /**
     * Retrieve AP actor object (could be a user or magazine).
     *
     * @return string return the inbox URL of the actor
     *
     * @throws \LogicException|InvalidApPostException if the AP actor object cannot be found
     */
    #[\Override]
    public function getInboxUrl(string $apProfileId): string
    {
        $actor = $this->getActorObject($apProfileId);
        if (!empty($actor)) {
            return $actor['endpoints']['sharedInbox'] ?? $actor['inbox'];
        } else {
            throw new \LogicException("Unable to find AP actor (user or magazine) with URL: $apProfileId");
        }
    }

    /**
     * Execute a webfinger request according to RFC 7033 (https://tools.ietf.org/html/rfc7033).
     *
     * @param string $url the URL of the user/magazine to get the webfinger object for
     *
     * @return array|null The webfinger object (as PHP Object)
     *
     * @throws InvalidWebfingerException|InvalidArgumentException
     */
    #[\Override]
    public function getWebfingerObject(string $url): ?array
    {
        $key = 'wf_'.hash('sha256', $url);
        if ($this->cache->hasItem($key)) {
            /** @var CacheItem $item */
            $item = $this->cache->getItem($key);
            $resp = $item->get();

            return $resp ? json_decode($resp, true) : null;
        }

        $resp = $this->getWebfingerObjectImpl($url);

        /** @var CacheItem $item */
        $item = $this->cache->getItem($key);
        $item->expiresAt(new \DateTime('+1 hour'));
        $item->set($resp);
        $this->cache->save($item);

        return $resp ? json_decode($resp, true) : null;
    }

    private function getWebfingerObjectImpl(string $url): ?string
    {
        $this->logger->debug("[ApHttpClient::getWebfingerObjectImpl] URL: $url");
        $response = null;
        try {
            $this->dispatcher->dispatch(new CurlRequestBeginningEvent($url));
        } catch (\Throwable) {
        }
        try {
            $client = $this->httpClientFactory->getClient(new CurlHttpClient());
            $response = $client->request('GET', $url, [
                'max_duration' => self::MAX_DURATION,
                'timeout' => self::TIMEOUT,
                'headers' => $this->getInstanceHeaders($url, null, 'get', ApRequestType::WebFinger),
            ]);
            $content = $response->getContent();
            $this->dispatcher->dispatch(new CurlRequestFinishedEvent($url, true, $content));
        } catch (\Exception $e) {
            $this->logRequestException($response, $url, 'WebFinger lookup', $e);
        }

        return $content;
    }

    private function getActorCacheKey(string $apProfileId): string
    {
        return 'ap_'.hash('sha256', $apProfileId);
    }

    private function getCollectionCacheKey(string $apAddress): string
    {
        return 'ap_collection'.hash('sha256', $apAddress);
    }

    /**
     * Retrieve AP actor object (could be a user or magazine).
     *
     * @return array|null key/value array of actor response body (as PHP Object)
     *
     * @throws InvalidApPostException|InvalidArgumentException
     */
    #[\Override]
    public function getActorObject(string $apProfileId): ?array
    {
        $key = $this->getActorCacheKey($apProfileId);
        if ($this->cache->hasItem($key)) {
            /** @var CacheItem $item */
            $item = $this->cache->getItem($key);
            $resp = $item->get();

            return $resp ? json_decode($resp, true) : null;
        }

        $resp = $this->getActorObjectImpl($apProfileId);

        /** @var CacheItem $item */
        $item = $this->cache->getItem($key);
        $item->expiresAt(new \DateTime('+1 hour'));
        $item->set($resp);
        $this->cache->save($item);

        return $resp ? json_decode($resp, true) : null;
    }

    private function getActorObjectImpl(string $apProfileId): ?string
    {
        $this->logger->debug("[ApHttpClient::getActorObjectImpl] URL: $apProfileId");
        $response = null;

        try {
            $this->dispatcher->dispatch(new CurlRequestBeginningEvent($apProfileId));
        } catch (\Throwable) {
        }

        try {
            // Set-up request
            $client = $this->httpClientFactory->getClient(new CurlHttpClient());
            $response = $client->request('GET', $apProfileId, [
                'max_duration' => self::MAX_DURATION,
                'timeout' => self::TIMEOUT,
                'headers' => $this->getInstanceHeaders($apProfileId, null, 'get', ApRequestType::ActivityPub),
            ]);
            // If 4xx error response, try to find the actor locally
            if (str_starts_with((string) $response->getStatusCode(), '4')) {
                if ($user = $this->userRepository->findOneByApProfileId($apProfileId)) {
                    $user->apDeletedAt = new \DateTime();
                    $this->userRepository->save($user, true);
                }
                if ($magazine = $this->magazineRepository->findOneByApProfileId($apProfileId)) {
                    $magazine->apDeletedAt = new \DateTime();
                    $this->magazineRepository->save($magazine, true);
                }
            }

            // Pass the 'false' option to getContent so it doesn't throw errors on "non-OK" respones (eg. 410 status codes).
            $content = $response->getContent(false);
            try {
                $this->dispatcher->dispatch(new CurlRequestFinishedEvent($apProfileId, true, $content));
            } catch (\Throwable) {
            }
        } catch (\Exception|TransportExceptionInterface $e) {
            // If an exception occurred, try to find the actor locally
            if ($user = $this->userRepository->findOneByApProfileId($apProfileId)) {
                $user->apTimeoutAt = new \DateTime();
                $this->userRepository->save($user, true);
            }
            if ($magazine = $this->magazineRepository->findOneByApProfileId($apProfileId)) {
                $magazine->apTimeoutAt = new \DateTime();
                $this->magazineRepository->save($magazine, true);
            }
            $this->logRequestException($response, $apProfileId, 'actor lookup', $e);
        }

        if (404 === $response->getStatusCode()) {
            // treat a 404 error the same as a tombstone, since we think there was an actor, but it isn't there anymore
            return json_encode($this->tombstoneFactory->create($apProfileId));
        }

        return $content;
    }

    /**
     * Remove actor object from cache.
     *
     * @param string $apProfileId AP profile ID to remove from cache
     */
    #[\Override]
    public function invalidateActorObjectCache(string $apProfileId): void
    {
        $this->cache->delete($this->getActorCacheKey($apProfileId));
    }

    /**
     * Remove collection object from cache.
     *
     * @param string $apAddress AP address to remove from cache
     */
    #[\Override]
    public function invalidateCollectionObjectCache(string $apAddress): void
    {
        $this->cache->delete($this->getCollectionCacheKey($apAddress));
    }

    /**
     * Retrieve AP collection object. First look in cache, then try to retrieve from AP server.
     * And finally, save the response to cache.
     *
     * @return array|null JSON Response body (as PHP Object)
     *
     * @throws InvalidArgumentException
     */
    #[\Override]
    public function getCollectionObject(string $apAddress): ?array
    {
        $key = $this->getCollectionCacheKey($apAddress);
        if ($this->cache->hasItem($key)) {
            /** @var CacheItem $item */
            $item = $this->cache->getItem($key);
            $resp = $item->get();

            return $resp ? json_decode($resp, true) : null;
        }

        $resp = $this->getCollectionObjectImpl($apAddress);

        /** @var CacheItem $item */
        $item = $this->cache->getItem($key);
        $item->expiresAt(new \DateTime('+24 hour'));
        $item->set($resp);
        $this->cache->save($item);

        return $resp ? json_decode($resp, true) : null;
    }

    private function getCollectionObjectImpl(string $apAddress): ?string
    {
        $this->logger->debug("[ApHttpClient::getCollectionObjectImpl] URL: $apAddress");
        $response = null;

        try {
            $this->dispatcher->dispatch(new CurlRequestBeginningEvent($apAddress));
        } catch (\Throwable) {
        }

        try {
            // Set-up request
            $client = $this->httpClientFactory->getClient(new CurlHttpClient());
            $response = $client->request('GET', $apAddress, [
                'max_duration' => self::MAX_DURATION,
                'timeout' => self::TIMEOUT,
                'headers' => $this->getInstanceHeaders($apAddress, null, 'get', ApRequestType::ActivityPub),
            ]);

            $statusCode = $response->getStatusCode();
            // Accepted status code are 2xx or 410 (used Tombstone types)
            if (!str_starts_with((string) $statusCode, '2') && 410 !== $statusCode) {
                // Do NOT include the response content in the error message, this will be often a full HTML page
                throw new InvalidApPostException('Invalid status code while getting', $apAddress, $statusCode);
            }
            $content = $response->getContent();
            try {
                $this->dispatcher->dispatch(new CurlRequestFinishedEvent($apAddress, true, $content));
            } catch (\Throwable) {
            }
        } catch (\Exception $e) {
            $this->logRequestException($response, $apAddress, 'collection lookup', $e);
        }

        // When everything goes OK, return the data
        return $content;
    }

    /**
     * Helper function for logging get/post/.. requests to the error & debug log with additional info.
     *
     * @param ResponseInterface|null $response    Optional response object
     * @param string                 $requestUrl  Full URL of the request
     * @param string                 $requestType an additional string where the error happened in the code
     * @param \Exception             $e           Error object
     *
     * @throws InvalidApPostException rethrows the error
     */
    private function logRequestException(?ResponseInterface $response, string $requestUrl, string $requestType, \Exception $e, ?string $activityId = null): void
    {
        $exceptionType = $e::class;
        $status = $e instanceof InvalidApPostException ? $e->responseCode : ($response?->getInfo('http_code') ?: null);
        // The server can send HTTP 200 headers before the response body times out.
        $failedHttpStatus = null !== $status && ($status < 200 || $status >= 300) && !($e instanceof TransportExceptionInterface);
        if (null !== $response) {
            try {
                $content = $response->getContent(false);
            } catch (ClientExceptionInterface|RedirectionExceptionInterface|ServerExceptionInterface|TransportExceptionInterface $bodyError) {
                $class = $bodyError::class;
                $content = "there was an exception while getting the content, $class: {$bodyError->getMessage()}";
            }
        }

        $context = [
            'operation' => $requestType,
            'host' => LogContext::host($requestUrl) ?? 'unknown host',
            'status' => $status,
            'exception_type' => $exceptionType,
        ];
        if (null !== $activityId) {
            $context['activity_id'] = $activityId;
        } elseif (\in_array($requestType, ['activity lookup', 'actor lookup'], true)) {
            $context['object_id'] = LogContext::identifier($requestUrl);
        }
        $message = '[ApHttpClient::logRequestException] Federation {operation} failed at {host}';
        if (isset($context['activity_id'])) {
            $message .= ' for activity {activity_id}';
        } elseif (isset($context['object_id'])) {
            $message .= ' for object {object_id}';
        }
        $message .= $failedHttpStatus ? ' (HTTP {status})' : ' ({exception_type})';
        $this->logger->error($message, $context);

        // Remote error pages can be large and include request details. Enable only for local debugging.
        // $this->logger->debug('[ApHttpClient::logRequestException] Response body', ['body' => $content ?? null]);
        try {
            $this->dispatcher->dispatch(new CurlRequestFinishedEvent($requestUrl, false, $content ?? null, $e));
        } catch (\Throwable) {
        }

        throw $e; // re-throw the exception
    }

    /**
     * Sends a POST request to the specified URL with optional request body and caching mechanism.
     *
     * @param string        $url              the URL to which the POST request will be sent
     * @param User|Magazine $actor            The actor initiating the request, either a User or Magazine object
     * @param array|null    $body             (Optional) The body of the POST request. Defaults to null.
     * @param bool          $useOldPrivateKey (Optional) Whether to use the old private key for signing (e.g. to send an update activity rotating the private key)
     *
     * @throws InvalidApPostException      if the POST request fails with a non-2xx response status code
     * @throws TransportExceptionInterface
     */
    #[\Override]
    public function post(string $url, User|Magazine $actor, ?array $body = null, bool $useOldPrivateKey = false): void
    {
        $cacheKey = 'ap_'.hash('sha256', $url.':'.$body['id']);

        if ($this->cache->hasItem($cacheKey)) {
            $this->logger->debug('[ApHttpClient::post] Skipped duplicate federation delivery to {host}', [
                'activity_id' => LogContext::identifier($body['id'] ?? null),
                'host' => LogContext::host($url) ?? 'unknown host',
            ]);

            return;
        }

        $jsonBody = json_encode($body ?? []);

        $this->logger->debug('[ApHttpClient::post] Sending {activity_type} activity to {host} ({request_bytes} bytes)', [
            'host' => LogContext::host($url) ?? 'unknown host',
            'activity_id' => LogContext::identifier($body['id'] ?? null),
            'activity_type' => LogContext::type($body['type'] ?? null) ?? 'untyped',
            'request_bytes' => \strlen((string) $jsonBody),
        ]);

        try {
            $this->dispatcher->dispatch(new CurlRequestBeginningEvent($url, 'POST', $jsonBody));
        } catch (\Throwable) {
        }

        // Set-up request
        try {
            $client = $this->httpClientFactory->getClient(new CurlHttpClient());
            $response = $client->request('POST', $url, [
                'max_duration' => self::MAX_DURATION,
                'timeout' => self::TIMEOUT,
                'body' => $jsonBody,
                'headers' => $this->getHeaders($url, $actor, $body, $useOldPrivateKey),
            ]);

            $statusCode = $response->getStatusCode();
            if (!str_starts_with((string) $statusCode, '2')) {
                // Do NOT include the response content in the error message, this will be often a full HTML page
                throw new InvalidApPostException('Post failed', $url, $statusCode, $body);
            }
            try {
                $this->dispatcher->dispatch(new CurlRequestFinishedEvent($url, true));
            } catch (\Throwable) {
            }
        } catch (\Exception $e) {
            $this->logRequestException($response ?? null, $url, 'delivery', $e, LogContext::identifier($body['id'] ?? null));
        }

        // build cache
        $item = $this->cache->getItem($cacheKey);
        $item->set(true);
        $item->expiresAt(new \DateTime('+45 minutes'));
        $this->cache->save($item);
    }

    #[\Override]
    public function fetchInstanceNodeInfoEndpoints(string $domain, bool $decoded = true): array|string|null
    {
        $url = "https://$domain/.well-known/nodeinfo";

        $resp = $this->generalFetchCached('nodeinfo_endpoints_', 'nodeinfo endpoints', $url, ApRequestType::NodeInfo);

        if (!$resp) {
            return null;
        }

        return $decoded ? json_decode($resp, true) : $resp;
    }

    #[\Override]
    public function fetchInstanceNodeInfo(string $url, bool $decoded = true): array|string|null
    {
        $resp = $this->generalFetchCached('nodeinfo_', 'nodeinfo', $url, ApRequestType::NodeInfo);

        if (!$resp) {
            return null;
        }

        return $decoded ? json_decode($resp, true) : $resp;
    }

    /**
     * @throws TransportExceptionInterface
     * @throws ServerExceptionInterface
     * @throws RedirectionExceptionInterface
     * @throws ClientExceptionInterface
     */
    private function generalFetch(string $url, ApRequestType $requestType = ApRequestType::ActivityPub): string
    {
        $client = $this->httpClientFactory->getClient(new CurlHttpClient());
        $this->logger->debug("[ApHttpClient::generalFetch] URL: $url");
        $r = $client->request('GET', $url, [
            'max_duration' => self::MAX_DURATION,
            'timeout' => self::TIMEOUT,
            'headers' => $this->getInstanceHeaders($url, requestType: $requestType),
        ]);

        return $r->getContent();
    }

    private function generalFetchCached(string $cachePrefix, string $fetchType, string $url, ApRequestType $requestType = ApRequestType::ActivityPub): ?string
    {
        $key = $cachePrefix.hash('sha256', $url);

        if ($this->cache->hasItem($key)) {
            /** @var CacheItem $item */
            $item = $this->cache->getItem($key);

            return $item->get();
        }

        try {
            try {
                $this->dispatcher->dispatch(new CurlRequestBeginningEvent($url));
            } catch (\Throwable) {
            }
            $resp = $this->generalFetch($url, $requestType);
            try {
                $this->dispatcher->dispatch(new CurlRequestFinishedEvent($url, true, $resp));
            } catch (\Throwable) {
            }
        } catch (\Exception $e) {
            $this->logger->warning('[ApHttpClient::generalFetchCached] Could not fetch cached {type} resource from {host}', [
                'type' => $fetchType,
                'host' => LogContext::host($url) ?? 'unknown host',
                'exception_type' => $e::class,
            ]);
            $resp = null;
            $this->dispatcher->dispatch(new CurlRequestFinishedEvent($url, false));
        }

        if (!$resp) {
            return null;
        }

        $item = $this->cache->getItem($key);
        $item->set($resp);
        $item->expiresAt(new \DateTime('+1 day'));
        $this->cache->save($item);

        return $resp;
    }

    private function getFetchAcceptHeaders(ApRequestType $requestType): array
    {
        return match ($requestType) {
            ApRequestType::WebFinger => [
                'Accept' => 'application/jrd+json',
                'Content-Type' => 'application/jrd+json',
            ],
            ApRequestType::ActivityPub => [
                'Accept' => 'application/activity+json',
                'Content-Type' => 'application/activity+json',
            ],
            ApRequestType::NodeInfo => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
        };
    }

    private static function headersToCurlArray($headers): array
    {
        return array_map(function ($k, $v) {
            return "$k: $v";
        }, array_keys($headers), $headers);
    }

    private function getHeaders(string $url, User|Magazine $actor, ?array $body = null, bool $useOldPrivateKey = false): array
    {
        if ($useOldPrivateKey) {
            $this->logger->debug('[ApHttpClient::getHeaders] Signing headers using the old private key');
        }
        $headers = self::headersToSign($url, $body ? self::digest($body) : null);
        $stringToSign = self::headersToSigningString($headers);
        $signedHeaders = implode(' ', array_map('strtolower', array_keys($headers)));
        $key = openssl_pkey_get_private($useOldPrivateKey ? $actor->oldPrivateKey : $actor->privateKey);
        if (false !== $key) {
            $success_sign = openssl_sign($stringToSign, $signature, $key, OPENSSL_ALGO_SHA256);
        } else {
            $success_sign = false;
        }
        $signatureHeader = null;
        if ($success_sign) {
            $signature = base64_encode($signature);
            $keyId = $actor instanceof User
                ? $this->personFactory->getActivityPubId($actor).'#main-key'
                : $this->groupFactory->getActivityPubId($actor).'#main-key';
            $signatureHeader = 'keyId="'.$keyId.'",headers="'.$signedHeaders.'",algorithm="rsa-sha256",signature="'.$signature.'"';
        } else {
            $this->logger->error('[ApHttpClient::getHeaders] Failed to sign headers for {url} with private key of {actor}: {headers}', [
                'url' => $url,
                'headers' => $headers,
                'actor' => $actor->apId ?? (
                    $actor instanceof User
                        ? $this->personFactory->getActivityPubId($actor).'#main-key'
                        : $this->groupFactory->getActivityPubId($actor).'#main-key'
                ),
            ]);
            throw new \Exception('Failed to sign headers');
        }
        unset($headers['(request-target)']);
        if ($signatureHeader) {
            $headers['Signature'] = $signatureHeader;
        }
        $headers['User-Agent'] = $this->projectInfo->getUserAgent();
        $headers['Accept'] = 'application/activity+json';
        $headers['Content-Type'] = 'application/activity+json';

        return $headers;
    }

    private function getInstanceHeaders(string $url, ?array $body = null, string $method = 'get', ApRequestType $requestType = ApRequestType::ActivityPub): array
    {
        $keyId = 'https://'.$this->kbinDomain.'/i/actor#main-key';
        $privateKey = $this->getInstancePrivateKey();
        $headers = self::headersToSign($url, $body ? self::digest($body) : null, $method);
        $stringToSign = self::headersToSigningString($headers);
        $signedHeaders = implode(' ', array_map('strtolower', array_keys($headers)));
        $key = openssl_pkey_get_private($privateKey);
        if (false !== $key) {
            $success_sign = openssl_sign($stringToSign, $signature, $key, OPENSSL_ALGO_SHA256);
        } else {
            $success_sign = false;
        }
        $signatureHeader = null;
        if ($success_sign) {
            $signature = base64_encode($signature);
            $signatureHeader = 'keyId="'.$keyId.'",headers="'.$signedHeaders.'",algorithm="rsa-sha256",signature="'.$signature.'"';
        } else {
            $this->logger->error('[ApHttpClient::getInstanceHeaders] Failed to sign headers for {url}: {headers}', [
                'url' => $url,
                'headers' => $headers,
            ]);
            throw new \Exception('Failed to sign headers');
        }
        unset($headers['(request-target)']);
        if ($signatureHeader) {
            $headers['Signature'] = $signatureHeader;
        }
        $headers['User-Agent'] = $this->projectInfo->getUserAgent();
        $headers = array_merge($headers, $this->getFetchAcceptHeaders($requestType));

        if (self::SKIP_HTTP_SIGNATURE) {
            unset($headers['Signature']);
            unset($headers['Date']);
        }

        return $headers;
    }

    #[ArrayShape([
        '(request-target)' => 'string',
        'Date' => 'string',
        'Host' => 'mixed',
        'Accept' => 'string',
        'Digest' => 'string',
    ])]
    protected static function headersToSign(string $url, ?string $digest = null, string $method = 'post'): array
    {
        $date = new \DateTime('UTC');

        if (!\in_array($method, ['post', 'get'])) {
            throw new InvalidApPostException('Invalid method used to sign headers in ApHttpClient');
        }
        $headers = [
            '(request-target)' => $method.' '.parse_url($url, PHP_URL_PATH),
            'Date' => $date->format('D, d M Y H:i:s \G\M\T'),
            'Host' => parse_url($url, PHP_URL_HOST),
        ];

        if (!empty($digest)) {
            $headers['Digest'] = 'SHA-256='.$digest;
        }

        return $headers;
    }

    private static function digest(array $body): string
    {
        return base64_encode(hash('sha256', json_encode($body), true));
    }

    private static function headersToSigningString(array $headers): string
    {
        return implode(
            "\n",
            array_map(function ($k, $v) {
                return strtolower($k).': '.$v;
            }, array_keys($headers), $headers)
        );
    }

    private function getInstancePrivateKey(): string
    {
        return $this->cache->get('instance_private_key', function (ItemInterface $item) {
            $item->expiresAt(new \DateTime('+1 day'));

            return $this->siteRepository->findAll()[0]->privateKey;
        });
    }

    #[\Override]
    public function getInstancePublicKey(): string
    {
        return $this->cache->get('instance_public_key', function (ItemInterface $item) {
            $item->expiresAt(new \DateTime('+1 day'));

            return $this->siteRepository->findAll()[0]->publicKey;
        });
    }
}
