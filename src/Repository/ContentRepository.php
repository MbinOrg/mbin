<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Contracts\VisibilityInterface;
use App\Entity\Entry;
use App\Entity\Post;
use App\Entity\User;
use App\Factory\ExtendedContentPopulationTransformerFactory;
use App\Pagination\Cursor\CursorPagination;
use App\Pagination\Cursor\CursorPaginationInterface;
use App\Pagination\Cursor\NativeQueryCursorAdapter;
use App\Pagination\NativeQueryAdapter;
use App\Pagination\Pagerfanta;
use App\Service\SettingsManager;
use App\Utils\SqlHelpers;
use Doctrine\DBAL\Exception;
use Doctrine\ORM\EntityManagerInterface;
use Pagerfanta\PagerfantaInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Contracts\Cache\CacheInterface;

class ContentRepository
{
    public const int PER_PAGE = 25;

    public function __construct(
        private readonly Security $security,
        private readonly EntityManagerInterface $entityManager,
        private readonly ExtendedContentPopulationTransformerFactory $contentPopulationTransformerFactory,
        private readonly SettingsManager $settingsManager,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
        private readonly KernelInterface $kernel,
    ) {
    }

    public function findByCriteria(Criteria $criteria, ?User $loggedInUser = null): PagerfantaInterface
    {
        $query = $this->getQueryAndParameters($criteria, false, $loggedInUser);
        $conn = $this->entityManager->getConnection();

        $numResults = null;
        if ('test' !== $this->kernel->getEnvironment() && !$criteria->magazine && !$criteria->moderated && !$criteria->favourite && Criteria::TIME_ALL === $criteria->time && Criteria::AP_ALL === $criteria->federation && 'all' === $criteria->type) {
            // pre-set the results to 1000 pages for queries not very limited by the parameters so the count query is not being executed
            $numResults = 1000 * ($criteria->perPage ?? self::PER_PAGE);
        }
        $fanta = new Pagerfanta(new NativeQueryAdapter(
            $conn,
            $query['sql'],
            $query['parameters'],
            numOfResults: $numResults,
            transformer: $this->contentPopulationTransformerFactory->create($criteria, $this->security->getUser()),
            cache: $this->cache
        ));
        $fanta->setMaxPerPage($criteria->perPage ?? self::PER_PAGE);
        $fanta->setCurrentPage($criteria->page);

        return $fanta;
    }

    /**
     * @template-covariant TCursor
     *
     * @param TCursor|null $currentCursor
     *
     * @return CursorPaginationInterface<Entry|Post,TCursor>
     *
     * @throws Exception
     */
    public function findByCriteriaCursored(Criteria $criteria, mixed $currentCursor, mixed $currentCursor2 = null, ?User $loggedInUser = null): CursorPaginationInterface
    {
        $query = $this->getQueryAndParameters($criteria, true, $loggedInUser);
        $conn = $this->entityManager->getConnection();
        $orderings = $this->getOrderings($criteria);
        $start = new \DateTimeImmutable();
        $start = $start->setTimestamp(0);

        $fanta = new CursorPagination(
            new NativeQueryCursorAdapter(
                $conn,
                $query['sql'],
                $this->getCursorWhereFromCriteria($criteria),
                $this->getCursorWhereInvertedFromCriteria($criteria),
                join(',', $orderings),
                join(',', SqlHelpers::invertOrderings($orderings)),
                $query['parameters'],
                $this->getSecondaryCursorWhereFromCriteria($criteria),
                $this->getSecondaryCursorWhereFromCriteriaInverted($criteria),
                'c.created_at DESC',
                'c.created_at',
                transformer: $this->contentPopulationTransformerFactory->create($criteria, $this->security->getUser()),
            ),
            $this->getCursorFieldFromCriteria($criteria),
            $criteria->perPage ?? self::PER_PAGE,
            'createdAt',
            $start,
        );
        $fanta->setCurrentPage($currentCursor ?? $this->guessInitialCursor($criteria->sortOption), $currentCursor2 ?? new \DateTimeImmutable('now + 1 minute'));

        return $fanta;
    }

