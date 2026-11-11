<?php

declare(strict_types=1);

namespace App\Service\ActivityPub;

use App\DTO\EntryCommentDto;
use App\DTO\PostCommentDto;
use App\DTO\PostDto;
use App\Entity\Contracts\ActivityPubActivityInterface;
use App\Entity\Entry;
use App\Entity\EntryComment;
use App\Entity\Magazine;
use App\Entity\Poll;
use App\Entity\PollVote;
use App\Entity\Post;
use App\Entity\PostComment;
use App\Entity\User;
use App\Exception\EntryLockedException;
use App\Exception\InstanceBannedException;
use App\Exception\InvalidApObjectException;
use App\Exception\InvalidApPostException;
use App\Exception\InvalidPollChoiceException;
use App\Exception\InvalidWebfingerException;
use App\Exception\PollHasEndedException;
use App\Exception\PostLockedException;
use App\Exception\TagBannedException;
use App\Exception\UserBannedException;
use App\Exception\UserDeletedException;
use App\Factory\ImageFactory;
use App\Repository\ApActivityRepository;
use App\Service\ActivityPubManager;
use App\Service\EntryCommentManager;
use App\Service\PollManager;
use App\Service\PostCommentManager;
use App\Service\PostManager;
use App\Service\SettingsManager;
use App\Utils\JsonldUtils;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\ORMException;
use Psr\Cache\InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

