<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Entry;
use App\Entity\EntryComment;
use App\Entity\Post;
use App\Entity\PostComment;
use App\Factory\ActivityPub\EntryPageFactory;
use App\Factory\ActivityPub\GroupFactory;
use App\Factory\ActivityPub\PersonFactory;
use App\Factory\ActivityPub\TombstoneFactory;
use App\Factory\ImageFactory;
use App\Factory\MagazineFactory;
use App\Factory\WwwHttpClientFactory;
use App\Markdown\MarkdownConverter;
use App\MessageHandler\ActivityPub\Outbox\DeliverHandler;
use App\Repository\ActivityRepository;
use App\Repository\BookmarkListRepository;
use App\Repository\BookmarkRepository;
use App\Repository\ContentRepository;
use App\Repository\EntryCommentRepository;
use App\Repository\EntryRepository;
use App\Repository\ImageRepository;
use App\Repository\InstanceRepository;
use App\Repository\MagazineBanRepository;
use App\Repository\MagazineRepository;
use App\Repository\MagazineSubscriptionRepository;
use App\Repository\MessageRepository;
use App\Repository\NotificationRepository;
use App\Repository\PostCommentRepository;
use App\Repository\PostRepository;
use App\Repository\ReportRepository;
use App\Repository\SettingsRepository;
use App\Repository\SiteRepository;
use App\Repository\TagLinkRepository;
use App\Repository\TagRepository;
use App\Repository\UserFollowRepository;
use App\Repository\UserRepository;
use App\Service\ActivityPub\ActivityJsonBuilder;
use App\Service\ActivityPub\ApHttpClientInterface;
use App\Service\ActivityPub\Wrapper\CreateWrapper;
use App\Service\ActivityPub\Wrapper\LikeWrapper;
use App\Service\ActivityPubManager;
use App\Service\BadgeManager;
use App\Service\BookmarkManager;
use App\Service\CustomCssService;
use App\Service\DomainManager;
use App\Service\EntryCommentManager;
use App\Service\EntryManager;
use App\Service\FavouriteManager;
use App\Service\ImageManagerInterface;
use App\Service\InstanceManager;
use App\Service\MagazineManager;
use App\Service\MentionManager;
use App\Service\MessageManager;
use App\Service\NotificationManager;
use App\Service\PostCommentManager;
use App\Service\PostManager;
use App\Service\ProjectInfoService;
use App\Service\ReportManager;
use App\Service\SettingsManager;
use App\Service\TagManager;
use App\Service\UserManager;
use App\Service\VoteManager;
use App\Tests\Service\SharedMockHttpClient;
use App\Tests\Service\TestingApHttpClient;
use App\Tests\Service\TestingImageManager;
use App\Twig\Runtime\FormattingExtensionRuntime;
use App\Utils\SqlHelpers;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase as BaseWebTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Mime\MimeTypesInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

abstract class WebTestCase extends BaseWebTestCase
{
    use FactoryTrait;
    use OAuth2FlowTrait;
    use ValidationTrait;

