<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Contracts\ActivityPubActivityInterface;
use App\Entity\Contracts\ContentInterface;
use App\Entity\Contracts\FavouriteInterface;
use App\Entity\Contracts\ReportInterface;
use App\Entity\Contracts\VisibilityInterface;
use App\Entity\Contracts\VotableInterface;
use App\Entity\Traits\ActivityPubActivityTrait;
use App\Entity\Traits\CreatedAtTrait;
use App\Entity\Traits\EditedAtTrait;
use App\Entity\Traits\ExtendedContentTrait;
use App\Entity\Traits\VisibilityTrait;
use App\Entity\Traits\VotableTrait;
use App\Repository\Criteria as MbinCriteria;
use App\Repository\PostCommentRepository;
use App\Utils\ArrayUtils;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\Common\Collections\Criteria;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\GeneratedValue;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\OneToMany;
use Doctrine\ORM\Mapping\OneToOne;
use Doctrine\ORM\Mapping\OrderBy;
use Webmozart\Assert\Assert;

#[Entity(repositoryClass: PostCommentRepository::class)]
#[Index(columns: ['up_votes'], name: 'post_comment_up_votes_idx')]
#[Index(columns: ['last_active'], name: 'post_comment_last_active_at_idx')]
#[Index(columns: ['created_at'], name: 'post_comment_created_at_idx')]
#[Index(columns: ['last_boosted_at'], name: 'post_comment_last_boosted_at_idx')]
#[Index(columns: ['body_ts'], name: 'post_comment_body_ts_idx')]
class PostComment implements VotableInterface, VisibilityInterface, ReportInterface, FavouriteInterface, ActivityPubActivityInterface
{
    use VotableTrait;
    use VisibilityTrait;
    use ActivityPubActivityTrait;
    use EditedAtTrait;
    use CreatedAtTrait {
        CreatedAtTrait::__construct as createdAtTraitConstruct;
    }
    use ExtendedContentTrait;

    #[ManyToOne(targetEntity: User::class, inversedBy: 'postComments')]
    #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public User $user;
    #[ManyToOne(targetEntity: Post::class, inversedBy: 'comments')]
    #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Post $post;
    #[ManyToOne(targetEntity: Magazine::class)]
    #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Magazine $magazine;
    #[ManyToOne(targetEntity: PostComment::class, inversedBy: 'children')]
    #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public ?PostComment $parent;
    #[ManyToOne(targetEntity: PostComment::class, inversedBy: 'nested')]
    #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public ?PostComment $root = null;
    #[ManyToOne(targetEntity: Image::class, cascade: ['persist'])]
    #[JoinColumn(nullable: true)]
    public ?Image $image = null;
    #[Column(type: 'text', length: 4500)]
    public ?string $body;
    #[Column(type: 'string', nullable: false)]
    public string $lang = 'en';
    #[Column(type: 'integer', options: ['default' => 0])]
    public int $favouriteCount = 0;
    #[Column(type: 'datetimetz')]
    public ?\DateTime $lastActive;
    #[Column(type: 'string', nullable: true)]
    public ?string $ip = null;
    #[Column(type: Types::JSONB, nullable: true)]
    public ?array $mentions = null;
    #[Column(type: 'boolean', nullable: false)]
    public bool $isAdult = false;
    #[Column(type: 'boolean', nullable: false, options: ['default' => false])]
    public ?bool $updateMark = false;
    #[OneToOne(targetEntity: Poll::class)]
    public ?Poll $poll = null;
    #[OneToMany(mappedBy: 'parent', targetEntity: PostComment::class, orphanRemoval: true)]
    #[OrderBy(['createdAt' => \SortDirection::Ascending])]
    public Collection $children;
    #[OneToMany(mappedBy: 'root', targetEntity: PostComment::class, orphanRemoval: true)]
    #[OrderBy(['createdAt' => \SortDirection::Ascending])]
    public Collection $nested;
    #[OneToMany(mappedBy: 'comment', targetEntity: PostCommentVote::class, cascade: ['persist', 'remove'], fetch: 'EXTRA_LAZY', orphanRemoval: true)]
    public Collection $votes;
    #[OneToMany(mappedBy: 'postComment', targetEntity: PostCommentReport::class, cascade: ['remove'], fetch: 'EXTRA_LAZY', orphanRemoval: true)]
    public Collection $reports;
    #[OneToMany(mappedBy: 'postComment', targetEntity: PostCommentFavourite::class, cascade: ['remove'], fetch: 'EXTRA_LAZY', orphanRemoval: true)]
    public Collection $favourites;
    #[OneToMany(mappedBy: 'postComment', targetEntity: PostCommentCreatedNotification::class, cascade: ['remove'], fetch: 'EXTRA_LAZY', orphanRemoval: true)]
    public Collection $notifications;
    #[OneToMany(mappedBy: 'postComment', targetEntity: HashtagLink::class, cascade: ['persist', 'remove'], fetch: 'EXTRA_LAZY', orphanRemoval: true)]
    public Collection $hashtags;
    #[Id]
    #[GeneratedValue]
    #[Column(type: 'integer')]
    private int $id;
    #[Column(type: 'text', nullable: true, insertable: false, updatable: false, options: ['default' => 'english'])]
    private $bodyTs;

