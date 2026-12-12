<?php

// SPDX-FileCopyrightText: Copyright (c) 2016-2017 Emma <emma1312@protonmail.ch>
//
// SPDX-License-Identifier: Zlib

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Contracts\VisibilityInterface;
use App\Entity\DomainBlock;
use App\Entity\DomainSubscription;
use App\Entity\Entry;
use App\Entity\EntryFavourite;
use App\Entity\HashtagBlock;
use App\Entity\HashtagLink;
use App\Entity\HashtagSubscription;
use App\Entity\InstanceBlock;
use App\Entity\Magazine;
use App\Entity\MagazineBlock;
use App\Entity\MagazineSubscription;
use App\Entity\Moderator;
use App\Entity\User;
use App\Entity\UserBlock;
use App\Entity\UserFollow;
use App\PageView\EntryPageView;
use App\Pagination\AdapterFactory;
use App\Service\SettingsManager;
use App\Utils\SqlHelpers;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Pagerfanta\Exception\NotValidCurrentPageException;
use Pagerfanta\Pagerfanta;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * @extends ServiceEntityRepository<Entry>
 *
 * @method Entry|null find($id, $lockMode = null, $lockVersion = null)
 * @method Entry|null findOneBy(array $criteria, array $orderBy = null)
 * @method Entry|null findOneByUrl(string $url)
 * @method Entry[]    findAll()
 * @method Entry[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class EntryRepository extends ServiceEntityRepository
{
    public const SORT_DEFAULT = 'hot';
    public const TIME_DEFAULT = Criteria::TIME_ALL;
    public const PER_PAGE = 25;

    public function __construct(
        ManagerRegistry $registry,
        private readonly Security $security,
        private readonly CacheInterface $cache,
        private readonly AdapterFactory $adapterFactory,
        private readonly SettingsManager $settingsManager,
        private readonly SqlHelpers $sqlHelpers,
    ) {
        parent::__construct($registry, Entry::class);
    }

    public function findByCriteria(EntryPageView|Criteria $criteria, ?User $loggedInUser = null): Pagerfanta
    {
        $user = $loggedInUser ?? $this->security->getUser();
        $pagerfanta = new Pagerfanta($this->adapterFactory->create($this->getEntryQueryBuilder($criteria, $user)));

        try {
            $pagerfanta->setMaxPerPage($criteria->perPage ?? self::PER_PAGE);
            $pagerfanta->setCurrentPage($criteria->page);
            if (!$criteria->magazine) {
                $pagerfanta->setMaxNbPages(1000);
            }
        } catch (NotValidCurrentPageException $e) {
            throw new NotFoundHttpException();
        }

        return $pagerfanta;
    }

    private function getEntryQueryBuilder(EntryPageView $criteria, ?User $user): QueryBuilder
    {
        $qb = $this->createQueryBuilder('e')
            ->addSelect('e', 'm', 'u', 'd')
            ->where('e.visibility = :visibility')
            ->andWhere('m.visibility = :visible')
            ->andWhere('u.visibility = :visible')
            ->andWhere('u.isDeleted = false')
            ->join('e.magazine', 'm')
            ->join('e.user', 'u')
            ->leftJoin('e.domain', 'd');

        if ($user && VisibilityInterface::VISIBILITY_VISIBLE === $criteria->visibility) {
            $qb->orWhere(
                'e.user IN (SELECT IDENTITY(euf.following) FROM '.UserFollow::class.' euf WHERE euf.follower = :euf_user AND e.visibility = :euf_visibility)'
            )
                ->setParameter('euf_user', $user)
                ->setParameter('euf_visibility', VisibilityInterface::VISIBILITY_PRIVATE);
        } else {
            $qb->orWhere('e.user IS NULL');
        }

        $qb->setParameter('visibility', $criteria->visibility)
            ->setParameter('visible', VisibilityInterface::VISIBILITY_VISIBLE);

        $this->addTimeClause($qb, $criteria);
        $this->addStickyClause($qb, $criteria);
        $this->filter($qb, $criteria, $user);
        $this->addBannedHashtagClause($qb);

        return $qb;
    }

    private function addTimeClause(QueryBuilder $qb, EntryPageView $criteria): void
    {
        if (Criteria::TIME_ALL !== $criteria->time) {
            $since = $criteria->getSince();

            $qb->andWhere('e.createdAt > :time')
                ->setParameter('time', $since, Types::DATETIMETZ_IMMUTABLE);
        }
    }

    private function addStickyClause(QueryBuilder $qb, EntryPageView $criteria): void
    {
        if ($criteria->stickiesFirst) {
            if (1 === $criteria->page) {
                $qb->addOrderBy('e.sticky', \SortDirection::Descending);
            } else {
                $qb->andWhere($qb->expr()->eq('e.sticky', 'false'));
            }
        }
    }

    private function addBannedHashtagClause(QueryBuilder $qb): void
    {
        $dql = $this->getEntityManager()->createQueryBuilder()
            ->select('hl2')
            ->from(HashtagLink::class, 'hl2')
            ->join('hl2.hashtag', 'h2')
            ->where('h2.banned = true')
            ->andWhere('hl2.entry = e')
            ->getDQL();
        $qb->andWhere(
            $qb->expr()->not(
                $qb->expr()->exists($dql)
            )
        );
    }

    private function filter(QueryBuilder $qb, EntryPageView $criteria, ?User $user): QueryBuilder
    {
        if (Criteria::AP_LOCAL === $criteria->federation) {
            $qb->andWhere('e.apId IS NULL');
        } elseif (Criteria::AP_FEDERATED === $criteria->federation) {
            $qb->andWhere('e.apId IS NOT NULL');
        }

        if ($criteria->magazine) {
            $qb->andWhere('e.magazine = :magazine')
                ->setParameter('magazine', $criteria->magazine);
        }

        if ($criteria->user) {
            $qb->andWhere('e.user = :user')
                ->setParameter('user', $criteria->user);
        }

        if ($criteria->type and 'all' !== $criteria->type) {
            $qb->andWhere('e.type = :type')
                ->setParameter('type', $criteria->type);
        }

        if ($criteria->tag) {
            $qb->andWhere('t.tag = :tag')
                ->join('e.hashtags', 'h')
                ->join('h.hashtag', 't')
                ->setParameter('tag', $criteria->tag);
        }

        if ($criteria->domain) {
            $qb->andWhere('d.name = :domain')
                ->setParameter('domain', $criteria->domain);
        }

        if ($criteria->languages) {
            $qb->andWhere('e.lang IN (:languages)')
                ->setParameter('languages', $criteria->languages, ArrayParameterType::STRING);
        }

        if ($user && $criteria->subscribed) {
            $qb->andWhere(
                'e.magazine IN (SELECT IDENTITY(ms.magazine) FROM '.MagazineSubscription::class.' ms WHERE ms.user = :user)
                OR
                e.user IN (SELECT IDENTITY(uf.following) FROM '.UserFollow::class.' uf WHERE uf.follower = :user)
                OR
                e.domain IN (SELECT IDENTITY(ds.domain) FROM '.DomainSubscription::class.' ds WHERE ds.user = :user)
                OR
                e.user = :user
                OR
                EXISTS (SELECT 1 FROM '.HashtagSubscription::class.' hs INNER JOIN '.HashtagLink::class.' hsl ON hs.hashtag = hsl.hashtag WHERE hsl.entry = e AND hs.user = :user)'
            )
                ->setParameter('user', $user);
        }

        if ($criteria->moderated) {
            $qb->andWhere(
                'e.magazine IN (SELECT IDENTITY(mm.magazine) FROM '.Moderator::class.' mm WHERE mm.user = :user)'
            );
            $qb->setParameter('user', $user);
        }

        if ($criteria->favourite) {
            $qb->andWhere(
                'e.id IN (SELECT IDENTITY(mf.entry) FROM '.EntryFavourite::class.' mf WHERE mf.user = :user)'
            );
            $qb->setParameter('user', $user);
        }

        if ($user && (!$criteria->magazine || !$criteria->magazine->userIsModerator($user)) && !$criteria->moderated) {
            $qb->andWhere(
                'e.user NOT IN (SELECT IDENTITY(ub.blocked) FROM '.UserBlock::class.' ub WHERE ub.blocker = :blocker)'
            );

            $qb->andWhere(
                'e.magazine NOT IN (SELECT IDENTITY(mb.magazine) FROM '.MagazineBlock::class.' mb WHERE mb.user = :blocker)'
            );

            if (!$criteria->domain) {
                $qb->andWhere(
                    'e.domain IS null OR e.domain NOT IN (SELECT IDENTITY(db.domain) FROM '.DomainBlock::class.' db WHERE db.user = :blocker)'
                );
            }

            if (!$criteria->magazine) {
                $qb->andWhere(
                    'NOT EXISTS ('
                    .'SELECT 1 FROM '.InstanceBlock::class.' ib1 INNER JOIN '.Magazine::class.' ibm ON ib1.instanceDomain = ibm.apDomain '
                    .'WHERE ibm = e.magazine AND ib1.user = :blocker'
                    .') OR e.user = :blocker'
                );
            } else {
                $qb->andWhere(
                    'NOT EXISTS ('
                    .'SELECT 1 FROM '.InstanceBlock::class.' ib1 INNER JOIN '.Magazine::class.' ibm ON ib1.instanceDomain = ibm.apDomain '
                    .'WHERE ibm = e.magazine AND ib1.user = :blocker AND ibm.id != '.$criteria->magazine->getId()
                    .') OR e.user = :blocker'
                );
            }
            if (!$criteria->user) {
                $qb->andWhere(
                    'NOT EXISTS ('
                    .'SELECT 1 FROM '.InstanceBlock::class.' ib2 INNER JOIN '.User::class.' ibu ON ib2.instanceDomain = ibu.apDomain '
                    .'WHERE ibu = e.user AND ib2.user = :blocker'
                    .') OR e.user = :blocker'
                );
            } else {
                $qb->andWhere(
                    'NOT EXISTS ('
                    .'SELECT 1 FROM '.InstanceBlock::class.' ib2 INNER JOIN '.User::class.' ibu ON ib2.instanceDomain = ibu.apDomain '
                    .'WHERE ibu = e.user AND ib2.user = :blocker AND ibu.id != '.$criteria->user->getId()
                    .') OR e.user = :blocker'
                );
            }

            $qb->andWhere(
                '(NOT EXISTS ('
                .'SELECT 1 FROM '.HashtagBlock::class.' hb INNER JOIN '.HashtagLink::class.' hbl ON hb.hashtag = hbl.hashtag '
                .'WHERE hbl.entry = e AND hb.user = :blocker'
                .') OR e.user = :blocker)'
            );

            $qb->setParameter('blocker', $user);
        }

        if (!$user || $user->hideAdult) {
            $qb->andWhere('m.isAdult = :isAdult')
                ->andWhere('e.isAdult = :isAdult')
                ->setParameter('isAdult', false);
        }

        switch ($criteria->sortOption) {
            case Criteria::SORT_TOP:
                $qb->addOrderBy('e.score', \SortDirection::Descending);
                break;
            case Criteria::SORT_HOT:
                $qb->addOrderBy('e.ranking', \SortDirection::Descending);
                break;
            case Criteria::SORT_COMMENTED:
                $qb->addOrderBy('e.commentCount', \SortDirection::Descending);
                break;
            case Criteria::SORT_ACTIVE:
                $qb->addOrderBy('e.lastActive', \SortDirection::Descending);
                break;
            default:
        }

        $qb->addOrderBy('e.createdAt', Criteria::SORT_OLD === $criteria->sortOption ? \SortDirection::Ascending : \SortDirection::Descending);
        $qb->addOrderBy('e.id', \SortDirection::Descending);

        return $qb;
    }

    public function hydrate(Entry ...$entries): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->select('PARTIAL e.{id}')
            ->addSelect('u')
            ->addSelect('ua')
            ->addSelect('m')
            ->addSelect('mi')
            ->addSelect('d')
            ->addSelect('i')
            ->addSelect('b')
            ->from(Entry::class, 'e')
            ->join('e.user', 'u')
            ->join('e.magazine', 'm')
            ->join('e.domain', 'd')
            ->leftJoin('u.avatar', 'ua')
            ->leftJoin('m.icon', 'mi')
            ->leftJoin('e.image', 'i')
            ->leftJoin('e.badges', 'b')
            ->where('e IN (?1)')
            ->setParameter(1, $entries)
            ->getQuery()
            ->getResult();

        /* we don't need to hydrate all the votes and favourites. We only use the count saved in the entry entity
        if ($this->security->getUser()) {
            $this->_em->createQueryBuilder()
                ->select('PARTIAL e.{id}')
                ->addSelect('ev')
                ->addSelect('ef')
                ->from(Entry::class, 'e')
                ->leftJoin('e.favourites', 'ef')
                ->leftJoin('e.votes', 'ev')
                ->where('e IN (?1)')
                ->setParameter(1, $entries)
                ->getQuery()
                ->getResult();
        }
        */
    }

    public function countEntriesByMagazine(Magazine $magazine): int
    {
        return \intval(
            $this->createQueryBuilder('e')
                ->select('count(e.id)')
                ->where('e.magazine = :magazine')
                ->andWhere('e.visibility = :visibility')
                ->setParameter('magazine', $magazine)
                ->setParameter('visibility', VisibilityInterface::VISIBILITY_VISIBLE)
                ->getQuery()
                ->getSingleScalarResult()
        );
    }

    public function countEntryCommentsByMagazine(Magazine $magazine): int
    {
        return \intval(
            $this->createQueryBuilder('e')
                ->select('sum(e.commentCount)')
                ->where('e.magazine = :magazine')
                ->setParameter('magazine', $magazine)
                ->getQuery()
                ->getSingleScalarResult()
        );
    }

    public function findToDelete(User $user, int $limit): array
    {
        return $this->createQueryBuilder('e')
            ->where('e.visibility != :visibility')
            ->andWhere('e.user = :user')
            ->setParameter('visibility', VisibilityInterface::VISIBILITY_SOFT_DELETED)
            ->setParameter('user', $user)
            ->orderBy('e.id', \SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function findRelatedByTag(string $tag, ?int $limit = 1, ?User $user = null): array
    {
        $qb = $this->createQueryBuilder('e');

        $qb->andWhere('e.visibility = :visibility')
            ->andWhere('m.visibility = :visibility')
            ->andWhere('u.visibility = :visibility')
            ->andWhere('u.isDeleted = false')
            ->andWhere('u.apDiscoverable = true')
            ->andWhere('m.isAdult = false')
            ->andWhere('e.isAdult = false')
            ->andWhere('h.tag = :tag')
            ->join('e.magazine', 'm')
            ->join('e.user', 'u')
            ->join('e.hashtags', 'hl')
            ->join('hl.hashtag', 'h')
            ->orderBy('e.createdAt', \SortDirection::Descending)
            ->setParameter('visibility', VisibilityInterface::VISIBILITY_VISIBLE)
            ->setParameter('tag', $tag)
            ->setMaxResults($limit);

        if (null !== $user) {
            $qb->andWhere($qb->expr()->not($qb->expr()->exists($this->sqlHelpers->getBlockedMagazinesDql($user))))
                ->andWhere($qb->expr()->not($qb->expr()->exists($this->sqlHelpers->getBlockedUsersDql($user))));
            $qb->setParameter('user', $user);
        }

        return $qb->getQuery()
            ->getResult();
    }

    public function findRelatedByMagazine(string $name, ?int $limit = 1, ?User $user = null): array
    {
        $qb = $this->createQueryBuilder('e');

        $qb->where('m.name LIKE :name OR m.title LIKE :title')
            ->andWhere('e.visibility = :visibility')
            ->andWhere('m.visibility = :visibility')
            ->andWhere('u.visibility = :visibility')
            ->andWhere('u.isDeleted = false')
            ->andWhere('u.apDiscoverable = true')
            ->andWhere('m.isAdult = false')
            ->andWhere('e.isAdult = false')
            ->join('e.magazine', 'm')
            ->join('e.user', 'u')
            ->orderBy('e.createdAt', \SortDirection::Descending)
            ->setParameter('name', "%{$name}%")
            ->setParameter('title', "%{$name}%")
            ->setParameter('visibility', VisibilityInterface::VISIBILITY_VISIBLE)
            ->setMaxResults($limit);

        if (null !== $user) {
            $qb->andWhere($qb->expr()->not($qb->expr()->exists($this->sqlHelpers->getBlockedMagazinesDql($user))))
                ->andWhere($qb->expr()->not($qb->expr()->exists($this->sqlHelpers->getBlockedUsersDql($user))));
            $qb->setParameter('user', $user);
        }

        return $qb->getQuery()
            ->getResult();
    }

    public function findLast(int $limit, ?User $user = null): array
    {
        $qb = $this->createQueryBuilder('e');

        $qb = $qb->where('e.isAdult = false')
            ->andWhere('e.visibility = :visibility')
            ->andWhere('m.visibility = :visibility')
            ->andWhere('m.apDiscoverable = true')
            ->andWhere('u.visibility = :visibility')
            ->andWhere('u.apDiscoverable = true')
            ->andWhere('u.isDeleted = false')
            ->andWhere('m.isAdult = false');
        if ($this->settingsManager->get('MBIN_SIDEBAR_SECTIONS_RANDOM_LOCAL_ONLY')) {
            $qb = $qb->andWhere('m.apId IS NULL');
        }

        if (null !== $user) {
            $magazineBlocks = $this->sqlHelpers->getCachedUserMagazineBlocks($user);
            if (\sizeof($magazineBlocks) > 0) {
                $qb->andWhere($qb->expr()->not($qb->expr()->in('m.id', $magazineBlocks)));
            }
            $userBlocks = $this->sqlHelpers->getCachedUserBlocks($user);
            if (\sizeof($userBlocks) > 0) {
                $qb->andWhere($qb->expr()->not($qb->expr()->in('u.id', $userBlocks)));
            }
        }

        return $qb->join('e.magazine', 'm')
            ->join('e.user', 'u')
            ->orderBy('e.createdAt', \SortDirection::Descending)
            ->setParameter('visibility', VisibilityInterface::VISIBILITY_VISIBLE)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return Entry[]
     */
    public function findPinned(Magazine $magazine): array
    {
        return $this->createQueryBuilder('e')
            ->where('e.magazine = :m')
            ->andWhere('e.sticky = true')
            ->andWhere('e.visibility = :visibility')
            ->setParameter('m', $magazine)
            ->setParameter('visibility', VisibilityInterface::VISIBILITY_VISIBLE)
            ->getQuery()
            ->getResult()
        ;
    }

    private function countAll(EntryPageView|Criteria $criteria): int
    {
        return $this->cache->get(
            'entries_count_'.$criteria->magazine?->name,
            function (ItemInterface $item) use ($criteria): int {
                $item->expiresAfter(60);

                if (!$criteria->magazine) {
                    $query = $this->getEntityManager()->createQuery(
                        'SELECT COUNT(p.id) FROM App\Entity\Entry p WHERE p.visibility = :visibility'
                    )
                        ->setParameter('visibility', 'visible');
                } else {
                    $query = $this->getEntityManager()->createQuery(
                        'SELECT COUNT(p.id) FROM App\Entity\Entry p WHERE p.visibility = :visibility AND p.magazine = :magazine'
                    )
                        ->setParameter('visibility', 'visible')
                        ->setParameter('magazine', $criteria->magazine);
                }

                try {
                    return $query->getSingleScalarResult();
                } catch (NoResultException $e) {
                    return 0;
                }
            }
        );
    }

    public function findCross(Entry $entry): array
    {
        if (\strlen($entry->title) <= 10 && !$entry->url) {
            return [];
        }

        $qb = $this->createQueryBuilder('e');

        if ($entry->url) {
            $qb->where('e.url = :url')
                ->setParameter('url', $entry->url);
        } else {
            $qb->where('e.titleTs = TO_TSVECTOR(:tsLang, :title)')
                ->setParameter('title', $entry->title)
                ->setParameter('tsLang', $this->settingsManager->getSearchLang());
        }

        if ($entry->image) {
            $qb->leftJoin('e.image', 'i')
                ->andWhere('i = :img')
                ->setParameter('img', $entry->image);
        }

        $qb->andWhere('e.id != :id')
            ->andWhere('m.visibility = :visibility')
            ->andWhere('e.visibility = :visibility')
            ->andWhere('u.isDeleted = false')
            ->innerJoin('e.user', 'u')
            ->innerJoin('e.magazine', 'm')
            ->setParameter('id', $entry->getId())
            ->setParameter('visibility', VisibilityInterface::VISIBILITY_VISIBLE)
            ->orderBy('e.createdAt', \SortDirection::Descending)
            ->setMaxResults(5);

        return $qb->getQuery()->getResult();
    }
}
