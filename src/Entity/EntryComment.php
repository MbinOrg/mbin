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
use App\Repository\EntryCommentRepository;
use App\Utils\ArrayUtils;
use App\Utils\DownvotesMode;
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

#[Entity(repositoryClass: EntryCommentRepository::class)]
#[Index(columns: ['up_votes'], name: 'entry_comment_up_votes_idx')]
#[Index(columns: ['last_active'], name: 'entry_comment_last_active_at_idx')]
#[Index(columns: ['created_at'], name: 'entry_comment_created_at_idx')]
#[Index(columns: ['last_boosted_at'], name: 'entry_comment_last_boosted_at_idx')]
#[Index(columns: ['body_ts'], name: 'entry_comment_body_ts_idx')]
class EntryComment implements VotableInterface, VisibilityInterface, ReportInterface, FavouriteInterface, ActivityPubActivityInterface
{
    use VotableTrait;
    use VisibilityTrait;
    use ActivityPubActivityTrait;
    use EditedAtTrait;
    use CreatedAtTrait {
        CreatedAtTrait::__construct as createdAtTraitConstruct;
    }
    use ExtendedContentTrait;

    #[ManyToOne(targetEntity: User::class, inversedBy: 'entryComments')]
    #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public User $user;
    #[ManyToOne(targetEntity: Entry::class, inversedBy: 'comments')]
    #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Entry $entry;
    #[ManyToOne(targetEntity: Magazine::class)]
    #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Magazine $magazine;
    #[ManyToOne(targetEntity: Image::class, cascade: ['persist'])]
    #[JoinColumn(nullable: true)]
    public ?Image $image = null;
    #[ManyToOne(targetEntity: EntryComment::class, inversedBy: 'children')]
    #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public ?EntryComment $parent = null;
    #[ManyToOne(targetEntity: EntryComment::class, inversedBy: 'nested')]
    #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public ?EntryComment $root = null;
    #[Column(type: 'text', length: 4500)]
    public ?string $body = null;
    #[Column(type: 'string', nullable: false)]
    public string $lang = 'en';
    #[Column(type: 'boolean', nullable: false)]
    public bool $isAdult = false;
    #[Column(type: 'integer', options: ['default' => 0])]
    public int $favouriteCount = 0;
    #[Column(type: 'datetimetz')]
    public ?\DateTime $lastActive = null;
    #[Column(type: 'string', nullable: true)]
    public ?string $ip = null;
    #[Column(type: Types::JSONB, nullable: true)]
    public ?array $mentions = null;
    #[OneToOne(targetEntity: Poll::class)]
    public ?Poll $poll = null;
    #[OneToMany(mappedBy: 'parent', targetEntity: EntryComment::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[OrderBy(['createdAt' => \SortDirection::Ascending])]
    public Collection $children;
    #[OneToMany(mappedBy: 'root', targetEntity: EntryComment::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[OrderBy(['createdAt' => \SortDirection::Ascending])]
    public Collection $nested;
    #[OneToMany(mappedBy: 'comment', targetEntity: EntryCommentVote::class, cascade: ['persist', 'remove'], fetch: 'EXTRA_LAZY', orphanRemoval: true)]
    public Collection $votes;
    #[OneToMany(mappedBy: 'entryComment', targetEntity: EntryCommentReport::class, cascade: ['remove'], fetch: 'EXTRA_LAZY', orphanRemoval: true)]
    public Collection $reports;
    #[OneToMany(mappedBy: 'entryComment', targetEntity: EntryCommentFavourite::class, cascade: ['remove'], fetch: 'EXTRA_LAZY', orphanRemoval: true)]
    public Collection $favourites;
    #[OneToMany(mappedBy: 'entryComment', targetEntity: EntryCommentCreatedNotification::class, cascade: ['remove'], fetch: 'EXTRA_LAZY', orphanRemoval: true)]
    public Collection $notifications;
    #[OneToMany(mappedBy: 'entryComment', targetEntity: HashtagLink::class, cascade: ['persist', 'remove'], fetch: 'EXTRA_LAZY', orphanRemoval: true)]
    public Collection $hashtags;
    #[Id]
    #[GeneratedValue]
    #[Column(type: 'integer')]
    private int $id;
    #[Column(type: 'text', nullable: true, insertable: false, updatable: false, options: ['default' => 'english'])]
    private $bodyTs;

