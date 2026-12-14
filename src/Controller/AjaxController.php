<?php

declare(strict_types=1);

namespace App\Controller;

use App\DTO\UserNoteDto;
use App\Entity\Entry;
use App\Entity\EntryComment;
use App\Entity\Post;
use App\Entity\PostComment;
use App\Entity\User;
use App\Entity\UserPushSubscription;
use App\Form\UserNoteType;
use App\Markdown\MarkdownConverter;
use App\PageView\PostCommentPageView;
use App\Payloads\MarkdownPreviewPayload;
use App\Payloads\NotificationsCountResponsePayload;
use App\Payloads\PushNotification;
use App\Payloads\RegisterPushRequestPayload;
use App\Payloads\TestPushRequestPayload;
use App\Payloads\UnRegisterPushRequestPayload;
use App\Repository\Criteria;
use App\Repository\EntryRepository;
use App\Repository\PostCommentRepository;
use App\Repository\UserPushSubscriptionRepository;
use App\Repository\UserRepository;
use App\Service\EmbedService;
use App\Service\Notification\UserPushSubscriptionManager;
use App\Service\SettingsManager;
use App\Service\UserNoteManager;
use App\Utils\GeneralUtil;
use App\Utils\Polyfills;
use App\Utils\UrlUtils;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Emoji\EmojiTransliterator;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class AjaxController extends AbstractController
{
    public function __construct(
        private readonly UserPushSubscriptionRepository $repository,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
        #[WithMonologChannel('extended_error')]
        protected readonly LoggerInterface $loggerEx,
        private readonly UserPushSubscriptionManager $pushSubscriptionManager,
        private readonly EmbedService $embedService,
        private readonly TranslatorInterface $translator,
        private readonly SettingsManager $settingsManager,
        private readonly Security $security,
    ) {
    }

    public function fetchTitle(Request $request): JsonResponse
    {
        $url = json_decode($request->getContent())->url;
        $embed = $this->embedService->fetch($url);

        return new JsonResponse(
            [
                'title' => $embed->title,
                'description' => $embed->description,
                'image' => $embed->image,
            ]
        );
    }

    public function fetchDuplicates(EntryRepository $repository, Request $request): JsonResponse
    {
        $url = json_decode($request->getContent())->url;
        $entries = $repository->findBy(['url' => $url]);

        return new JsonResponse(
            [
                'total' => \count($entries),
                'html' => $this->renderView('entry/_list.html.twig', ['entries' => $entries]),
            ]
        );
    }

    /**
     * Returns an embedded objects html value, to be used for front-end insertion.
     */
    public function fetchEmbed(Request $request): JsonResponse
    {
        $srcUrl = Polyfills::requestParam($request, 'url');
        $data = $this->embedService->fetch($srcUrl);
        // only wrap embed link for image embed as it doesn't make much sense for any other type for embed
        if (!$data->synthetic && null === $data->embedUrl && (null === $data->html || '' === $data->html)) {
            $html = '';
        } elseif (!$data->isValid() && null === $data->embedUrl) {
            if ($data->synthetic) {
                // just return the generated placeholder
                $html = $data->html;
            } else {
                // embed was empty
                $this->logger->warning('[AjaxController::fetchEmbed] Embed for {url} was loaded but had no content', ['url' => $srcUrl]);
                $html = $this->embedService->createFallbackEmbed($srcUrl)->html;
            }
        } elseif ($data->isImageUrl() || $data->isVideoUrl()) {
            $text = $data->html;
            if (null === $text || '' === $text) {
                $text = $this->translator->trans('original_image');
            }
            $html = \sprintf(
                '<a href="%s" class="embed-link">%s</a>',
                $data->url,
                $text
            );
        } elseif (null !== $data->html || null !== $data->embedUrl || $data->pageAllowsIfameEmbeds) {
            $useEmbedUrl = true; // servers might have not configured their CORS correct, so it might be better to not use the URL

            if ($host = parse_url($data->url ?? $data->embedUrl ?? $srcUrl, PHP_URL_HOST)) {
                $title = 'embedded link preview of '.$host;
            } else {
                $title = 'embedded link preview';
            }

            // we don't have to check $srcUrl if it is malicious, as EmbedService already does that
            $frame = $this->renderView('ajax/embed_iframe.html.twig', [
                'embedUrl' => $useEmbedUrl ? $data->embedUrl : null,
                'embedHtml' => $data->html,
                'orgUrl' => $srcUrl,
                'title' => $title,
                'width' => GeneralUtil::intBound($data->width, 160, 980, 520),
                'height' => GeneralUtil::intBound($data->height, 120, 480, 250),
            ]);
            $html = str_replace('\n', '', $frame);
        } else {
            // website seems to not want to be embedded
            $html = \sprintf('<div><!-- nothing to embed for %s --></div>', htmlspecialchars($srcUrl));
        }

        return new JsonResponse(
            [
                'html' => \sprintf('<div class="preview">%s</div>', $html),
            ]
        );
    }

    public function fetchEntry(#[MapEntity(id: 'id')] Entry $entry, Request $request): JsonResponse
    {
        return new JsonResponse(
            [
                'html' => $this->renderView(
                    'ajax/component.html.twig',
                    [
                        'component' => 'entry',
                        'attributes' => [
                            'entry' => $entry,
                        ],
                    ]
                ),
            ]
        );
    }

    public function fetchEntryComment(#[MapEntity(id: 'id')] EntryComment $comment): JsonResponse
    {
        return new JsonResponse(
            [
                'html' => $this->renderView(
                    'ajax/component.html.twig',
                    [
                        'component' => 'entry_comment',
                        'attributes' => [
                            'comment' => $comment,
                            'showEntryTitle' => false,
                            'showMagazineName' => false,
                        ],
                    ]
                ),
            ]
        );
    }

    public function fetchPost(#[MapEntity(id: 'id')] Post $post): JsonResponse
    {
        return new JsonResponse(
            [
                'html' => $this->renderView(
                    'ajax/component.html.twig',
                    [
                        'component' => 'post',
                        'attributes' => [
                            'post' => $post,
                        ],
                    ]
                ),
            ]
        );
    }

    public function fetchPostComment(#[MapEntity(id: 'id')] PostComment $comment): JsonResponse
    {
        return new JsonResponse(
            [
                'html' => $this->renderView(
                    'ajax/component.html.twig',
                    [
                        'component' => 'post_comment',
                        'attributes' => [
                            'comment' => $comment,
                        ],
                    ]
                ),
            ]
        );
    }

    public function fetchPostComments(#[MapEntity(id: 'id')] Post $post, PostCommentRepository $repository): JsonResponse
    {
        $criteria = new PostCommentPageView(1, $this->security);
        $criteria->post = $post;
        $criteria->sortOption = Criteria::SORT_OLD;
        $criteria->perPage = 500;

        $comments = $repository->findByCriteria($criteria);

        return new JsonResponse(
            [
                'html' => $this->renderView(
                    'post/comment/_preview.html.twig',
                    ['comments' => $comments, 'post' => $post, 'criteria' => $criteria]
                ),
            ]
        );
    }

    public function fetchOnline(
        string $topic,
        string $mercurePublicUrl,
        string $mercureSubscriptionsToken,
        HttpClientInterface $httpClient,
        CacheInterface $cache,
    ): JsonResponse {
        $mercureSubsUrl = $mercurePublicUrl.'/subscriptions/';
        $mercureUrl = $mercureSubsUrl.$topic;
        if (!UrlUtils::checkUrlSubpathNotAscending($mercureSubsUrl, $topic)) {
            throw new BadRequestException('Mercure topic is malformed');
        }

        $resp = $httpClient->request('GET', $mercureUrl, [
            'auth_bearer' => $mercureSubscriptionsToken,
        ]);

        // @todo cloudflare bug
        $online = $cache->get($topic, function (ItemInterface $item) use ($resp) {
            $item->expiresAfter(45);

            return \count($resp->toArray()['subscriptions']) + 1;
        });

        return new JsonResponse([
            'online' => $online,
        ]);
    }

    public function fetchUserPopup(#[MapEntity(mapping: ['username' => 'username'])] User $user, UserNoteManager $manager): JsonResponse
    {
        if ($this->getUser()) {
            $dto = $manager->createDto($this->getUserOrThrow(), $user);
        } else {
            $dto = new UserNoteDto();
            $dto->target = $user;
        }

        $form = $this->createForm(UserNoteType::class, $dto, [
            'action' => $this->generateUrl('user_note', ['username' => $dto->target->username]),
        ]);

        return new JsonResponse([
            'html' => $this->renderView('user/_user_popover.html.twig', ['user' => $user, 'form' => $form->createView()]
            ),
        ]);
    }

    public function fetchUsersSuggestions(string $username, Request $request, UserRepository $repository): JsonResponse
    {
        return new JsonResponse(
            [
                'html' => $this->renderView(
                    'search/general/_user_suggestion.html.twig',
                    [
                        'users' => $repository->findUsersSuggestions(ltrim($username, '@')),
                    ]
                ),
            ]
        );
    }

    public function fetchEmojiSuggestions(#[MapQueryParameter] string $query): JsonResponse
    {
        $trans = EmojiTransliterator::create('text-emoji');
        $class = new \ReflectionClass($trans);
        $emojis = $class->getProperty('map')->getValue($trans);
        $codes = array_keys($emojis);
        $matches = array_filter($codes, fn ($emoji) => str_contains($emoji, $query));
        $results = array_map(function ($code) use ($emojis) {
            $std = new \stdClass();
            $std->shortCode = $code;
            $std->emoji = $emojis[$code];

            return $std;
        }, $matches);

        return new JsonResponse(
            [
                'html' => $this->renderView(
                    'search/_emoji_suggestion.html.twig',
                    [
                        'emojis' => \array_slice($results, 0, 5),
                    ]
                ),
            ]
        );
    }

    #[IsGranted('ROLE_USER')]
    public function fetchNotificationsCount(): JsonResponse
    {
        $user = $this->getUserOrThrow();

        return new JsonResponse(new NotificationsCountResponsePayload($user->countNewNotifications(), $user->countNewMessages()));
    }

    public function registerPushNotifications(#[MapRequestPayload] RegisterPushRequestPayload $payload): JsonResponse
    {
        $user = $this->getUserOrThrow();
        $pushSubscription = $this->repository->findOneBy(['apiToken' => null, 'deviceKey' => $payload->deviceKey, 'user' => $user]);
        if (!$pushSubscription) {
            $pushSubscription = new UserPushSubscription($user, $payload->endpoint, $payload->contentPublicKey, $payload->serverKey, []);
            $pushSubscription->deviceKey = $payload->deviceKey;
            $pushSubscription->locale = $this->settingsManager->getLocale();
        } else {
            $pushSubscription->endpoint = $payload->endpoint;
            $pushSubscription->serverAuthKey = $payload->serverKey;
            $pushSubscription->contentEncryptionPublicKey = $payload->contentPublicKey;
        }
        $this->entityManager->persist($pushSubscription);
        $this->entityManager->flush();

        try {
            $testNotification = new PushNotification(null, '', $this->translator->trans('test_push_message', locale: $pushSubscription->locale));
            $this->pushSubscriptionManager->sendTextToUser($user, $testNotification, specificDeviceKey: $payload->deviceKey);

            return new JsonResponse();
        } catch (\ErrorException $e) {
            $this->logger->error('[AjaxController::registerPushNotifications] Could not send push test after registration for user {user_id} ({exception_type})', ['user_id' => $user->getId(), 'exception_type' => $e::class]);
            $this->loggerEx->error('[AjaxController::registerPushNotifications] exception message: {msg}', ['msg' => $e->getMessage(), 'exception' => $e]);

            return new JsonResponse(status: 500);
        }
    }

    public function unregisterPushNotifications(#[MapRequestPayload] UnRegisterPushRequestPayload $payload): JsonResponse
    {
        $userId = null;
        try {
            $conn = $this->entityManager->getConnection();
            $stmt = $conn->prepare('DELETE FROM user_push_subscription WHERE user_id = :user AND device_key = :device');
            $userId = $this->getUserOrThrow()->getId();
            $stmt->bindValue('user', $userId, ParameterType::INTEGER);
            $stmt->bindValue('device', $payload->deviceKey, ParameterType::STRING);
            $stmt->executeQuery();

            return new JsonResponse();
        } catch (\Exception $e) {
            $message = '[AjaxController::unregisterPushNotifications] Could not delete push subscription';
            if (null !== $userId) {
                $message .= ' for user {user_id}';
            }
            $this->logger->error($message.' ({exception_type})', ['user_id' => $userId, 'exception_type' => $e::class]);
            $this->loggerEx->error('[AjaxController::unregisterPushNotifications] exception message: {msg}', ['msg' => $e->getMessage(), 'exception' => $e]);

            return new JsonResponse(status: 500);
        }
    }

    public function testPushNotification(#[MapRequestPayload] TestPushRequestPayload $payload): JsonResponse
    {
        $user = $this->getUserOrThrow();
        try {
            $this->pushSubscriptionManager->sendTextToUser($user, new PushNotification(null, '', $this->translator->trans('test_push_message')), specificDeviceKey: $payload->deviceKey);

            return new JsonResponse();
        } catch (\ErrorException $e) {
            $this->logger->error('[AjaxController::testPushNotification] Could not send push test for user {user_id} ({exception_type})', ['user_id' => $user->getId(), 'exception_type' => $e::class]);
            $this->loggerEx->error('[AjaxController::testPushNotification] exception message: {msg}', ['msg' => $e->getMessage(), 'exception' => $e]);

            return new JsonResponse(status: 500);
        }
    }

    #[Route('/ajax/preview_markdown', name: 'app_markdown_preview', methods: 'post')]
    #[IsGranted('ROLE_USER')]
    public function previewMarkdown(
        MarkdownConverter $markdownConverter,
        #[MapRequestPayload] MarkdownPreviewPayload $payload,
        RateLimiterFactoryInterface $markdownPreviewLimiter,
    ): Response {
        $limiter = $markdownPreviewLimiter->create($this->getUserOrThrow()->getUserIdentifier());
        if (!$limiter->consume()->isAccepted()) {
            throw new TooManyRequestsHttpException();
        }

        $compiled = $markdownConverter->convertToHtml($payload->markdown);

        return new JsonResponse(['html' => $compiled]);
    }
}
