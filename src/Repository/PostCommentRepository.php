<?php

// SPDX-FileCopyrightText: Copyright (c) 2016-2017 Emma <emma1312@protonmail.ch>
//
// SPDX-License-Identifier: Zlib

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Contracts\VisibilityInterface;
use App\Entity\HashtagBlock;
use App\Entity\HashtagLink;
use App\Entity\HashtagSubscription;
use App\Entity\Image;
use App\Entity\InstanceBlock;
use App\Entity\Magazine;
use App\Entity\MagazineBlock;
use App\Entity\MagazineSubscription;
use App\Entity\Post;
use App\Entity\PostComment;
use App\Entity\User;
use App\Entity\UserBlock;
use App\Entity\UserFollow;
use App\PageView\PostCommentPageView;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Pagerfanta\Doctrine\ORM\QueryAdapter;
use Pagerfanta\Exception\NotValidCurrentPageException;
use Pagerfanta\Pagerfanta;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @method PostComment|null find($id, $lockMode = null, $lockVersion = null)
 * @method PostComment|null findOneBy(array $criteria, array $orderBy = null)
 * @method PostComment[]    findAll()
 * @method PostComment[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class PostCommentRepository extends ServiceEntityRepository
{
    public const PER_PAGE = 15;

    public function __construct(
        ManagerRegistry $registry,
        private readonly Security $security,
    ) {
        parent::__construct($registry, PostComment::class);
    }

    public function findByCriteria(PostCommentPageView $criteria, ?User $loggedInUser = null): Pagerfanta
    {
        //        return $this->createQueryBuilder('pc')
        //            ->orderBy('pc.createdAt', \SortDirection::Descending)
        //            ->setMaxResults(10)
        //            ->getQuery()
        //            ->getResult();
        $pagerfanta = new Pagerfanta(
            new QueryAdapter(
                $this->getCommentQueryBuilder($criteria, $loggedInUser),
                false
            )
        );

        try {
            $pagerfanta->setMaxPerPage($criteria->perPage ?? self::PER_PAGE);
            $pagerfanta->setCurrentPage($criteria->page);
        } catch (NotValidCurrentPageException $e) {
            throw new NotFoundHttpException();
        }

        return $pagerfanta;
    }

    private function getCommentQueryBuilder(PostCommentPageView $criteria, ?User $user): QueryBuilder
    {
        $user = $user ?? $this->security->getUser();

        $qb = $this->createQueryBuilder('c')
            ->select('c', 'u')
            ->join('c.user', 'u')
            ->andWhere('c.visibility IN (:visibility)')
            ->andWhere('u.visibility = :visible');

        if ($user && VisibilityInterface::VISIBILITY_VISIBLE === $criteria->visibility) {
            $qb->orWhere(
                'c.user IN (SELECT IDENTITY(cuf.following) FROM '.UserFollow::class.' cuf WHERE cuf.follower = :cUser AND c.visibility = :cVisibility)'
            )
                ->setParameter('cUser', $user)
                ->setParameter('cVisibility', VisibilityInterface::VISIBILITY_PRIVATE);
        }

        $qb->setParameter(
            'visibility',
            [
                VisibilityInterface::VISIBILITY_SOFT_DELETED,
                VisibilityInterface::VISIBILITY_VISIBLE,
                VisibilityInterface::VISIBILITY_TRASHED,
            ]
        )
            ->setParameter('visible', VisibilityInterface::VISIBILITY_VISIBLE);

        $this->addTimeClause($qb, $criteria);
        $this->filter($qb, $criteria, $user);
        $this->addBannedHashtagClause($qb);

        if ($user instanceof User) {
            $this->filterWords($qb, $user);
        }

        return $qb;
    }

    private function addTimeClause(QueryBuilder $qb, Criteria $criteria): void
    {
        if (Criteria::TIME_ALL !== $criteria->time) {
            $since = $criteria->getSince();

            $qb->andWhere('c.createdAt > :time')
                ->setParameter('time', $since, Types::DATETIMETZ_IMMUTABLE);
        }
    }

    private function addBannedHashtagClause(QueryBuilder $qb): void
    {
        $dql = $this->getEntityManager()->createQueryBuilder()
            ->select('hl2')
            ->from(HashtagLink::class, 'hl2')
            ->join('hl2.hashtag', 'h2')
            ->where('h2.banned = true')
            ->andWhere('hl2.postComment = c')
            ->getDQL();
        $qb->andWhere($qb->expr()->not($qb->expr()->exists($dql)));
    }

    private function filter(QueryBuilder $qb, PostCommentPageView $criteria, ?User $user): void
    {
        if ($criteria->post) {
            $qb->andWhere('c.post = :post')
                ->setParameter('post', $criteria->post);
        }

        if ($criteria->magazine) {
            $qb->join('c.post', 'p', Join::WITH, 'p.magazine = :magazine');
            $qb->setParameter('magazine', $criteria->magazine);
        }

        if ($criteria->languages) {
            $qb->andWhere('c.lang IN (:languages)')
                ->setParameter('languages', $criteria->languages, ArrayParameterType::STRING);
        }

        if ($criteria->user) {
            $qb->andWhere('c.user = :user')
                ->setParameter('user', $criteria->user);
        }

        if ($criteria->tag) {
            $qb->andWhere('t.tag = :tag')
                ->join('c.hashtags', 'h')
                ->join('h.hashtag', 't')
                ->setParameter('tag', $criteria->tag);
        }

        if ($user && $criteria->subscribed) {
            $qb->andWhere(
                'c.magazine IN (SELECT IDENTITY(ms.magazine) FROM '.MagazineSubscription::class.' ms WHERE ms.user = :follower)
                OR
                c.user IN (SELECT IDENTITY(uf.following) FROM '.UserFollow::class.' uf WHERE uf.follower = :follower)
                OR
                c.user = :follower
                OR
                EXISTS (SELECT 1 FROM '.HashtagSubscription::class.' hs INNER JOIN '.HashtagLink::class.' hsl ON hs.hashtag = hsl.hashtag WHERE hsl.postComment = c AND hs.user = :follower)'
            );
            $qb->setParameter('follower', $user);
        }

        if ($user && !$criteria->moderated) {
            $qb->andWhere(
                'c.user NOT IN (SELECT IDENTITY(ub.blocked) FROM '.UserBlock::class.' ub WHERE ub.blocker = :blocker)'
            );

            $qb->andWhere(
                'c.magazine NOT IN (SELECT IDENTITY(mb.magazine) FROM '.MagazineBlock::class.' mb WHERE mb.user = :blocker)'
            );

            if (!$criteria->magazine) {
                $qb->andWhere(
                    'NOT EXISTS ('
                    .'SELECT 1 FROM '.InstanceBlock::class.' ib1 INNER JOIN '.Magazine::class.' ibm ON ib1.instanceDomain = ibm.apDomain '
                    .'WHERE ibm = c.magazine AND ib1.user = :blocker'
                    .') OR c.user = :blocker'
                );
            } else {
                $qb->andWhere(
                    'NOT EXISTS ('
                    .'SELECT 1 FROM '.InstanceBlock::class.' ib1 INNER JOIN '.Magazine::class.' ibm ON ib1.instanceDomain = ibm.apDomain '
                    .'WHERE ibm = c.magazine AND ib1.user = :blocker AND ibm.id != '.$criteria->magazine->getId()
                    .') OR c.user = :blocker'
                );
            }
            if (!$criteria->user) {
                $qb->andWhere(
                    'NOT EXISTS ('
                    .'SELECT 1 FROM '.InstanceBlock::class.' ib2 INNER JOIN '.User::class.' ibu ON ib2.instanceDomain = ibu.apDomain '
                    .'WHERE ibu = c.user AND ib2.user = :blocker'
                    .') OR c.user = :blocker'
                );
            } else {
                $qb->andWhere(
                    'NOT EXISTS ('
                    .'SELECT 1 FROM '.InstanceBlock::class.' ib2 INNER JOIN '.User::class.' ibu ON ib2.instanceDomain = ibu.apDomain '
                    .'WHERE ibu = c.user AND ib2.user = :blocker AND ibu.id != '.$criteria->user->getId()
                    .') OR c.user = :blocker'
                );
            }

            $qb->andWhere(
                '(NOT EXISTS ('
                .'SELECT 1 FROM '.HashtagBlock::class.' hb INNER JOIN '.HashtagLink::class.' hbl ON hb.hashtag = hbl.hashtag '
                .'WHERE hbl.postComment = c AND hb.user = :blocker'
                .') OR c.user = :blocker)'
            );

            $qb->setParameter('blocker', $user);
        }

        if ($criteria->onlyParents) {
            $qb->andWhere('c.parent IS NULL');
        }

        switch ($criteria->sortOption) {
            case Criteria::SORT_HOT:
            case Criteria::SORT_TOP:
                $qb->orderBy('c.upVotes + c.favouriteCount', \SortDirection::Descending);
                break;
            case Criteria::SORT_ACTIVE:
                $qb->orderBy('c.lastActive', \SortDirection::Descending);
                break;
            case Criteria::SORT_NEW:
                $qb->orderBy('c.createdAt', \SortDirection::Descending);
                break;
            case Criteria::SORT_OLD:
                $qb->orderBy('c.createdAt', \SortDirection::Ascending);
                break;
            default:
                $qb->addOrderBy('c.lastActive', \SortDirection::Descending);
        }

        $qb->addOrderBy('c.createdAt', \SortDirection::Descending);
        $qb->addOrderBy('c.id', \SortDirection::Descending);
    }

    private function filterWords(QueryBuilder $qb, User $user): QueryBuilder
    {
        $i = 0;
        foreach ($user->getCurrentFilterLists() as $list) {
            if (!$list->comments) {
                continue;
            }

            foreach ($list->words as $word) {
                if ($word['exactMatch']) {
                    $qb->andWhere("NOT (c.body LIKE :word$i) or c.user = :filterUser")
                        ->setParameter("word$i", '%'.$word['word'].'%');
                } else {
                    $qb->andWhere("NOT (lower(c.body) LIKE lower(:word$i)) or c.user = :filterUser")
                        ->setParameter("word$i", '%'.$word['word'].'%');
                }
                ++$i;
            }
        }
        if ($i > 0) {
            $qb->setParameter('filterUser', $user);
        }

        return $qb;
    }

    /**
     * @return Image[]
     */
    public function findImagesByPost(Post $post): array
    {
        $results = $this->createQueryBuilder('c')
            ->addSelect('i')
            ->innerJoin('c.image', 'i')
            ->andWhere('c.post = :post')
            ->setParameter('post', $post)
            ->getQuery()
            ->getResult();

        return array_map(fn (PostComment $comment) => $comment->image, $results);
    }

    public function hydrateChildren(PostComment ...$comments): void
    {
        $qb = $this->createQueryBuilder('c')
            ->andWhere('c.root IN (:ids)')
            ->setParameter('ids', $comments);

        $criteria = new PostCommentPageView(1, $this->security);
        $criteria->onlyParents = false;
        $this->filter($qb, $criteria, $this->security->getUser());

        $children = $qb->getQuery()->getResult();
        $this->hydrate(...$children);
    }

    public function hydrate(PostComment ...$comment): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->select('PARTIAL c.{id}')
            ->addSelect('u')
            ->addSelect('m')
            ->addSelect('i')
            ->from(PostComment::class, 'c')
            ->join('c.user', 'u')
            ->join('c.magazine', 'm')
            ->leftJoin('c.image', 'i')
            ->where('c IN (?1)')
            ->setParameter(1, $comment)
            ->getQuery()
            ->getResult();

        /* we don't need to hydrate all the votes and favourites. We only use the count saved in the PostComment entity
        if ($this->security->getUser()) {
            $this->_em->createQueryBuilder()
                ->select('PARTIAL c.{id}')
                ->from(PostComment::class, 'c')
                ->leftJoin('c.votes', 'cv')
                ->leftJoin('c.favourites', 'cf')
                ->where('c IN (?1)')
                ->setParameter(1, $comment)
                ->getQuery()
                ->getResult();
        }
        */
    }
}