    protected const PAGINATED_KEYS = ['items', 'pagination'];
    protected const PAGINATION_KEYS = ['count', 'currentPage', 'maxPage', 'perPage'];
    protected const CURSOR_PAGINATION_KEYS = ['currentCursor', 'currentCursor2', 'nextCursor', 'nextCursor2', 'previousCursor', 'previousCursor2', 'perPage'];
    protected const IMAGE_KEYS = ['filePath', 'sourceUrl', 'storageUrl', 'altText', 'width', 'height', 'blurHash'];
    protected const MESSAGE_RESPONSE_KEYS = ['messageId', 'threadId', 'sender', 'body', 'status', 'createdAt'];
    protected const USER_RESPONSE_KEYS = ['userId', 'username', 'about', 'avatar', 'cover', 'createdAt', 'followersCount', 'apId', 'apProfileId', 'isBot', 'isFollowedByUser', 'isFollowerOfUser', 'isBlockedByUser', 'isAdmin', 'isGlobalModerator', 'serverSoftware', 'serverSoftwareVersion', 'notificationStatus', 'reputationPoints', 'discoverable', 'indexable', 'title'];
    protected const USER_SMALL_RESPONSE_KEYS = ['userId', 'username', 'isBot', 'isFollowedByUser', 'isFollowerOfUser', 'isBlockedByUser', 'avatar', 'apId', 'apProfileId', 'createdAt', 'isAdmin', 'isGlobalModerator', 'discoverable', 'indexable', 'title'];
    protected const ENTRY_RESPONSE_KEYS = ['entryId', 'magazine', 'user', 'domain', 'title', 'url', 'image', 'body', 'lang', 'tags', 'badges', 'numComments', 'uv', 'dv', 'favourites', 'isFavourited', 'userVote', 'isOc', 'isAdult', 'isPinned', 'isLocked', 'createdAt', 'editedAt', 'lastActive', 'visibility', 'type', 'slug', 'apId', 'canAuthUserModerate', 'notificationStatus', 'bookmarks', 'crosspostedEntries', 'isAuthorModeratorInMagazine'];
    protected const ENTRY_COMMENT_RESPONSE_KEYS = ['commentId', 'magazine', 'user', 'entryId', 'parentId', 'rootId', 'image', 'body', 'lang', 'isAdult', 'uv', 'dv', 'favourites', 'isFavourited', 'userVote', 'visibility', 'apId', 'mentions', 'tags', 'createdAt', 'editedAt', 'lastActive', 'childCount', 'children', 'canAuthUserModerate', 'bookmarks', 'isAuthorModeratorInMagazine'];
    protected const POST_RESPONSE_KEYS = ['postId', 'user', 'magazine', 'image', 'body', 'lang', 'isAdult', 'isPinned', 'isLocked', 'comments', 'uv', 'dv', 'favourites', 'isFavourited', 'userVote', 'visibility', 'apId', 'tags', 'mentions', 'createdAt', 'editedAt', 'lastActive', 'slug', 'canAuthUserModerate', 'notificationStatus', 'bookmarks', 'isAuthorModeratorInMagazine'];
    protected const POST_COMMENT_RESPONSE_KEYS = ['commentId', 'user', 'magazine', 'postId', 'parentId', 'rootId', 'image', 'body', 'lang', 'isAdult', 'uv', 'dv', 'favourites', 'isFavourited', 'userVote', 'visibility', 'apId', 'mentions', 'tags', 'createdAt', 'editedAt', 'lastActive', 'childCount', 'children', 'canAuthUserModerate', 'bookmarks', 'isAuthorModeratorInMagazine'];
    protected const BAN_RESPONSE_KEYS = ['banId', 'reason', 'expired', 'expiredAt', 'bannedUser', 'bannedBy', 'magazine'];
    protected const LOG_ENTRY_KEYS = ['type', 'createdAt', 'magazine', 'moderator', 'subject'];
    protected const MAGAZINE_RESPONSE_KEYS = ['magazineId', 'owner', 'icon', 'banner', 'name', 'title', 'description', 'rules', 'subscriptionsCount', 'entryCount', 'entryCommentCount', 'postCount', 'postCommentCount', 'isAdult', 'isUserSubscribed', 'isBlockedByUser', 'tags', 'badges', 'moderators', 'apId', 'apProfileId', 'serverSoftware', 'serverSoftwareVersion', 'isPostingRestrictedToMods', 'localSubscribers', 'notificationStatus', 'discoverable', 'indexable'];
    protected const MAGAZINE_SMALL_RESPONSE_KEYS = ['magazineId', 'name', 'icon', 'banner', 'isUserSubscribed', 'isBlockedByUser', 'apId', 'apProfileId', 'discoverable', 'indexable'];
    protected const DOMAIN_RESPONSE_KEYS = ['domainId', 'name', 'entryCount', 'subscriptionsCount', 'isUserSubscribed', 'isBlockedByUser'];
    protected const array HASHTAG_RESPONSE_KEYS = ['tag', 'entryCount', 'entryCommentCount', 'postCount', 'postCommentCount', 'isBlockedByUser', 'isSubscribedByUser'];

    protected const KIBBY_PNG_URL_RESULT = 'a8/1c/a81cc2fea35eeb232cd28fcb109b3eb5a4e52c71bce95af6650d71876c1bcbb7.png';

    protected ArrayCollection $users;
    protected ArrayCollection $magazines;
    protected ArrayCollection $entries;
    protected ArrayCollection $hashtags;

    protected EntityManagerInterface $entityManager { get { return $this->getService(EntityManagerInterface::class); } }
    protected KernelBrowser $client;

