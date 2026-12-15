<?php

declare(strict_types=1);

namespace App\MessageHandler\ActivityPub\Inbox;

use App\Entity\Entry;
use App\Entity\EntryComment;
use App\Entity\Post;
use App\Entity\PostComment;
use App\Entity\User;
use App\Exception\EntryLockedException;
use App\Exception\InstanceBannedException;
use App\Exception\InvalidApPostException;
use App\Exception\InvalidPollChoiceException;
use App\Exception\InvalidWebfingerException;
use App\Exception\PollHasEndedException;
use App\Exception\PostingRestrictedException;
use App\Exception\PostLockedException;
use App\Exception\TagBannedException;
use App\Exception\UserBannedException;
use App\Exception\UserBlockedException;
use App\Exception\UserDeletedException;
use App\Message\ActivityPub\Inbox\ChainActivityMessage;
use App\Message\ActivityPub\Inbox\CreateMessage;
use App\Message\ActivityPub\Outbox\AnnounceMessage;
use App\Message\Contracts\MessageInterface;
use App\MessageHandler\MbinMessageHandler;
use App\Repository\ActivityRepository;
use App\Repository\ApActivityRepository;
use App\Service\ActivityPub\Note;
use App\Service\ActivityPub\Page;
use App\Service\MessageManager;
use App\Utils\JsonldUtils;
use App\Utils\LogContext;
use App\Utils\UrlUtils;
use Doctrine\DBAL\Exception;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Cache\CacheInterface;

