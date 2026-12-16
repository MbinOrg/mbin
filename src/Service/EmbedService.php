<?php
declare(strict_types=1);

namespace App\Service;

use App\DTO\internal\EmbedDto;
use App\Event\ActivityPub\CurlRequestBeginningEvent;
use App\Event\ActivityPub\CurlRequestFinishedEvent;
use App\Factory\WwwHttpClientFactory;
use App\Utils\M3u8EmbedFixture;
use App\Utils\UrlUtils;
use Embed\Embed as BaseEmbed;
use Embed\Extractor;
use League\Uri\Http;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function Embed\resolveUri;

readonly class EmbedService
{
    public function __construct(
        private CacheInterface $cache,
        private SettingsManager $settings,
        private ImageManagerInterface $imageManager,
        private VideoManager $videoManager,
        private LoggerInterface $logger,
        private EventDispatcherInterface $dispatcher,
        private WwwHttpClientFactory $httpClientFactory,
        private UrlAccessChecker $urlAccessChecker,
        private TranslatorInterface $translator,
        private string $kernelEnvironment,
        private M3u8EmbedFixture $m3u8EmbedFixture,
    ) {
    }

    public function fetch(string $url): EmbedDto
    {
        if ('dev' === $this->kernelEnvironment && $this->m3u8EmbedFixture->getMasterUrl() === $url) {
            $fixture = new EmbedDto();
            $fixture->synthetic = false;
            $fixture->url = $url;
            $fixture->title = 'Mbin master.m3u8 iframe regression fixture';
            $fixture->html = $this->cleanIframe($this->m3u8EmbedFixture->getIframeHtml());

            return $fixture;
        }

        if (!(str_starts_with($url, 'https://') || ('dev' === $this->kernelEnvironment && str_starts_with($url, 'http://')))) {
            if (!UrlUtils::checkValidUrl($url)) {
                return $this->createUnsafeEmbed($url);
            } elseif (str_contains($url, '://')) {
                // only allow https protocol
                return $this->createFallbackEmbed($url);
            } else {
                $url = 'https://'.$url;
            }
        }

        if ($this->imageManager->isImageResource($url)) {
            return $this->createImageEmbed($url);
        }
        if ($this->videoManager->isVideoResource($url)) {
            return $this->createVideoEmbed($url);
        }

        if ($this->settings->isLocalUrl($url) || $this->settings->isLocalMediaUrl($url)) {
            // local URLs which are no image / video are blocked
            return $this->createFallbackEmbed($url);
        }

        return $this->cache->get(
            'embed_'.hash('sha256', $url),
            function (ItemInterface $item) use ($url) {
                $item->expiresAfter(3600);
                return $this->createPageEmbed($url);
            }
        );
    }

    private function createImageEmbed(string $url): EmbedDto
    {
        $embed = new EmbedDto();
        $embed->url = $url;
        $embed->html = \sprintf('<img src="%s" />', htmlspecialchars($url));
        return $embed;
    }

    private function createVideoEmbed(string $url): EmbedDto
    {
        $embed = new EmbedDto();
        $embed->url = $url;
        $embed->html = \sprintf('<video src="%s" controls />', htmlspecialchars($url));
        return $embed;
    }

    public function createFallbackEmbed(string $url): EmbedDto
    {
        $urlEnc = htmlspecialchars($url);
        $embed = new EmbedDto();
        $embed->synthetic = true;
        $embed->pageAllowsIfameEmbeds = false;
        $embed->url = $url;
        $embed->html = \sprintf('<a href="%s">%s</a>', $urlEnc, 'Embed for '.$urlEnc);
        return $embed;
    }

    public function createUnsafeEmbed(string $url): EmbedDto
    {
        $urlEnc = htmlspecialchars($url);
        $embed = new EmbedDto();
        $embed->synthetic = true;
        $embed->pageAllowsIfameEmbeds = false;
        $embed->url = $url;
        $embed->html = \sprintf('<a href="%s">%s</a>', $urlEnc, $this->translator->trans('malicious_embed'));
        return $embed;
    }

    private function createPageEmbed(string $url): EmbedDto
    {
        $this->dispatcher->dispatch(new CurlRequestBeginningEvent($url));

        $this->logger->debug('[EmbedService::createPageEmbed] Start fetching', [
            'url' => $url,
        ]);

        if (!$this->urlAccessChecker->checkNoPrivateNetwork($url)) {
            return $this->createUnsafeEmbed($url);
        }

        try {
            $embed = $this->fetchEmbed($url);
            $oembed = $embed->getOEmbed();
            $this->dispatcher->dispatch(new CurlRequestFinishedEvent($url, true));
        } catch (\Exception $e) {
            $this->dispatcher->dispatch(new CurlRequestFinishedEvent($url, false, exception: $e));
            $this->logger->info('[EmbedService::createPageEmbed] Fetch failed: '.$e->getMessage());

            return $this->createFallbackEmbed($url);
        }

        $dto = new EmbedDto();
        $dto->url = $url;
        $dto->title = $embed->title;
        $dto->description = $embed->description;
        $dto->image = null !== $embed->image ? \strval($embed->image) : null;
        $dto->embedUrl = $this->extractEmbedUrl($embed);
        $dto->pageAllowsIfameEmbeds = $this->checkUrlAllowsEmbedding($url);

        if ($dto->embedUrl && !$this->urlAccessChecker->checkNoPrivateNetwork($dto->embedUrl)) {
            return $this->createUnsafeEmbed($dto->embedUrl);
        }

        try {
            if ($embed->code) {
                $dto->html = $this->cleanIframe($embed->code->html);
                $dto->width = $embed->code->width;
                $dto->height = $embed->code->height;
            }
        } catch (\TypeError $e) {
            $this->logger->info('[EmbedService::createPageEmbed] HTML prepare failed: '.$e->getMessage());
        }
        if (null === $dto->html) {
            $dto->html = $this->cleanIframe($oembed->html('html'));
            $dto->width = $oembed->int('width');
            $dto->height = $oembed->int('height');
        }

        $this->logger->debug('[EmbedService::createPageEmbed] Fetch success, returning', [
            'url' => $dto->url,
            'title' => $dto->title,
            'description' => $dto->description,
            'image' => $dto->image,
            'html' => $dto->html,
            'width' => $dto->width,
            'height' => $dto->height,
        ]);

        return $dto;
    }

    private function fetchEmbed(string $url): Extractor
    {
        $fetcher = new BaseEmbed($this->httpClientFactory->getEmbedCrawler());
        $embed = $fetcher->get($url);

        if ($this->detectFaultyRedirectEmbed($embed)) {
            $this->logger->debug('[EmbedService::fetch] Suspecting faulty redirect, refetching', [
                'requestUrl' => $url,
                'responseUrl' => $embed->getUri(),
            ]);

            $embed = $fetcher->get((string) $embed->getUri());
        }

        return $embed;
    }

    private function detectFaultyRedirectEmbed(Extractor $embed): bool
    {
        $request = $embed->getRequest();
        $response = $embed->getResponse();

        $isRedirected = $embed->getUri() !== $request->getUri()
            && !\in_array($response->getStatusCode(), [301, 302])
            && $response->getHeaderLine('location');

        $isEmptyEmbed = !(
            $embed->title
            || $embed->description
            || $embed->image
            || $embed->code?->html
        );

        return $isRedirected && $isEmptyEmbed;
    }

    private function cleanIframe(?string $html): ?string
    {
        if (!$html || str_contains($html, 'wp-embedded-content')) {
            return null;
        }

        $dom = $this->parseXmlToDom($html);

        $videoElements = $dom->getElementsByTagName('video');
        $iframeElements = $dom->getElementsByTagName('iframe');

        foreach ($videoElements as $videoElement) {
            $sourceUrl = $videoElement->getAttribute('src');
            $sourceMimeType = $videoElement->getAttribute('type');

            if (
                ($sourceUrl && $this->videoManager->isVideoResource($sourceUrl))
                || ($sourceMimeType && VideoManager::isSupportedVideoMimeType($sourceMimeType))
            ) {
                continue; // supported video source, no need to check this one further
            }

            $isSupported = false;

            foreach ($videoElement->getElementsByTagName('source') as $sourceElement) {
                $sourceUrl = $sourceElement->getAttribute('src');
                $sourceMimeType = $sourceElement->getAttribute('type');

                if (
                    ($sourceUrl && $this->videoManager->isVideoResource($sourceUrl))
                    || ($sourceMimeType && VideoManager::isSupportedVideoMimeType($sourceMimeType))
                ) {
                    $isSupported = true;
                    break;
                }
            }

            if (!$isSupported) {
                return null;
            }
        }

        foreach ($iframeElements as $iframeElement) {
            $iframeSrc = $iframeElement->getAttribute('src');

            if (
                $iframeSrc
                && (
                    $this->videoManager->isVideoResource($iframeSrc)
                    || VideoManager::isStreamManifestUrl($iframeSrc)
                )
            ) {
                return null;
            }
        }

        return $html;
    }

    /**
     * This tries to find known locations of embed iframe URLs.
     */
    private function extractEmbedUrl(Extractor $embed): ?string
    {
        $embedHtml = $embed->getOEmbed()->html('html') ?: $embed->code?->html;
        if (null === $embedHtml) {
            return null;
        }

        $dom = $this->parseXmlToDom($embedHtml);

        $ret = null;
        foreach ($dom->getElementsByTagName('*') as $node) {
            /** @var \DOMElement $node */
            if ($node->hasAttribute('data-embed-url')) {
                $ret = $node->getAttribute('data-embed-url');
                break;
            }

            if ('iframe' === $node->tagName) {
                $url = $node->getAttribute('src');
                if (str_contains($url, '/embed')) {
                    $ret = $url;
                    break;
                }
            }

            if ('video' === $node->tagName || 'img' === $node->tagName) {
                $url = $node->getAttribute('src');
                if ($url && ($this->imageManager->isImageResource($url) || $this->videoManager->isVideoResource($url))) {
                    $ret = $url;
                    break;
                }
            }
        }

        if (null !== $ret) {
            // if the URL is relative, resolve it against the host of the embed source URL
            if (!parse_url($ret, PHP_URL_HOST)) {
                $baseUrl = $embed->getUri()->withPath('')->withQuery('');
                $ret = \strval(resolveUri($baseUrl, Http::new($ret)));
            }
        }

        return $ret;
    }

    /**
     * @psalm-suppress TaintedSSRF
     */
    private function checkUrlAllowsEmbedding(string $url): bool
    {
        try {
            $client = $this->httpClientFactory->getClient(clientOptions: ['max_redirects' => 2]);
            $resp = $client->request('GET', $url);

            // check response code; don't fail on server failures or forbidden as just the IP of this instance might be blocked
            $respCode = $resp->getStatusCode();
            if (200 !== $respCode) {
                return 403 === $respCode || 418 === $respCode || 420 === $respCode || 429 === $respCode || $respCode >= 500;
            }

            foreach ($resp->getHeaders() as $headerName => $headerValue) {
                if (0 === \count($headerValue)) {
                    continue;
                }
                if (0 === strcasecmp($headerName, 'X-Frame-Options')) {
                    return false;
                } elseif (0 === strcasecmp($headerName, 'Content-Security-Policy')) {
                    foreach ($headerValue as $csp) {
                        foreach (explode(';', $csp) as $directive) {
                            $directive = trim($directive);
                            if (str_starts_with($directive, 'frame-ancestors')) {
                                return false;
                            }
                        }
                    }
                }
            }

            return true;
        } catch (\Throwable) {
            // be optimistic
            return true;
        }
    }

    private function parseXmlToDom(string $src): \DOMDocument
    {
        $dom = new \DOMDocument();
        $usesInternalErrors = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">'.$src, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($usesInternalErrors);
        return $dom;
    }
}