    /**
     * @return array{sql: string, parameters: array}>
     */
    private function getQueryAndParameters(Criteria $criteria, bool $addCursor, ?User $user): array
    {
        $includeEntries = Criteria::CONTENT_COMBINED === $criteria->content || Criteria::CONTENT_THREADS === $criteria->content;
        $includePosts = Criteria::CONTENT_COMBINED === $criteria->content || Criteria::CONTENT_MICROBLOG === $criteria->content;
        $includeEntryComments = $this->settingsManager->getDto()->MBIN_FEED_ALLOW_ENTRY_COMMENTS && $criteria->subscribed && Criteria::CONTENT_COMBINED === $criteria->content && $criteria->includeBoosts;
        $includePostComments = $this->settingsManager->getDto()->MBIN_FEED_ALLOW_POST_COMMENTS && $criteria->subscribed && $includePosts && $criteria->includeBoosts;

        $parameters = [
            'visible' => VisibilityInterface::VISIBILITY_VISIBLE,
            'private' => VisibilityInterface::VISIBILITY_PRIVATE,
        ];

        /** @var ?User $user */
        $user = $user ?? $this->security->getUser();
        $currenFilterLists = $user?->getCurrentFilterLists() ?? [];
        $parameters['loggedInUser'] = $user?->getId();

        $timeClause = '';
        if ($criteria->time && Criteria::TIME_ALL !== $criteria->time) {
            $timeClause = 'c.created_at >= :time';
            $parameters['time'] = $criteria->getSince();
        }

        $magazineClause = '';
        if ($criteria->magazine) {
            $magazineClause = 'c.magazine_id = :magazine';
            $parameters['magazine'] = $criteria->magazine->getId();
        }

        $userClause = '';
        if ($criteria->user) {
            $userClause = 'c.user_id = :user';
            $parameters['user'] = $criteria->user->getId();
        }

        $hashtagClauseEntry = '';
        $hashtagClausePost = '';
        $hashtagClauseEntryComment = '';
        $hashtagClausePostComment = '';
        if ($criteria->tag) {
            $hashtagClauseEntry = 'EXISTS (SELECT * FROM hashtag_link hl INNER JOIN hashtag h ON hl.hashtag_id = h.id WHERE hl.entry_id = c.id AND h.tag = :hashtag)';
            $hashtagClausePost = 'EXISTS (SELECT * FROM hashtag_link hl INNER JOIN hashtag h ON hl.hashtag_id = h.id WHERE hl.post_id = c.id AND h.tag = :hashtag)';
            $hashtagClauseEntryComment = 'EXISTS (SELECT * FROM hashtag_link hl INNER JOIN hashtag h ON hl.hashtag_id = h.id WHERE hl.entry_comment_id = c.id AND h.tag = :hashtag)';
            $hashtagClausePostComment = 'EXISTS (SELECT * FROM hashtag_link hl INNER JOIN hashtag h ON hl.hashtag_id = h.id WHERE hl.post_comment_id = c.id AND h.tag = :hashtag)';
            $parameters['hashtag'] = $criteria->tag;
        }

        $federationClause = '';
        if (Criteria::AP_LOCAL === $criteria->federation) {
            $federationClause = 'c.ap_id IS NULL';
        } elseif (Criteria::AP_FEDERATED === $criteria->federation) {
            $federationClause = 'c.ap_id IS NOT NULL';
        }

        $domainClausePost = '';
        $domainClauseEntry = '';
        if ($criteria->domain) {
            $domainClauseEntry = 'd.name = :domain';
            $parameters['domain'] = $criteria->domain;
            $domainClausePost = 'false';
        }

        $languagesClause = '';
        if ($criteria->languages) {
            $languagesClause = 'c.lang IN (:languages)';
            $parameters['languages'] = $criteria->languages;
        }

        $contentTypeClauseEntry = '';
        $contentTypeClausePost = '';
        if ($criteria->type && 'all' !== $criteria->type) {
            $contentTypeClauseEntry = 'c.type = :type';
            $contentTypeClausePost = 'false';
            $parameters['type'] = $criteria->type;
        }

        $contentClauseEntry = '';
        $contentClausePost = '';
        if (Criteria::CONTENT_COMBINED !== $criteria->content) {
            if (Criteria::CONTENT_THREADS === $criteria->content) {
                $contentClausePost = 'false';
            } elseif (Criteria::CONTENT_MICROBLOG === $criteria->content) {
                $contentClauseEntry = 'false';
            } else {
                throw new \LogicException("cannot handle content of type $criteria->content");
            }
        }

        if (null !== $criteria->cachedUserFollows) {
            $parameters['cachedUserFollows'] = $criteria->cachedUserFollows;
        }

        $subClausePost = '';
        $subClauseEntry = '';
        $subClauseEntryComment = '';
        $subClausePostComment = '';
        $selectPostBoosted = '';
        $selectEntryBoosted = '';
        $selectPostCommentBoosted = '';
        $selectEntryCommentBoosted = '';
        if ($user && $criteria->subscribed) {
            $clauseFragmentHashtag = '';
            // only include the subclause if there are (/ might be) subscriptions
            if (null === $criteria->cachedUserSubscribedHashtags || !empty($criteria->cachedUserSubscribedHashtags)) {
                if (null === $criteria->cachedUserSubscribedHashtags) {
                    $clauseFragmentHashtag = ' OR EXISTS (SELECT 1 FROM hashtag_subscription hs INNER JOIN hashtag_link hl ON hs.hashtag_id = hl.hashtag_id WHERE hs.user_id = :loggedInUser AND hl.%hl_type%_id = c.id)';
                } else {
                    $clauseFragmentHashtag = ' OR EXISTS (SELECT 1 FROM hashtag_link hl WHERE hl.%hl_type%_id = c.id AND hl.hashtag_id IN (:cachedUserSubscribedHashtags))';
                    $parameters['cachedUserSubscribedHashtags'] = $criteria->cachedUserSubscribedHashtags;
                }
            }

            $subClausePost = 'c.user_id = :loggedInUser'
                .$clauseFragmentHashtag
                .(null === $criteria->cachedUserSubscribedMagazines ?
                    ' OR EXISTS (SELECT 1 FROM magazine_subscription ms WHERE ms.user_id = :loggedInUser AND ms.magazine_id = c.magazine_id)' :
                    ' OR c.magazine_id IN (:cachedUserSubscribedMagazines)')
                .(null === $criteria->cachedUserFollows ?
                    ' OR EXISTS (SELECT 1 FROM user_follow uf WHERE uf.follower_id = :loggedInUser AND uf.following_id = c.user_id)' :
                    ' OR c.user_id IN (:cachedUserFollows)');
            $subClauseEntry = $subClausePost
                .(null === $criteria->cachedUserSubscribedDomains ?
                    ' OR EXISTS (SELECT 1 FROM domain_subscription ds WHERE ds.domain_id = c.domain_id AND ds.user_id = :loggedInUser)' :
                    ' OR c.domain_id IN (:cachedUserSubscribedDomains)');

            $subClausePost = str_replace('%hl_type%', 'post', $subClausePost);
            $subClauseEntry = str_replace('%hl_type%', 'entry', $subClauseEntry);

            if ($criteria->includeBoosts) {
                $repliesCommonWhere = 'c.user_id = :loggedInUser'
                    .(null === $criteria->cachedUserFollows ?
                        ' OR EXISTS (SELECT 1 FROM user_follow uf WHERE uf.follower_id = :loggedInUser AND uf.following_id = c.user_id)' :
                        ' OR c.user_id IN (:cachedUserFollows)');

                if ($criteria->includeCommentsWithSubscribedHashtag) {
                    // only include the subclause if there are (/ might be) subscriptions
                    if (null === $criteria->cachedUserSubscribedHashtags || !empty($criteria->cachedUserSubscribedHashtags)) {
                        if (null === $criteria->cachedUserSubscribedHashtags) {
                            $repliesCommonWhere .= ' OR EXISTS (SELECT 1 FROM hashtag_subscription hs INNER JOIN hashtag_link hl ON hs.hashtag_id = hl.hashtag_id WHERE hs.user_id = :loggedInUser AND hl.%hl_type%_id = c.id)';
                        } else {
                            $repliesCommonWhere .= ' OR EXISTS (SELECT 1 FROM hashtag_link hl WHERE hl.%hl_type%_id = c.id AND hl.hashtag_id IN (:cachedUserSubscribedHashtags))';
                            $parameters['cachedUserSubscribedHashtags'] = $criteria->cachedUserSubscribedHashtags;
                        }
                    }
                }

                $boostCheckTpl = null === $criteria->cachedUserFollows ?
                    'EXISTS (SELECT 1 FROM user_follow uf RIGHT OUTER JOIN %v_type%_vote v ON uf.following_id = v.user_id WHERE c.id = v.%fk_type%_id AND (uf.follower_id = :loggedInUser OR v.user_id = :loggedInUser) AND v.choice = 1)' :
                    'EXISTS (SELECT 1 FROM %v_type%_vote v WHERE c.id = v.%fk_type%_id AND (v.user_id IN (:cachedUserFollows) OR v.user_id = :loggedInUser) AND v.choice = 1)';

                $subClauseEntryComment = $repliesCommonWhere.' OR '.str_replace('%v_type%', 'entry_comment', str_replace('%fk_type%', 'comment', $boostCheckTpl));
                $subClausePostComment = $repliesCommonWhere.' OR '.str_replace('%v_type%', 'post_comment', str_replace('%fk_type%', 'comment', $boostCheckTpl));

                if ($criteria->includeCommentsWithSubscribedHashtag) {
                    $subClauseEntryComment = str_replace('%hl_type%', 'entry_comment', $subClauseEntryComment);
                    $subClausePostComment = str_replace('%hl_type%', 'post_comment', $subClausePostComment);
                }

                $subClausePost = $subClausePost.' OR '.str_replace('%v_type%', 'post', str_replace('%fk_type%', 'post', $boostCheckTpl));
                $subClauseEntry = $subClauseEntry.' OR '.str_replace('%v_type%', 'entry', str_replace('%fk_type%', 'entry', $boostCheckTpl));

                $selectPostBoosted = ', '.str_replace('%v_type%', 'post', str_replace('%fk_type%', 'post', $boostCheckTpl)).' AS was_boosted';
                $selectEntryBoosted = ', '.str_replace('%v_type%', 'entry', str_replace('%fk_type%', 'entry', $boostCheckTpl)).' AS was_boosted';
                $selectPostCommentBoosted = ', '.str_replace('%v_type%', 'post_comment', str_replace('%fk_type%', 'comment', $boostCheckTpl)).' AS was_boosted';
                $selectEntryCommentBoosted = ', '.str_replace('%v_type%', 'entry_comment', str_replace('%fk_type%', 'comment', $boostCheckTpl)).' AS was_boosted';
            }

            if (null !== $criteria->cachedUserSubscribedMagazines) {
                $parameters['cachedUserSubscribedMagazines'] = $criteria->cachedUserSubscribedMagazines;
            }
            if (null !== $criteria->cachedUserSubscribedDomains && $includeEntries) {
                $parameters['cachedUserSubscribedDomains'] = $criteria->cachedUserSubscribedDomains;
            }
        }

        $modClause = '';
        if ($user && $criteria->moderated) {
            if (null === $criteria->cachedUserModeratedMagazines) {
                $modClause = 'EXISTS (SELECT * FROM moderator mod WHERE mod.magazine_id = c.magazine_id AND mod.user_id = :loggedInUser)';
            } else {
                $modClause = 'c.magazine_id IN (:cachedUserModeratedMagazines)';
                $parameters['cachedUserModeratedMagazines'] = $criteria->cachedUserModeratedMagazines;
            }
        }

        $allClause = '';
        $allClauseU = '';
        if (!$criteria->moderated && !$criteria->subscribed && !$criteria->magazine && !$criteria->user && !$criteria->domain && !$criteria->tag) {
            // hide all posts from non-discoverable users and magazines from /all (and only from there)
            $allClause = 'm.ap_discoverable = true OR m.ap_discoverable IS NULL';
            $allClauseU = 'u.ap_discoverable = true OR u.ap_discoverable IS NULL';
        }

        $favClauseEntry = '';
        $favClausePost = '';
        $favClauseEntryComment = '';
        $favClausePostComment = '';
        if ($user && $criteria->favourite) {
            $favClauseEntry = 'EXISTS (SELECT * FROM favourite f WHERE f.entry_id = c.id AND f.user_id = :loggedInUser)';
            $favClausePost = 'EXISTS (SELECT * FROM favourite f WHERE f.post_id = c.id AND f.user_id = :loggedInUser)';
            $favClauseEntryComment = 'EXISTS (SELECT * FROM favourite f WHERE f.entry_comment_id = c.id AND f.user_id = :loggedInUser)';
            $favClausePostComment = 'EXISTS (SELECT * FROM favourite f WHERE f.post_comment_id = c.id AND f.user_id = :loggedInUser)';
        }

        $blockingClausePost = '';
        $blockingClauseEntry = '';
        $instanceBlockClauseUser = '';
        $instanceBlockClauseMagazine = '';
        $blockingClausePostComment = '';
        $blockingClauseEntryComment = '';
        if ($user && (!$criteria->magazine || !$criteria->magazine->userIsModerator($user)) && !$criteria->moderated) {
            if (null === $criteria->cachedUserBlocks) {
                $blockingClausePost = 'NOT EXISTS (SELECT * FROM user_block ub WHERE ub.blocker_id = :loggedInUser AND ub.blocked_id = c.user_id)';
            } else {
                $blockingClausePost = 'c.user_id NOT IN (:cachedUserBlocks)';
                $parameters['cachedUserBlocks'] = $criteria->cachedUserBlocks;
            }

            if (!$criteria->domain) {
                if (null === $criteria->cachedUserBlockedMagazines) {
                    $blockingClausePost .= ' AND NOT EXISTS (SELECT * FROM magazine_block mb WHERE mb.magazine_id = c.magazine_id AND mb.user_id = :loggedInUser)';
                } else {
                    $blockingClausePost .= ' AND (m IS NULL OR c.magazine_id NOT IN (:cachedUserBlockedMagazines))';
                    $parameters['cachedUserBlockedMagazines'] = $criteria->cachedUserBlockedMagazines;
                }
            }

            if (null === $criteria->cachedUserBlockedDomains) {
                $blockingClauseEntry = $blockingClausePost.' AND NOT EXISTS (SELECT * FROM domain_block db WHERE db.user_id = :loggedInUser AND db.domain_id = c.domain_id)';
            } else {
                $blockingClauseEntry = $blockingClausePost.' AND (c.domain_id IS NULL OR c.domain_id NOT IN (:cachedUserBlockedDomains))';
                if ($includeEntries) {
                    $parameters['cachedUserBlockedDomains'] = $criteria->cachedUserBlockedDomains;
                }
            }

            $blockingClauseEntryComment = $blockingClausePost;
            $blockingClausePostComment = $blockingClausePost;

            // only include the subclause if there are (/ might be) blocks
            if (null === $criteria->cachedUserBlockedHashtags || !empty($criteria->cachedUserBlockedHashtags)) {
                if (null === $criteria->cachedUserBlockedHashtags) {
                    $blockingClauseEntry = $blockingClauseEntry.' AND NOT EXISTS (SELECT 1 FROM hashtag_link hl INNER JOIN hashtag_block hb ON hl.hashtag_id = hb.hashtag_id WHERE hl.entry_id = c.id AND hb.user_id = :loggedInUser)';
                    $blockingClausePost = $blockingClausePost.' AND NOT EXISTS (SELECT 1 FROM hashtag_link hl INNER JOIN hashtag_block hb ON hl.hashtag_id = hb.hashtag_id WHERE hl.post_id = c.id AND hb.user_id = :loggedInUser)';
                    $blockingClauseEntryComment = $blockingClauseEntryComment.' AND NOT EXISTS (SELECT 1 FROM hashtag_link hl INNER JOIN hashtag_block hb ON hl.hashtag_id = hb.hashtag_id WHERE hl.entry_comment_id = c.id AND hb.user_id = :loggedInUser)';
                    $blockingClausePostComment = $blockingClausePostComment.' AND NOT EXISTS (SELECT 1 FROM hashtag_link hl INNER JOIN hashtag_block hb ON hl.hashtag_id = hb.hashtag_id WHERE hl.post_comment_id = c.id AND hb.user_id = :loggedInUser)';
                } else {
                    $blockingClauseEntry = $blockingClauseEntry.' AND NOT EXISTS (SELECT 1 FROM hashtag_link hl WHERE hl.entry_id = c.id AND hl.hashtag_id IN (:cachedUserBlockedHashtags))';
                    $blockingClausePost = $blockingClausePost.' AND NOT EXISTS (SELECT 1 FROM hashtag_link hl WHERE hl.post_id = c.id AND hl.hashtag_id IN (:cachedUserBlockedHashtags))';
                    $blockingClauseEntryComment = $blockingClauseEntryComment.' AND NOT EXISTS (SELECT 1 FROM hashtag_link hl WHERE hl.entry_comment_id = c.id AND hl.hashtag_id IN (:cachedUserBlockedHashtags))';
                    $blockingClausePostComment = $blockingClausePostComment.' AND NOT EXISTS (SELECT 1 FROM hashtag_link hl WHERE hl.post_comment_id = c.id AND hl.hashtag_id IN (:cachedUserBlockedHashtags))';

                    $parameters['cachedUserBlockedHashtags'] = $criteria->cachedUserBlockedHashtags;
                }
            }

            $blockingClauseEntry = "(c.user_id = :loggedInUser OR ($blockingClauseEntry))";
            $blockingClausePost = "(c.user_id = :loggedInUser OR ($blockingClausePost))";
            $blockingClauseEntryComment = "(c.user_id = :loggedInUser OR ($blockingClauseEntryComment))";
            $blockingClausePostComment = "(c.user_id = :loggedInUser OR ($blockingClausePostComment))";

            if (null === $criteria->cachedUserBlockedInstances) {
                if (!$criteria->user) {
                    $instanceBlockClauseUser = 'u.ap_domain IS NULL OR NOT EXISTS (SELECT id FROM instance_block ib WHERE ib.user_id = :loggedInUser AND ib.instance_domain = u.ap_domain)';
                }
                if (!$criteria->magazine) {
                    $instanceBlockClauseMagazine = 'm.ap_domain IS NULL OR NOT EXISTS (SELECT id FROM instance_block ib WHERE ib.user_id = :loggedInUser AND ib.instance_domain = m.ap_domain)';
                }
            } else {
                $instanceBlocksParamNeeded = false;
                if (!$criteria->user) {
                    $instanceBlockClauseUser = 'u.ap_domain IS NULL OR u.ap_domain NOT IN (:cachedUserBlockedInstances)';
                    $instanceBlocksParamNeeded = true;
                }
                if (!$criteria->magazine) {
                    $instanceBlockClauseMagazine = 'm.ap_domain IS NULL OR m.ap_domain NOT IN (:cachedUserBlockedInstances)';
                    $instanceBlocksParamNeeded = true;
                }
                if ($instanceBlocksParamNeeded) {
                    $parameters['cachedUserBlockedInstances'] = $criteria->cachedUserBlockedInstances;
                }
            }
        }

        $hideAdultClause = '';
        if ($user && $user->hideAdult) {
            $hideAdultClause = 'c.is_adult = FALSE AND m.is_adult = FALSE';
        }

        $visibilityClauseM = 'm.visibility = :visible';
        if (null === $criteria->cachedUserFollows) {
            $visibilityClauseC = 'c.visibility = :visible OR (c.visibility = :private AND EXISTS (SELECT * FROM user_follow uf WHERE uf.follower_id = :loggedInUser AND uf.following_id = c.user_id))';
        } else {
            $visibilityClauseC = 'c.visibility = :visible OR (c.visibility = :private AND c.user_id IN (:cachedUserFollows))';
        }

        $filterClauseEntry = '';
        $filterClausePost = '';
        $filterClauseComments = '';
        if (\sizeof($currenFilterLists) > 0) {
            $listOrsEntry = [];
            $listOrsPost = [];
            $listOrsComments = [];
            $i = 0;
            foreach ($currenFilterLists as $filterList) {
                foreach ($filterList->words as $filterListWord) {
                    $word = $filterListWord['word'];
                    $exact = $filterListWord['exactMatch'];
                    if ($exact) {
                        if ($filterList->feeds) {
                            $listOrsEntry[] = "(c.title LIKE :word$i)";
                            $listOrsEntry[] = "(c.body LIKE :word$i)";
                            $listOrsPost[] = "(c.body LIKE :word$i)";
                        }
                        if ($filterList->comments) {
                            $listOrsComments[] = "(c.body LIKE :word$i)";
                        }
                    } else {
                        if ($filterList->feeds) {
                            $listOrsEntry[] = "(c.title ILIKE :word$i)";
                            $listOrsEntry[] = "(c.body ILIKE :word$i)";
                            $listOrsPost[] = "(c.body ILIKE :word$i)";
                        }
                        if ($filterList->comments) {
                            $listOrsComments[] = "(c.body ILIKE :word$i)";
                        }
                    }
                    if ($filterList->feeds || ($filterList->comments && ($includeEntryComments || $includePostComments))) {
                        $parameters["word$i"] = '%'.$word.'%';
                    }
                    ++$i;
                }
            }
            if (\sizeof($listOrsEntry) > 0) {
                $filterClauseEntry = 'NOT ('.implode(' OR ', $listOrsEntry).') OR c.user_id = :loggedInUser';
            }
            if (\sizeof($listOrsPost) > 0) {
                $filterClausePost = 'NOT ('.implode(' OR ', $listOrsPost).') OR c.user_id = :loggedInUser';
            }
            if (\sizeof($listOrsComments) > 0) {
                $filterClauseComments = 'NOT ('.implode(' OR ', $listOrsComments).') OR c.user_id = :loggedInUser';
            }
        }

        $deletedClause = 'u.is_deleted = false';
        $visibilityClauseU = 'u.visibility = :visible';

        $entryWhere = SqlHelpers::makeWhereString([
            $contentClauseEntry,
            $timeClause,
            $magazineClause,
            $userClause,
            $hashtagClauseEntry,
            $federationClause,
            $domainClauseEntry,
            $languagesClause,
            $contentTypeClauseEntry,
            $subClauseEntry,
            $modClause,
            $favClauseEntry,
            $blockingClauseEntry,
            $instanceBlockClauseMagazine,
            $hideAdultClause,
            $visibilityClauseM,
            $visibilityClauseC,
            $allClause,
            $addCursor ? '%cursor% OR (%cursor2%)' : '',
            $filterClauseEntry,
        ]);

        $postWhere = SqlHelpers::makeWhereString([
            $contentClausePost,
            $timeClause,
            $magazineClause,
            $userClause,
            $hashtagClausePost,
            $federationClause,
            $domainClausePost,
            $languagesClause,
            $contentTypeClausePost,
            $subClausePost,
            $modClause,
            $favClausePost,
            $blockingClausePost,
            $instanceBlockClauseMagazine,
            $hideAdultClause,
            $visibilityClauseM,
            $visibilityClauseC,
            $allClause,
            $addCursor ? '%cursor% OR (%cursor2%)' : '',
            $filterClausePost,
        ]);

        $entryCommentWhere = SqlHelpers::makeWhereString([
            $contentClauseEntry,
            $timeClause,
            $magazineClause,
            $userClause,
            $hashtagClauseEntryComment,
            $federationClause,
            $domainClausePost,
            $languagesClause,
            $subClauseEntryComment,
            $modClause,
            $favClauseEntryComment,
            $blockingClauseEntryComment,
            $instanceBlockClauseMagazine,
            $hideAdultClause,
            $visibilityClauseM,
            $visibilityClauseC,
            $allClause,
            $addCursor ? '%cursor% OR (%cursor2%)' : '',
            $filterClauseComments,
        ]);

        $postCommentWhere = SqlHelpers::makeWhereString([
            $contentClausePost,
            $timeClause,
            $magazineClause,
            $userClause,
            $hashtagClausePostComment,
            $federationClause,
            $domainClausePost,
            $languagesClause,
            $contentTypeClausePost,
            $subClausePostComment,
            $modClause,
            $favClausePostComment,
            $blockingClausePostComment,
            $instanceBlockClauseMagazine,
            $hideAdultClause,
            $visibilityClauseM,
            $visibilityClauseC,
            $allClause,
            $addCursor ? '%cursor% OR (%cursor2%)' : '',
            $filterClauseComments,
        ]);

        $outerWhere = SqlHelpers::makeWhereString([
            $visibilityClauseU,
            $deletedClause,
            $allClauseU,
            $instanceBlockClauseUser,
            $addCursor ? '%cursor% OR (%cursor2%)' : '',
        ]);

        $orderings = $addCursor ? ['%cursorSort%', '%cursorSort2%'] : $this->getOrderings($criteria);

        $orderBy = 'ORDER BY '.join(', ', $orderings);
        // only join domain if we are explicitly looking at one
        $domainJoin = $criteria->domain ? 'LEFT JOIN domain d ON d.id = c.domain_id' : '';

        $entrySql = "SELECT c.id, 'entry' as type, c.type as content_type, c.created_at, c.last_boosted_at, c.ranking, c.score, c.comment_count, c.sticky, c.last_active, c.user_id $selectEntryBoosted FROM entry c
            LEFT JOIN magazine m ON c.magazine_id = m.id
            $domainJoin
            $entryWhere";
        $postSql = "SELECT c.id, 'post' as type, 'microblog' as content_type, c.created_at, c.last_boosted_at, c.ranking, c.score, c.comment_count, c.sticky, c.last_active, c.user_id $selectPostBoosted FROM post c
            LEFT JOIN magazine m ON c.magazine_id = m.id
            $postWhere";
        $entryCommentSql = "SELECT c.id, 'entry_comment' as type, 'microblog' as content_type, c.created_at, c.last_boosted_at, 0 as ranking, 0 as score, 0 as comment_count, false as sticky, c.last_active, c.user_id $selectEntryCommentBoosted FROM entry_comment c
            LEFT JOIN magazine m ON c.magazine_id = m.id
            $entryCommentWhere";
        $postCommentSql = "SELECT c.id, 'post_comment' as type, 'microblog' as content_type, c.created_at, c.last_boosted_at, 0 as ranking, 0 as score, 0 as comment_count, false as sticky, c.last_active, c.user_id $selectPostCommentBoosted FROM post_comment c
            LEFT JOIN magazine m ON c.magazine_id = m.id
            $postCommentWhere";

        $innerLimit = $addCursor ? 'LIMIT :innerLimit' : '';
        $innerSql = '';
        if (Criteria::CONTENT_THREADS === $criteria->content) {
            if ($includeEntryComments) {
                $innerSql = "($entrySql $orderBy $innerLimit) UNION ALL ($entryCommentSql $orderBy $innerLimit)";
            } else {
                $innerSql = "$entrySql $orderBy $innerLimit";
            }
        } elseif (Criteria::CONTENT_MICROBLOG === $criteria->content) {
            if ($includePostComments) {
                $innerSql = "($postSql $orderBy $innerLimit) UNION ALL ($postCommentSql $orderBy $innerLimit)";
            } else {
                $innerSql = "$postSql $orderBy $innerLimit";
            }
        } else { // Criteria::CONTENT_COMBINED
            $innerSql = "($entrySql $orderBy $innerLimit) UNION ALL ($postSql $orderBy $innerLimit)";
            if ($includeEntryComments) {
                $innerSql .= " UNION ALL ($entryCommentSql $orderBy $innerLimit)";
            }
            if ($includePostComments) {
                $innerSql .= " UNION ALL ($postCommentSql $orderBy $innerLimit)";
            }
        }

        $sql = "SELECT c.* FROM ($innerSql) c
            INNER JOIN \"user\" u ON c.user_id = u.id
            $outerWhere
            $orderBy";

        if (!str_contains($sql, ':loggedInUser')) {
            $parameters = array_filter($parameters, fn ($key) => 'loggedInUser' !== $key, mode: ARRAY_FILTER_USE_KEY);
        }

        $rewritten = SqlHelpers::rewriteArrayParameters($parameters, $sql);

        $this->logger->debug('{s} | {p}', ['s' => $sql, 'p' => $parameters]);
        $this->logger->debug('Rewritten to: {s} | {p}', ['p' => $rewritten['parameters'], 's' => $rewritten['sql']]);

        return $rewritten;
    }