    protected MagazineManager $magazineManager { get { return $this->getService(MagazineManager::class); } }
    protected UserManager $userManager { get { return $this->getService(UserManager::class); } }
    protected EntryManager $entryManager { get { return $this->getService(EntryManager::class); } }
    protected EntryCommentManager $entryCommentManager { get { return $this->getService(EntryCommentManager::class); } }
    protected PostManager $postManager { get { return $this->getService(PostManager::class); } }
    protected PostCommentManager $postCommentManager { get { return $this->getService(PostCommentManager::class); } }
    protected MessageManager $messageManager { get { return $this->getService(MessageManager::class); } }
    protected FavouriteManager $favouriteManager { get { return $this->getService(FavouriteManager::class); } }
    protected VoteManager $voteManager { get { return $this->getService(VoteManager::class); } }
    protected SettingsManager $settingsManager { get { return $this->getService(SettingsManager::class); } }
    protected DomainManager $domainManager { get { return $this->getService(DomainManager::class); } }
    protected TagManager $tagManager { get { return $this->getService(TagManager::class); } }
    protected ReportManager $reportManager { get { return $this->getService(ReportManager::class); } }
    protected BadgeManager $badgeManager { get { return $this->getService(BadgeManager::class); } }
    protected NotificationManager $notificationManager { get { return $this->getService(NotificationManager::class); } }
    protected MentionManager $mentionManager { get { return $this->getService(MentionManager::class); } }
    protected ActivityPubManager $activityPubManager { get { return $this->getService(ActivityPubManager::class); } }
    protected BookmarkManager $bookmarkManager { get { return $this->getService(BookmarkManager::class); } }
    protected MarkdownConverter $markdownConverter { get { return $this->getService(MarkdownConverter::class); } }
    protected InstanceManager $instanceManager { get { return $this->getService(InstanceManager::class); } }

    protected CustomCssService $customCssService { get { return $this->getService(CustomCssService::class); } }

    protected MagazineRepository $magazineRepository { get { return $this->getService(MagazineRepository::class); } }
    protected EntryRepository $entryRepository { get { return $this->getService(EntryRepository::class); } }
    protected EntryCommentRepository $entryCommentRepository { get { return $this->getService(EntryCommentRepository::class); } }
    protected PostRepository $postRepository { get { return $this->getService(PostRepository::class); } }
    protected PostCommentRepository $postCommentRepository { get { return $this->getService(PostCommentRepository::class); } }
    protected ImageRepository $imageRepository { get { return $this->getService(ImageRepository::class); } }
    protected MessageRepository $messageRepository { get { return $this->getService(MessageRepository::class); } }
    protected SiteRepository $siteRepository { get { return $this->getService(SiteRepository::class); } }
    protected NotificationRepository $notificationRepository { get { return $this->getService(NotificationRepository::class); } }
    protected ReportRepository $reportRepository { get { return $this->getService(ReportRepository::class); } }
    protected SettingsRepository $settingsRepository { get { return $this->getService(SettingsRepository::class); } }
    protected UserRepository $userRepository { get { return $this->getService(UserRepository::class); } }
    protected TagLinkRepository $tagLinkRepository { get { return $this->getService(TagLinkRepository::class); } }
    protected TagRepository $tagRepository { get { return $this->getService(TagRepository::class); } }
    protected BookmarkRepository $bookmarkRepository { get { return $this->getService(BookmarkRepository::class); } }
    protected BookmarkListRepository $bookmarkListRepository { get { return $this->getService(BookmarkListRepository::class); } }
    protected UserFollowRepository $userFollowRepository { get { return $this->getService(UserFollowRepository::class); } }
    protected MagazineSubscriptionRepository $magazineSubscriptionRepository { get { return $this->getService(MagazineSubscriptionRepository::class); } }
    protected ActivityRepository $activityRepository { get { return $this->getService(ActivityRepository::class); } }
    protected InstanceRepository $instanceRepository { get { return $this->getService(InstanceRepository::class); } }
    protected MagazineBanRepository $magazineBanRepository { get { return $this->getService(MagazineBanRepository::class); } }
    protected ContentRepository $contentRepository { get { return $this->getService(ContentRepository::class); } }

    protected ImageFactory $imageFactory { get { return $this->getService(ImageFactory::class); } }
    protected MagazineFactory $magazineFactory { get { return $this->getService(MagazineFactory::class); } }
    protected TombstoneFactory $tombstoneFactory { get { return $this->getService(TombstoneFactory::class); } }
    protected PersonFactory $personFactory { get { return $this->getService(PersonFactory::class); } }
    protected GroupFactory $groupFactory { get { return $this->getService(GroupFactory::class); } }
    protected EntryPageFactory $pageFactory { get { return $this->getService(EntryPageFactory::class); } }
    protected TestingApHttpClient $testingApHttpClient;
    protected TestingImageManager $imageManager;
    protected SharedMockHttpClient $mockWwwHttpClient;

    protected CreateWrapper $createWrapper { get { return $this->getService(CreateWrapper::class); } }
    protected LikeWrapper $likeWrapper { get { return $this->getService(LikeWrapper::class); } }