    public function __construct(string $body, ?Post $post, User $user, ?PostComment $parent = null, ?string $ip = null)
    {
        $this->body = $body;
        $this->post = $post;
        $this->user = $user;
        $this->parent = $parent;
        $this->ip = $ip;
        $this->votes = new ArrayCollection();
        $this->children = new ArrayCollection();
        $this->reports = new ArrayCollection();
        $this->favourites = new ArrayCollection();
        $this->hashtags = new ArrayCollection();

        if ($parent) {
            $this->root = $parent->root ?? $parent;
        }

        $this->createdAtTraitConstruct();
        $this->updateLastActive();

        $this->lastBoostedAt = $this->createdAt;
    }

    public function updateLastActive(): void
    {
        $this->lastActive = \DateTime::createFromImmutable($this->createdAt);

        $this->post->lastActive = \DateTime::createFromImmutable($this->createdAt);
    }

    #[\Override]
    public function getId(): int
    {
        return $this->id;
    }

    #[\Override]
    public function getApId(): ?string
    {
        return $this->apId;
    }

    #[\Override]
    public function addVote(Vote $votable): self
    {
        Assert::isInstanceOf($votable, PostCommentVote::class);

        if (!$this->votes->contains($votable)) {
            $this->votes->add($votable);
            $votable->setComment($this);
        }

        return $this;
    }

    #[\Override]
    public function removeVote(Vote $votable): self
    {
        Assert::isInstanceOf($votable, PostCommentVote::class);

        if ($this->votes->removeElement($votable)) {
            // set the owning side to null (unless already changed)
            if ($votable->getComment() === $this) {
                $votable->setComment(null);
            }
        }

        return $this;
    }

    public function getChildrenRecursive(int &$startIndex = 0): \Traversable
    {
        foreach ($this->children as $child) {
            yield $startIndex++ => $child;
            yield from $child->getChildrenRecursive($startIndex);
        }
    }

    #[\Override]
    public function softDelete(): void
    {
        $this->visibility = VisibilityInterface::VISIBILITY_SOFT_DELETED;
    }

    #[\Override]
    public function trash(): void
    {
        $this->visibility = VisibilityInterface::VISIBILITY_TRASHED;
    }

    #[\Override]
    public function restore(): void
    {
        $this->visibility = VisibilityInterface::VISIBILITY_VISIBLE;
    }

    public function isAuthor(User $user): bool
    {
        return $user === $this->user;
    }

    public function getShortTitle(?int $length = 60): string
    {
        $body = wordwrap($this->body ?? '', $length);
        $body = explode("\n", $body);

        return trim($body[0]).(isset($body[1]) ? '...' : '');
    }

    #[\Override]
    public function getMagazine(): ?Magazine
    {
        return $this->magazine;
    }

    #[\Override]
    public function getUser(): ?User
    {
        return $this->user;
    }

    #[\Override]
    public function updateCounts(): self
    {
        $this->favouriteCount = $this->favourites->count();

        return $this;
    }

    #[\Override]
    public function isFavored(User $user): bool
    {
        $criteria = Criteria::create()
            ->where(Criteria::expr()->eq('user', $user));

        return $this->favourites->matching($criteria)->count() > 0;
    }

    public function getTags(): array
    {
        return $this->hashtags->toArray();
    }