    private function getCursorFieldFromCriteria(Criteria $criteria): string
    {
        return match ($criteria->sortOption) {
            Criteria::SORT_TOP => 'score',
            Criteria::SORT_HOT => 'ranking',
            Criteria::SORT_COMMENTED => 'commentCount',
            Criteria::SORT_ACTIVE => 'lastActive',
            default => $criteria->includeBoosts ? 'lastBoostedAt' : 'createdAt',
        };
    }

    private function getCursorWhereFromCriteria(Criteria $criteria): string
    {
        return match ($criteria->sortOption) {
            Criteria::SORT_TOP => 'c.score < :cursor',
            Criteria::SORT_HOT => 'c.ranking < :cursor',
            Criteria::SORT_COMMENTED => 'c.comment_count < :cursor',
            Criteria::SORT_ACTIVE => 'c.last_active < :cursor',
            Criteria::SORT_OLD => $criteria->includeBoosts ? 'c.last_boosted_at > :cursor' : 'c.created_at > :cursor',
            default => $criteria->includeBoosts ? 'c.last_boosted_at < :cursor' : 'c.created_at < :cursor',
        };
    }

    private function getCursorWhereInvertedFromCriteria(Criteria $criteria): string
    {
        return match ($criteria->sortOption) {
            Criteria::SORT_TOP => 'c.score > :cursor',
            Criteria::SORT_HOT => 'c.ranking > :cursor',
            Criteria::SORT_COMMENTED => 'c.comment_count > :cursor',
            Criteria::SORT_ACTIVE => 'c.last_active > :cursor',
            Criteria::SORT_OLD => $criteria->includeBoosts ? 'c.last_boosted_at < :cursor' : 'c.created_at < :cursor',
            default => $criteria->includeBoosts ? 'c.last_boosted_at >= :cursor' : 'c.created_at >= :cursor',
        };
    }