    protected UrlGeneratorInterface $urlGenerator { get { return $this->getService(UrlGeneratorInterface::class); } }
    protected TranslatorInterface $translator { get { return $this->getService(TranslatorInterface::class); } }
    protected EventDispatcherInterface $eventDispatcher { get { return $this->getService(EventDispatcherInterface::class); } }
    protected RequestStack $requestStack { get { return $this->getService(RequestStack::class); } }
    protected LoggerInterface $logger { get { return $this->getService(LoggerInterface::class); } }
    protected ProjectInfoService $projectInfoService { get { return $this->getService(ProjectInfoService::class); } }
    protected RouterInterface $router { get { return $this->getService(RouterInterface::class); } }
    protected MessageBusInterface $bus { get { return $this->getService(MessageBusInterface::class); } }
    protected ActivityJsonBuilder $activityJsonBuilder { get { return $this->getService(ActivityJsonBuilder::class); } }
    protected Security $security { get { return $this->getService(Security::class); } }

    protected SqlHelpers $sqlHelpers { get { return $this->getService(SqlHelpers::class); } }

    protected DeliverHandler $deliverHandler { get { return $this->getService(DeliverHandler::class); } }

    protected string $kibbyPath;
    protected string $imageUploadTmpDir;

    public function setUp(): void
    {
        $this->users = new ArrayCollection();
        $this->magazines = new ArrayCollection();
        $this->entries = new ArrayCollection();
        $this->hashtags = new ArrayCollection();

        $this->kibbyPath = \dirname(__FILE__).'/assets/kibby_emoji.png';
        $this->imageUploadTmpDir = \dirname($this->kibbyPath).'/copy/';

        $this->client = static::createClient();
        $this->client->setServerParameter('HTTP_HOST', self::getContainer()->getParameter('kbin_domain'));

        $this->testingApHttpClient = new TestingApHttpClient();
        self::getContainer()->set(ApHttpClientInterface::class, $this->testingApHttpClient);

        $this->mockWwwHttpClient = new SharedMockHttpClient();
        $httpClientFactory = new WwwHttpClientFactory($this->mockWwwHttpClient, ['kbin.test' => '127.0.100.1']);
        self::getContainer()->set(WwwHttpClientFactory::class, $httpClientFactory);

        $this->imageManager = new TestingImageManager(
            self::getContainer()->getParameter('kbin_storage_url'),
            $this->getService(Filesystem::class),
            $this->getService(MimeTypesInterface::class),
            $this->getService(ValidatorInterface::class),
            $this->getService(LoggerInterface::class),
            self::getContainer()->get('monolog.logger.extended_error'),
            $this->getService(SettingsManager::class),
            $this->getService(FormattingExtensionRuntime::class),
            self::getContainer()->getParameter('mbin_image_compression_quality'),
            $this->getService(CacheManager::class),
            $this->getService(EntityManagerInterface::class),
            $this->getService(CacheInterface::class),
            $this->getService(WwwHttpClientFactory::class),
        );
        $this->imageManager->setKibbyPath($this->kibbyPath);
        self::getContainer()->set(ImageManagerInterface::class, $this->imageManager);

        // clear all cache before every test
        $app = new Application($this->client->getKernel());
        $command = $app->get('cache:pool:clear');
        $tester = new CommandTester($command);
        $tester->execute(['--all' => '1']);
    }

    /**
     * @template T
     *
     * @param class-string<T> $className
     *
     * @return T
     */
    protected function getService(string $className)
    {
        return $this->getContainer()->get($className);
    }

    public static function getJsonResponse(KernelBrowser $client): array
    {
        $response = $client->getResponse();
        self::assertJson($response->getContent());

        return json_decode($response->getContent(), associative: true);
    }

    /**
     * Checks that all values in array $keys are present as keys in array $value, and that no additional keys are included.
     */
    public static function assertArrayKeysMatch(array $keys, array $value, string $message = ''): void
    {
        $flipped = array_flip($keys);
        $difference = array_diff_key($value, $flipped);
        $diffString = json_encode(array_keys($difference));
        self::assertEmpty($difference, $message ? $message : "Extra keys were found in the provided array: $diffString");
        $intersect = array_intersect_key($value, $flipped);
        self::assertCount(\count($flipped), $intersect, $message);
    }

    public static function assertNotReached(string $message = 'This branch should never happen'): void
    {
        self::assertFalse(true, $message);
    }

    public static function removeTimeElements(string $content): string
    {
        $pattern = '/<time[ \w="\n-:]*>[\w \n]+<\/time>/m';

        return preg_replace($pattern, '', $content);
    }

    public function setContentTime(Entry|EntryComment|Post|PostComment $subject, Entry|EntryComment|Post|PostComment $reference, int $seconds): void
    {
        $subject->createdAt = $reference->getCreatedAt()->add(\DateInterval::createFromDateString($seconds.' seconds'));
        $subject->lastBoostedAt = $subject->createdAt;
        $this->entityManager->persist($subject);
        $this->entityManager->flush();
    }

    protected function tearDown(): void
    {
        $entityManager = $this->entityManager;

        parent::tearDown();

        if ($entityManager->isOpen()) {
            $entityManager->close();
        }
    }
}