class Note extends ActivityPubContent
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ApActivityRepository $repository,
        private readonly PostManager $postManager,
        private readonly EntryCommentManager $entryCommentManager,
        private readonly PostCommentManager $postCommentManager,
        private readonly ActivityPubManager $activityPubManager,
        private readonly EntityManagerInterface $entityManager,
        private readonly SettingsManager $settingsManager,
        private readonly ImageFactory $imageFactory,
        private readonly ApObjectExtractor $objectExtractor,
        private readonly PollManager $pollManager,
    ) {
    }

    /**
     * @throws TagBannedException
     * @throws UserBannedException
     * @throws UserDeletedException
     * @throws InstanceBannedException
     * @throws EntryLockedException
     * @throws PostLockedException
     * @throws InvalidApObjectException
     * @throws PollHasEndedException
     * @throws InvalidPollChoiceException
     * @throws \Exception
     */
    public function create(array $object, ?array $root = null, bool $stickyIt = false): EntryComment|PostComment|Post|PollVote
    {
        // First try to find the activity object in the database
        $current = $this->repository->findByObjectId($object['id']);
        if ($current) {
            $existing = $this->entityManager->getRepository($current['type'])->find((int) $current['id']);
            if (!($existing instanceof EntryComment) && !($existing instanceof PostComment) && !($existing instanceof Post)) {
                throw new InvalidApObjectException('[Note::create()] expected a Note type but DB contained '.\get_class($existing).' (the ID is likely not unique)', $object);
            }
            return $existing;
        }
        if ($this->settingsManager->isBannedInstance($object['id'])) {
            throw new InstanceBannedException();
        }

        if (\is_string($object['to'])) {
            $object['to'] = [$object['to']];
        }

        if (!isset($object['cc'])) {
            $object['cc'] = [];
        } elseif (\is_string($object['cc'])) {
            $object['cc'] = [$object['cc']];
        }

        if (isset($object['inReplyTo']) && $replyTo = $object['inReplyTo']) {
            // Create post or entry comment
            $replyTo = JsonldUtils::getApId($replyTo);
            $parentObjectId = $this->repository->findByObjectId($replyTo);
            $parent = $this->entityManager->getRepository($parentObjectId['type'])->find((int) $parentObjectId['id']);

            if (isset($object['name'])) {
                if ($parent instanceof Entry || $parent instanceof EntryComment || $parent instanceof Post || $parent instanceof PostComment) {
                    if ($parent->poll) {
                        if ($parent->poll->findChoice($object['name'])) {
                            return $this->voteOnPoll($parent->poll, $parent, $object);
                        } else {
                            throw new InvalidPollChoiceException($object['name'], $parent->poll->getId());
                        }
                    }
                }
            }

            if ($parent instanceof Entry) {
                $root = $parent;

                return $this->createEntryComment($object, $parent, $root);
            } elseif ($parent instanceof EntryComment) {
                $root = $parent->entry;

                return $this->createEntryComment($object, $parent, $root);
            } elseif ($parent instanceof Post) {
                $root = $parent;

                return $this->createPostComment($object, $parent, $root);
            } elseif ($parent instanceof PostComment) {
                $root = $parent->post;

                return $this->createPostComment($object, $parent, $root);
            } else {
                throw new \LogicException(\get_class($parent).' is not a valid parent');
            }
        }

        return $this->createPost($object, $stickyIt);
    }

    /**
     * @throws TagBannedException
     * @throws UserBannedException
     * @throws UserDeletedException
     * @throws EntryLockedException
     * @throws \Exception
     */
    private function createEntryComment(array $object, ActivityPubActivityInterface $parent, ?ActivityPubActivityInterface $root = null): EntryComment
    {
        $dto = new EntryCommentDto();
        if ($parent instanceof EntryComment) {
            $dto->parent = $parent;
            $dto->root = $parent->root ?? $parent;
        }

        $dto->entry = $root;
        $dto->apId = $object['id'];

        if (
            isset($object['attachment'])
            && $image = $this->activityPubManager->handleImages($object['attachment'])
        ) {
            $dto->image = $this->imageFactory->createDto($image);
        }

        $actor = $this->activityPubManager->findActorOrCreate($object['attributedTo']);
        if ($actor instanceof User) {
            if ($actor->isBanned) {
                throw new UserBannedException();
            }
            if ($actor->isDeleted || $actor->isSoftDeleted() || $actor->isTrashed()) {
                throw new UserDeletedException();
            }
            $dto->body = $this->objectExtractor->getMarkdownBody($object);
            if ($media = $this->objectExtractor->getExternalMediaBody($object, $dto->image)) {
                $dto->body .= $media;
            }

            $dto->visibility = $this->getVisibility($object, $actor);
            $this->handleDate($dto, $object['published']);
            if (isset($object['sensitive'])) {
                $this->handleSensitiveMedia($dto, $object['sensitive']);
            }

            if (!empty($object['language'])) {
                $dto->lang = $object['language']['identifier'];
            } elseif (!empty($object['contentMap'])) {
                $dto->lang = array_keys($object['contentMap'])[0];
            } else {
                $dto->lang = $this->settingsManager->get('KBIN_DEFAULT_LANG');
            }

            $dto->apLikeCount = $this->activityPubManager->extractRemoteLikeCount($object);
            $dto->apDislikeCount = $this->activityPubManager->extractRemoteDislikeCount($object);
            $dto->apShareCount = $this->activityPubManager->extractRemoteShareCount($object);

            $comment = $this->entryCommentManager->create($dto, $actor, false);

            if ($this->pollManager->hasPollProperties($object)) {
                $poll = $this->pollManager->createFromApObject($object);
                $comment->poll = $poll;
                $this->entityManager->flush();
            }

            return $comment;
        } elseif ($actor instanceof Magazine) {
            throw new UnrecoverableMessageHandlingException('Actor "'.$object['attributedTo'].'" is not a user, but a magazine for post "'.$dto->apId.'".');
        } else {
            throw new UnrecoverableMessageHandlingException('Actor "'.$object['attributedTo'].'"could not be found for post "'.$dto->apId.'".');
        }
    }

    /**
     * @throws UserDeletedException
     * @throws TagBannedException
     * @throws UserBannedException
     */
    private function createPost(array $object, bool $stickyIt = false): Post
    {
        $dto = new PostDto();
        $dto->magazine = $this->activityPubManager->findOrCreateMagazineByToCCAndAudience($object);
        $dto->apId = $object['id'];

        $actor = $this->activityPubManager->findActorOrCreate($object['attributedTo']);
        if ($actor instanceof User) {
            if ($actor->isBanned) {
                throw new UserBannedException();
            }
            if ($actor->isDeleted || $actor->isSoftDeleted() || $actor->isTrashed()) {
                throw new UserDeletedException();
            }

            if (isset($object['attachment']) && $image = $this->activityPubManager->handleImages($object['attachment'])) {
                $dto->image = $this->imageFactory->createDto($image);
                $this->logger->debug("adding image to post '{title}', {image}", ['title' => $dto->slug, 'image' => $image->getId()]);
            }

            $dto->body = $this->objectExtractor->getMarkdownBody($object);
            if ($media = $this->objectExtractor->getExternalMediaBody($object, $dto->image)) {
                $dto->body .= $media;
            }

            $dto->visibility = $this->getVisibility($object, $actor);
            $this->handleDate($dto, $object['published']);
            if (isset($object['sensitive'])) {
                $this->handleSensitiveMedia($dto, $object['sensitive']);
            }

            if (!empty($object['language'])) {
                $dto->lang = $object['language']['identifier'];
            } elseif (!empty($object['contentMap'])) {
                $dto->lang = array_keys($object['contentMap'])[0];
            } else {
                $dto->lang = $this->settingsManager->get('KBIN_DEFAULT_LANG');
            }
            $dto->apLikeCount = $this->activityPubManager->extractRemoteLikeCount($object);
            $dto->apDislikeCount = $this->activityPubManager->extractRemoteDislikeCount($object);
            $dto->apShareCount = $this->activityPubManager->extractRemoteShareCount($object);

            if (isset($object['commentsEnabled']) && \is_bool($object['commentsEnabled'])) {
                $dto->isLocked = !$object['commentsEnabled'];
            }

            $post = $this->postManager->create($dto, $actor, false, $stickyIt);

            if ($this->pollManager->hasPollProperties($object)) {
                $poll = $this->pollManager->createFromApObject($object);
                $post->poll = $poll;
                $this->entityManager->flush();
            }

            return $post;
        } elseif ($actor instanceof Magazine) {
            throw new UnrecoverableMessageHandlingException('Actor "'.$object['attributedTo'].'" is not a user, but a magazine for post "'.$dto->apId.'".');
        } else {
            throw new UnrecoverableMessageHandlingException('Actor "'.$object['attributedTo'].'" could not be found for post "'.$dto->apId.'".');
        }
    }

    /**
     * @throws UserDeletedException
     * @throws TagBannedException
     * @throws UserBannedException
     * @throws PostLockedException
     */
    private function createPostComment(array $object, ActivityPubActivityInterface $parent, ?ActivityPubActivityInterface $root = null): PostComment
    {
        $dto = new PostCommentDto();
        if ($parent instanceof PostComment) {
            $dto->parent = $parent;
        }

        $dto->post = $root;
        $dto->apId = $object['id'];

        if (
            isset($object['attachment'])
            && $image = $this->activityPubManager->handleImages($object['attachment'])
        ) {
            $dto->image = $this->imageFactory->createDto($image);
        }

        $actor = $this->activityPubManager->findActorOrCreate($object['attributedTo']);
        if ($actor instanceof User) {
            if ($actor->isBanned) {
                throw new UserBannedException();
            }
            if ($actor->isDeleted || $actor->isSoftDeleted() || $actor->isTrashed()) {
                throw new UserDeletedException();
            }
            $dto->body = $this->objectExtractor->getMarkdownBody($object);
            if ($media = $this->objectExtractor->getExternalMediaBody($object, $dto->image)) {
                $dto->body .= $media;
            }

            $dto->visibility = $this->getVisibility($object, $actor);
            $this->handleDate($dto, $object['published']);
            if (isset($object['sensitive'])) {
                $this->handleSensitiveMedia($dto, $object['sensitive']);
            }

            if (!empty($object['language'])) {
                $dto->lang = $object['language']['identifier'];
            } elseif (!empty($object['contentMap'])) {
                $dto->lang = array_keys($object['contentMap'])[0];
            } else {
                $dto->lang = $this->settingsManager->get('KBIN_DEFAULT_LANG');
            }
            $dto->apLikeCount = $this->activityPubManager->extractRemoteLikeCount($object);
            $dto->apDislikeCount = $this->activityPubManager->extractRemoteDislikeCount($object);
            $dto->apShareCount = $this->activityPubManager->extractRemoteShareCount($object);

            $comment = $this->postCommentManager->create($dto, $actor, false);

            if ($this->pollManager->hasPollProperties($object)) {
                $poll = $this->pollManager->createFromApObject($object);
                $comment->poll = $poll;
                $this->entityManager->flush();
            }

            return $comment;
        } elseif ($actor instanceof Magazine) {
            throw new UnrecoverableMessageHandlingException('Actor "'.$object['attributedTo'].'" is not a user, but a magazine for post "'.$dto->apId.'".');
        } else {
            throw new UnrecoverableMessageHandlingException('Actor "'.$object['attributedTo'].'"could not be found for post "'.$dto->apId.'".');
        }
    }

    /**
     * @throws InvalidArgumentException
     * @throws ORMException
     * @throws InvalidApPostException
     * @throws PollHasEndedException
     * @throws UserDeletedException
     * @throws InvalidWebfingerException
     * @throws UserBannedException
     */
    private function voteOnPoll(?Poll $poll, Entry|EntryComment|Post|PostComment $content, array $object): PollVote
    {
        $apId = $object['id'];
        $actor = $this->activityPubManager->findActorOrCreate($object['attributedTo']);
        if ($actor instanceof User) {
            if ($actor->isBanned) {
                throw new UserBannedException();
            }
            if ($actor->isDeleted || $actor->isSoftDeleted() || $actor->isTrashed()) {
                throw new UserDeletedException();
            }

            $choice = $object['name'];
            $existingVotes = $poll->getUserVotes($actor);
            $existingSameVote = array_filter($existingVotes, fn (PollVote $vote) => $vote->choice->name === $choice);
            if (\sizeof($existingSameVote) > 0) {
                throw new \LogicException("User $actor->username has already voted on the poll {$poll->getId()} with choice '$choice'.");
            }

            $this->pollManager->vote($poll, $content, $actor, [$choice], true);
            $this->entityManager->refresh($poll);
            $newVotes = $poll->getUserVotes($actor);
            $newVote = array_filter($newVotes, fn (PollVote $vote) => $vote->choice->name === $choice);
            if (1 !== \sizeof($newVote)) {
                throw new \LogicException('Created the vote, but it could not be found!');
            }

            return $newVote[array_key_first($newVote)];
        } elseif ($actor instanceof Magazine) {
            throw new UnrecoverableMessageHandlingException('Actor "'.$object['attributedTo'].'" is not a user, but a magazine for voting on poll "'.$apId.'".');
        } else {
            throw new UnrecoverableMessageHandlingException('Actor "'.$object['attributedTo'].'"could not be found for post "'.$apId.'".');
        }
    }
}