    private function getSecondaryCursorWhereFromCriteria(Criteria $criteria): string
    {
        return match ($criteria->sortOption) {
            Criteria::SORT_TOP => 'c.score = :cursor AND c.created_at < :cursor2',
            Criteria::SORT_HOT => 'c.ranking = :cursor AND c.created_at < :cursor2',
            Criteria::SORT_COMMENTED => 'c.comment_count = :cursor AND c.created_at < :cursor2',
            Criteria::SORT_ACTIVE => 'c.last_active = :cursor AND c.created_at < :cursor2',
            default => 'FALSE',
        };
    }

    private function getSecondaryCursorWhereFromCriteriaInverted(Criteria $criteria): string
    {
        return match ($criteria->sortOption) {
            Criteria::SORT_TOP => 'c.score = :cursor AND c.created_at >= :cursor2',
            Criteria::SORT_HOT => 'c.ranking = :cursor AND c.created_at >= :cursor2',
            Criteria::SORT_COMMENTED => 'c.comment_count = :cursor AND c.created_at >= :cursor2',
            Criteria::SORT_ACTIVE => 'c.last_active = :cursor AND c.created_at >= :cursor2',
            default => 'FALSE',
        };
    }

    public function guessInitialCursor(string $sortOption): mixed
    {
        return match ($sortOption) {
            Criteria::SORT_TOP, Criteria::SORT_HOT, Criteria::SORT_COMMENTED => 2147483647, // postgresql max int
            Criteria::SORT_OLD => (new \DateTimeImmutable())->setTimestamp(0),
            default => new \DateTimeImmutable('now + 1 minute'),
        };
    }

    private function getOrderings(Criteria $criteria): array
    {
        $orderings = [];

        if ($criteria->stickiesFirst) {
            $orderings[] = 'sticky DESC';
        }

        switch ($criteria->sortOption) {
            case Criteria::SORT_TOP:
                $orderings[] = 'score DESC';
                break;
            case Criteria::SORT_HOT:
                $orderings[] = 'ranking DESC';
                break;
            case Criteria::SORT_COMMENTED:
                $orderings[] = 'comment_count DESC';
                break;
            case Criteria::SORT_ACTIVE:
                $orderings[] = 'last_active DESC';
                break;
            default:
        }

        switch ($criteria->sortOption) {
            case Criteria::SORT_OLD:
                $orderings[] = $criteria->includeBoosts ? 'last_boosted_at ASC' : 'created_at ASC';
                break;
            case Criteria::SORT_NEW:
            default:
                $orderings[] = $criteria->includeBoosts ? 'last_boosted_at DESC' : 'created_at DESC';
        }

        return $orderings;
    }
}
