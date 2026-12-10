<?php

declare(strict_types=1);

namespace App\Service;

use App\DTO\EntryCommentDto;
use App\DTO\EntryDto;
use App\Entity\Entry;
use App\Entity\EntryComment;
use App\Entity\Hashtag;
use App\Entity\Post;
use App\Entity\PostComment;
use App\Entity\User;
use App\Event\HashtagBlockChangedEvent;
use App\Event\HashtagSubscriptionChangedEvent;
use App\PageView\HashtagSearchView;
use App\Repository\TagLinkRepository;
use App\Repository\TagRepository;
use Doctrine\ORM\EntityManagerInterface;
use JetBrains\PhpStorm\ArrayShape;
use Pagerfanta\PagerfantaInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

class TagManager
{
    public function __construct(
        private readonly TagRepository $tagRepository,
        private readonly TagLinkRepository $tagLinkRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly TagExtractor $tagExtractor,
        private readonly EventDispatcherInterface $dispatcher,
    ) {
    }

    public function extract(?string $val, ?string $magazineName = null): ?array
    {
        return $this->tagExtractor->extract($val, $magazineName);
    }

    /**
     * @param string[] $newTags
     */
    public function updateEntryTags(Entry $entry, array $newTags): void
    {
        $this->updateTags($newTags,
            fn () => $this->tagLinkRepository->getTagsOfContent($entry),
            fn (Hashtag $hashtag) => $this->tagLinkRepository->removeTagOfEntry($entry, $hashtag),
            fn (Hashtag $hashtag) => $this->tagLinkRepository->addTagToEntry($entry, $hashtag)
        );
    }

    public function getTagsFromEntryDto(EntryDto $dto): array
    {
        return array_unique(
            array_filter(
                array_merge(
                    $dto->tags ?? [],
                    $this->tagExtractor->extract($dto->body ?? '') ?? []
                )
            )
        );
    }

    /**
     * @param string[] $newTags
     */
    public function updateEntryCommentTags(EntryComment $entryComment, array $newTags): void
    {
        $this->updateTags($newTags,
            fn () => $this->tagLinkRepository->getTagsOfContent($entryComment),
            fn (Hashtag $hashtag) => $this->tagLinkRepository->removeTagOfEntryComment($entryComment, $hashtag),
            fn (Hashtag $hashtag) => $this->tagLinkRepository->addTagToEntryComment($entryComment, $hashtag)
        );
    }

    public function getTagsFromEntryCommentDto(EntryCommentDto $dto): array
    {
        return array_unique(
            array_filter(
                array_merge(
                    $dto->tags ?? [],
                    $this->tagExtractor->extract($dto->body ?? '') ?? []
                )
            )
        );
    }

    /**
     * @param string[] $newTags
     */
    public function updatePostTags(Post $post, array $newTags): void
    {
        $this->updateTags($newTags,
            fn () => $this->tagLinkRepository->getTagsOfContent($post),
            fn (Hashtag $hashtag) => $this->tagLinkRepository->removeTagOfPost($post, $hashtag),
            fn (Hashtag $hashtag) => $this->tagLinkRepository->addTagToPost($post, $hashtag)
        );
    }

    /**
     * @param string[] $newTags
     */
    public function updatePostCommentTags(PostComment $postComment, array $newTags): void
    {
        $this->updateTags($newTags,
            fn () => $this->tagLinkRepository->getTagsOfContent($postComment),
            fn (Hashtag $hashtag) => $this->tagLinkRepository->removeTagOfPostComment($postComment, $hashtag),
            fn (Hashtag $hashtag) => $this->tagLinkRepository->addTagToPostComment($postComment, $hashtag)
        );
    }

    /**
     * @param string[]                $newTags
     * @param callable(): string[]    $getTags   a callable that should return all the tags of the entity as a string array
     * @param callable(Hashtag): void $removeTag a callable that gets a string as parameter and should remove the tag
     * @param callable(Hashtag): void $addTag
     */
    private function updateTags(array $newTags, callable $getTags, callable $removeTag, callable $addTag): void
    {
        $oldTags = $getTags();
        $actions = $this->intersectOldAndNewTags($oldTags, $newTags);
        foreach ($actions['tagsToRemove'] as $tag) {
            $removeTag($this->tagRepository->findOneBy(['tag' => $tag]));
        }
        foreach ($actions['tagsToCreate'] as $tag) {
            $tagEntity = $this->tagRepository->findOneBy(['tag' => $tag]);
            if (null === $tagEntity) {
                $tagEntity = $this->tagRepository->create($tag);
            }
            $addTag($tagEntity);
        }
    }

    #[ArrayShape([
        'tagsToRemove' => 'string[]',
        'tagsToCreate' => 'string[]',
    ])]
    private function intersectOldAndNewTags(array $oldTags, array $newTags): array
    {
        /** @var string[] $tagsToRemove */
        $tagsToRemove = [];
        /** @var string[] $tagsToCreate */
        $tagsToCreate = [];
        foreach ($oldTags as $tag) {
            if (!\in_array($tag, $newTags)) {
                $tagsToRemove[] = $tag;
            }
        }
        foreach ($newTags as $tag) {
            if (!\in_array($tag, $oldTags)) {
                $tagsToCreate[] = $tag;
            }
        }

        return [
            'tagsToCreate' => $tagsToCreate,
            'tagsToRemove' => $tagsToRemove,
        ];
    }

    public function ban(Hashtag $hashtag): void
    {
        $hashtag->banned = true;
        $this->entityManager->persist($hashtag);
        $this->entityManager->flush();
    }

    public function unban(Hashtag $hashtag): void
    {
        $hashtag->banned = false;
        $this->entityManager->persist($hashtag);
        $this->entityManager->flush();
    }

    public function isAnyTagBanned(?array $tags): bool
    {
        if ($tags) {
            $result = $this->tagRepository->findBy(['tag' => $tags, 'banned' => true]);
            if ($result && 0 !== \sizeof($result)) {
                return true;
            }
        }

        return false;
    }

    public function subscribe(User $user, Hashtag $hashtag): void
    {
        $this->unblock($user, $hashtag);

        $hashtag->subscribe($user);

        $this->entityManager->flush();

        $this->dispatcher->dispatch(new HashtagSubscriptionChangedEvent($hashtag, $user, true));
    }

    public function unsubscribe(User $user, Hashtag $hashtag): void
    {
        $hashtag->unsubscribe($user);

        $this->entityManager->flush();

        $this->dispatcher->dispatch(new HashtagSubscriptionChangedEvent($hashtag, $user, false));
    }

    public function block(User $user, Hashtag $hashtag): void
    {
        $this->unsubscribe($user, $hashtag);

        $user->blockHashtag($hashtag);
        $this->entityManager->flush();

        $this->dispatcher->dispatch(new HashtagBlockChangedEvent($hashtag, $user, true));
    }

    public function unblock(User $user, Hashtag $hashtag): void
    {
        $user->unblockHashtag($hashtag);
        $this->entityManager->flush();

        $this->dispatcher->dispatch(new HashtagBlockChangedEvent($hashtag, $user, false));
    }

    public function searchWithCriteria(HashtagSearchView $criteria): PagerfantaInterface
    {
        return $this->search($criteria->query, $criteria->page, $criteria->perPage ?? TagRepository::PER_PAGE);
    }

    public function search(string $term, int $page, int $perPage): PagerfantaInterface
    {
        $name = $this->tagExtractor->transliterate(strtolower($term));
        return $this->tagRepository->searchByName($name, $page, $perPage);
    }
}