    public function __construct(
        string $body,
        ?Entry $entry,
        User $user,
        ?EntryComment $parent = null,
        ?string $ip = null,
    ) {
        $this->body = $body;
        $this->entry = $entry;
        $this->user = $user;
        $this->parent = $parent;
        $this->ip = $ip;
        $this->votes = new ArrayCollection();
        $this->children = new ArrayCollection();
        $this->reports = new ArrayCollection();
        $this->favourites = new ArrayCollection();
        $this->notifications = new ArrayCollection();
        $this->hashtags = new ArrayCollection();

        if ($parent) {
            $this->root = $parent->root ?? $parent;
        }

        $this->createdAtTraitConstruct();
        $this->updateLastActive();

        /* @psalm-suppress UninitializedProperty */
        $this->lastBoostedAt = $this->createdAt;
    }

    public function updateLastActive(): void
    {
        $this->lastActive = \DateTime::createFromImmutable($this->createdAt);

        if (!$this->root) {
            return;
        }

        $this->root->lastActive = \DateTime::createFromImmutable($this->createdAt);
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
        Assert::isInstanceOf($votable, EntryCommentVote::class);

        if (!$this->votes->contains($votable)) {
            $this->votes->add($votable);
            $votable->setComment($this);
        }

        return $this;
    }

    #[\Override]
    public function removeVote(Vote $votable): self
    {
        Assert::isInstanceOf($votable, EntryCommentVote::class);

        if ($this->votes->removeElement($votable)) {
            // set the owning side to null (unless already changed)
            if ($votable->comment === $this) {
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
        return $this->entry;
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
                    if (false !== mb_strpos($this->body, $word['word'])) {
                        return true;
                    }
                } else {
                    if (false !== mb_stripos($this->body, $word['word'])) {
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
    public function getChildrenByCriteria(MbinCriteria $entryCommentCriteria, DownvotesMode $downvoteMode, ?User $loggedInUser, string $filterRealm): array
    {
        $criteria = Criteria::create();

        if ($entryCommentCriteria->languages) {
            $criteria->andwhere(Criteria::expr()->in('lang', $entryCommentCriteria->languages));
        }

        if (MbinCriteria::AP_LOCAL === $entryCommentCriteria->federation) {
            $criteria->andWhere(Criteria::expr()->isNull('apId'));
        } elseif (MbinCriteria::AP_FEDERATED === $entryCommentCriteria->federation) {
            $criteria->andWhere(Criteria::expr()->isNotNull('apId'));
        }

        if (MbinCriteria::TIME_ALL !== $entryCommentCriteria->time) {
            $criteria->andWhere(Criteria::expr()->gte('createdAt', $entryCommentCriteria->getSince()));
        }

        $children = $this->children
            ->matching($criteria)
            ->filter(fn (EntryComment $comment) => $comment->canShow($loggedInUser, $filterRealm, $entryCommentCriteria))
            ->toArray();

        switch ($entryCommentCriteria->sortOption) {
            case MbinCriteria::SORT_TOP:
                if (DownvotesMode::Disabled === $downvoteMode) {
                    uasort($children, fn (EntryComment $a, EntryComment $b) => ArrayUtils::numCompareDescending($a->favouriteCount + $a->upVotes, $b->favouriteCount + $b->upVotes));
                } else {
                    uasort($children, fn (EntryComment $a, EntryComment $b) => ArrayUtils::numCompareDescending($a->favouriteCount + $a->upVotes - $a->downVotes, $b->favouriteCount + $b->upVotes - $b->downVotes));
                }
                break;
            case MbinCriteria::SORT_HOT:
                uasort($children, fn (EntryComment $a, EntryComment $b) => ArrayUtils::numCompareDescending($a->favouriteCount, $b->favouriteCount));

                break;
            case MbinCriteria::SORT_ACTIVE:
                uasort($children, fn (EntryComment $a, EntryComment $b) => ArrayUtils::numCompareDescending($a->lastActive->getTimestamp(), $b->lastActive->getTimestamp()));

                break;
            case MbinCriteria::SORT_OLD:
                uasort($children, fn (EntryComment $a, EntryComment $b) => ArrayUtils::numCompareAscending($a->createdAt->getTimestamp(), $b->createdAt->getTimestamp()));

                break;
            case MbinCriteria::SORT_NEW:
                uasort($children, fn (EntryComment $a, EntryComment $b) => ArrayUtils::numCompareDescending($a->createdAt->getTimestamp(), $b->createdAt->getTimestamp()));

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