    public function __sleep()
    {
        return [];
    }

    #[\Override]
    public function updateRanking(): void
    {
    }

    #[\Override]
    public function updateScore(): self
    {
        return $this;
    }

    public function getParentSubject(): ?ContentInterface
    {
        return $this->post;
    }

    public function containsBannedHashtags(): bool
    {
        foreach ($this->hashtags as /** @var HashtagLink $hashtag */ $hashtag) {
            if ($hashtag->hashtag->banned) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param 'profile'|'comments' $filterRealm
     */
    public function containsFilteredWords(User $loggedInUser, string $filterRealm): bool
    {
        foreach ($loggedInUser->getCurrentFilterLists() as $list) {
            if (!$list->$filterRealm) {
                continue;
            }

            foreach ($list->words as $word) {
                if ($word['exactMatch']) {
                    if (str_contains($this->body, $word['word'])) {
                        return true;
                    }
                } else {
                    if (str_contains(strtolower($this->body), strtolower($word['word']))) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param 'profile'|'comments' $filterRealm
     */
    public function getChildrenByCriteria(MbinCriteria $postCommentCriteria, ?User $loggedInUser, string $filterRealm): array
    {
        $criteria = Criteria::create();

        if ($postCommentCriteria->languages) {
            $criteria->andwhere(Criteria::expr()->in('lang', $postCommentCriteria->languages));
        }

        if (MbinCriteria::AP_LOCAL === $postCommentCriteria->federation) {
            $criteria->andWhere(Criteria::expr()->isNull('apId'));
        } elseif (MbinCriteria::AP_FEDERATED === $postCommentCriteria->federation) {
            $criteria->andWhere(Criteria::expr()->isNotNull('apId'));
        }

        if (MbinCriteria::TIME_ALL !== $postCommentCriteria->time) {
            $criteria->andWhere(Criteria::expr()->gte('createdAt', $postCommentCriteria->getSince()));
        }

        $children = $this->children
            ->matching($criteria)
            ->filter(fn (PostComment $comment) => $comment->canShow($loggedInUser, $filterRealm, $postCommentCriteria))
            ->toArray();

        // id sort
        uasort($children, fn ($a, $b) => ArrayUtils::numCompareAscending($a->id, $b->id));

        switch ($postCommentCriteria->sortOption) {
            case MbinCriteria::SORT_TOP:
            case MbinCriteria::SORT_HOT:
                uasort($children, fn (PostComment $a, PostComment $b) => ArrayUtils::numCompareDescending($a->upVotes + $a->favouriteCount, $b->upVotes + $b->favouriteCount));

                break;
            case MbinCriteria::SORT_ACTIVE:
                uasort($children, fn (PostComment $a, PostComment $b) => ArrayUtils::numCompareDescending($a->lastActive->getTimestamp(), $b->lastActive->getTimestamp()));

                break;
            case MbinCriteria::SORT_OLD:
                uasort($children, fn (PostComment $a, PostComment $b) => ArrayUtils::numCompareDescending($a->createdAt->getTimestamp(), $b->createdAt->getTimestamp()));

                break;
            case MbinCriteria::SORT_NEW:
                uasort($children, fn (PostComment $a, PostComment $b) => ArrayUtils::numCompareAscending($a->createdAt->getTimestamp(), $b->createdAt->getTimestamp()));

                break;
            default:
        }

        return $children;
    }

    public function canShow(?User $user, string $filterRealm, MbinCriteria $criteria): bool
    {
        if ($user === $this->user) {
            return true;
        }

        if ($criteria->moderated && null !== $user
            && ($user->isAdmin() || $user->isModerator() || $this->magazine->userIsModerator($user))) {
            return true;
        }

        if ($this->containsBannedHashtags()) {
            return false;
        }

        if ($user) {
            $blockedInstances = $user->blockedInstances->map(fn ($instance) => $instance->instanceDomain);
            return !$this->containsFilteredWords($user, $filterRealm)
                && !$blockedInstances->contains($this->user->apDomain)
                && !$blockedInstances->contains($this->magazine->apDomain)
                && !$this->hashtags->exists(fn ($k, $hashtagLink) => $user->blockedHashtags->exists(fn ($k, $block) => $hashtagLink->hashtag === $block->hashtag));
        }

        return true;
    }
}