#[AsMessageHandler]
class CreateHandler extends MbinMessageHandler
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly KernelInterface $kernel,
        private readonly Note $note,
        private readonly Page $page,
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
        private readonly MessageManager $messageManager,
        private readonly ActivityRepository $activityRepository,
        private readonly ApActivityRepository $repository,
        private readonly CacheInterface $cache,
    ) {
        parent::__construct($this->entityManager, $this->kernel);
    }

    /**
     * @throws \Exception
     */
    public function __invoke(CreateMessage $message): void
    {
        $this->workWrapper($message);
    }

    #[\Override]
    public function doWork(MessageInterface $message): void
    {
        if (!($message instanceof CreateMessage)) {
            throw new \LogicException("CreateHandler called, but is wasn\'t a CreateMessage. Type: ".\get_class($message));
        }
        $object = $message->payload;
        $objectType = $object['type'] ?? null;
        $stickyIt = $message->stickyIt;
        $this->logger->debug('[CreateHandler::doWork] Handling federation Create for {object_type} {object_id}', [
            'object_type' => LogContext::type($object['type'] ?? null) ?? 'unknown',
            'object_id' => LogContext::identifier($object['id'] ?? null) ?? 'with unknown ID',
        ]);
        $entryTypes = ['Page', 'Article', 'Video'];
        $postTypes = ['Question', 'Note'];

        try {
            if ('ChatMessage' === $objectType) {
                $this->handlePrivateMessage($object);
            } elseif ('Question' === $object['type']) {
                if (isset($object['name'])) {
                    $this->handlePage($object, $stickyIt, $message->fullCreatePayload);
                } else {
                    $this->handleChain($object, $stickyIt, $message->fullCreatePayload);
                }
                $this->invalidateTagsOfId($object['id']);
            } elseif (\in_array($object['type'], $postTypes, true)) {
                $this->handleChain($object, $stickyIt, $message->fullCreatePayload);
                $this->invalidateTagsOfId($object['id']);
            } elseif (\in_array($object['type'], $entryTypes, true)) {
                $this->handlePage($object, $stickyIt, $message->fullCreatePayload);
                $this->invalidateTagsOfId($object['id']);
            } else {
                $this->logger->warning('[CreateHandler::doWork] Skipped federation Create for {object_id}: unsupported type {object_type}', [
                    'object_type' => LogContext::type($object['type'] ?? null) ?? 'unknown',
                    'object_id' => LogContext::identifier($object['id'] ?? null) ?? 'unknown object',
                ]);
            }
        } catch (UserBannedException) {
            $this->logger->info('[CreateHandler::doWork] Did not create the post, because the user is banned');
        } catch (UserDeletedException) {
            $this->logger->info('[CreateHandler::doWork] Did not create the post, because the user is deleted');
        } catch (TagBannedException) {
            $this->logger->info('[CreateHandler::doWork] Did not create the post, because one of the used tags is banned');
        } catch (PostingRestrictedException $e) {
            if ($e->actor instanceof User) {
                $username = $e->actor->getUsername();
            } else {
                $username = $e->actor->name;
            }
            $this->logger->info('[CreateHandler::doWork] Did not create the post, because the magazine {m} restricts posting to mods and {u} is not a mod', ['m' => $e->magazine, 'u' => $username]);
        } catch (InstanceBannedException $e) {
            $this->logger->info('[CreateHandler::doWork] Did not create the post, because the user\'s instance is banned');
        } catch (UserBlockedException $e) {
            $this->logger->info('[CreateHandler::doWork] Did not create the message, because the user is blocked by one of the receivers');
        } catch (EntryLockedException|PostLockedException) {
            $this->logger->info('[CreateHandler::doWork] Did not create the comment, because the entry/post is locked');
        } catch (PollHasEndedException) {
            $this->logger->info('[CreateHandler::doWork] Did not create the vote ({vId}), because the poll ({pId}) has already ended', ['vId' => $object['id'], 'pId' => $object['inReplyTo']]);
        } catch (InvalidPollChoiceException $ex) {
            $this->logger->info('[CreateHandler::doWork] Did not create the poll vote ({vId}), because the choice "{choice}" does not exist', ['vId' => $object['id'], 'choice' => $ex->pollChoice]);
        }
    }

    /**
     * @throws TagBannedException
     * @throws UserBannedException
     * @throws UserDeletedException
     * @throws InstanceBannedException
     * @throws EntryLockedException
     * @throws PostLockedException
     * @throws PollHasEndedException
     * @throws InvalidPollChoiceException
     */
    private function handleChain(array $object, bool $stickyIt, ?array $fullCreatePayload): void
    {
        if (isset($object['inReplyTo']) && $object['inReplyTo']) {
            $existed = $this->repository->findByObjectId(JsonldUtils::getApId($object['inReplyTo']));
            if (!$existed) {
                $this->bus->dispatch(new ChainActivityMessage([$object]));

                return;
            }
        }

        $note = $this->note->create($object, stickyIt: $stickyIt);
        if ($note instanceof EntryComment || $note instanceof Post || $note instanceof PostComment) {
            if (null !== $note->apId and null === $note->magazine->apId and 'random' !== $note->magazine->name) {
                $createActivity = $this->activityRepository->findFirstActivitiesByTypeAndObject('Create', $note);
                if (null === $createActivity) {
                    if (null !== $fullCreatePayload) {
                        $this->activityRepository->createForRemoteActivity($fullCreatePayload, $note);
                    } else {
                        $this->logger->warning('[CreateHandler::handleChain] Remote Create activity missing for object {object_id} in magazine {magazine_id}', [
                            'object_id' => LogContext::identifier($note->apId) ?? 'with unknown ID',
                            'magazine_id' => $note->magazine->getId(),
                        ]);
                    }
                }
                // local magazine, but remote post. Random magazine is ignored, as it should not be federated at all
                $this->bus->dispatch(new AnnounceMessage(null, $note->magazine->getId(), $note->getId(), \get_class($note)));
            }
        }
    }

    /**
     * @throws \Exception
     * @throws UserBannedException
     * @throws UserDeletedException
     * @throws TagBannedException
     * @throws PostingRestrictedException
     * @throws InstanceBannedException
     */
    private function handlePage(array $object, bool $stickyIt, ?array $createPayload): void
    {
        $page = $this->page->create($object, stickyIt: $stickyIt);
        if ($page instanceof Entry) {
            if (null !== $page->apId and null === $page->magazine->apId and 'random' !== $page->magazine->name) {
                $createActivity = $this->activityRepository->findFirstActivitiesByTypeAndObject('Create', $page);
                if (null === $createActivity) {
                    if (null !== $createPayload) {
                        $this->activityRepository->createForRemoteActivity($createPayload, $page);
                    } else {
                        $this->logger->warning('[CreateHandler::handlePage] Remote Create activity missing for object {object_id} in magazine {magazine_id}', [
                            'object_id' => LogContext::identifier($page->apId) ?? 'with unknown ID',
                            'magazine_id' => $page->magazine->getId(),
                        ]);
                    }
                }
                // local magazine, but remote post. Random magazine is ignored, as it should not be federated at all
                $this->bus->dispatch(new AnnounceMessage(null, $page->magazine->getId(), $page->getId(), \get_class($page)));
            }
        }
    }

    /**
     * @throws InvalidApPostException
     * @throws InvalidArgumentException
     * @throws UserDeletedException
     * @throws InvalidWebfingerException
     * @throws Exception
     */
    private function handlePrivateMessage(array $object): void
    {
        $this->messageManager->createMessage($object);
    }

    private function handlePrivateMentions(): void
    {
        // TODO implement private mentions
    }

    private function invalidateTagsOfId(string $id): void
    {
        if (method_exists($this->cache, 'invalidateTags')) {
            // clear markdown renders that are tagged with the id
            $tag = UrlUtils::getCacheKeyForMarkdownUrl($id);
            $this->cache->invalidateTags([$tag]);
            $this->logger->debug('cleared cached items with tag {t}', ['t' => $tag]);
        }
    }
}
