<?php

declare(strict_types=1);

namespace App\Service;

use App\DTO\MessageDto;
use App\Entity\Message;
use App\Entity\MessageThread;
use App\Entity\User;
use App\Exception\InvalidApPostException;
use App\Exception\InvalidWebfingerException;
use App\Exception\UserBlockedException;
use App\Exception\UserCannotReceiveDirectMessage;
use App\Exception\UserDeletedException;
use App\Message\ActivityPub\Outbox\CreateMessage;
use App\Repository\MessageThreadRepository;
use Doctrine\DBAL\Exception;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\Exception\LogicException;

class MessageManager
{
    public function __construct(
        private readonly MessageThreadRepository $messageThreadRepository,
        private readonly MessageBusInterface $bus,
        private readonly ActivityPubManager $activityPubManager,
        private readonly NotificationManager $notificationManager,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function toThread(MessageDto $dto, User $sender, User ...$receivers): MessageThread
    {
        $thread = new MessageThread($sender, ...$receivers);
        $thread->addMessage($this->toMessage($dto, $thread, $sender));

        $this->entityManager->persist($thread);
        $this->entityManager->flush();

        return $thread;
    }

    public function toExistingOrNewThread(MessageDto $dto, User $sender, User ...$receivers): MessageThread
    {
        $threads = $this->messageThreadRepository->findByParticipants([$sender, ...$receivers]);
        if (\count($threads) > 0) {
            $this->toMessage($dto, $threads[0], $sender);

            return $threads[0];
        }

        return $this->toThread($dto, $sender, ...$receivers);
    }

    public function toMessage(MessageDto $dto, MessageThread $thread, User $sender): Message
    {
        if ($sender->isDeleted || $sender->isTrashed() || $sender->isSoftDeleted()) {
            throw new UserDeletedException();
        }
        $message = new Message($thread, $sender, $dto->body, $dto->apId);

        foreach ($thread->participants as $participant) {
            if ($sender->getId() !== $participant->getId()) {
                if ($participant->isBlocked($sender)) {
                    throw new UserBlockedException();
                }
            }
        }

        $thread->setUpdatedAt();

        $this->entityManager->persist($thread);
        $this->entityManager->flush();

        $this->notificationManager->sendMessageNotification($message, $sender);
        $this->bus->dispatch(new CreateMessage($message->getId(), Message::class));

        return $message;
    }

    public function readMessages(MessageThread $thread, User $user): void
    {
        foreach ($thread->getNewMessages($user) as $message) {
            /*
             * @var Message $message
             */
            $this->readMessage($message, $user);
        }

        $this->entityManager->flush();
    }

    public function readMessage(Message $message, User $user, bool $flush = false): void
    {
        $message->status = Message::STATUS_READ;

        $this->notificationManager->readMessageNotification($message, $user);

        if ($flush) {
            $this->entityManager->flush();
        }
    }

    public function unreadMessage(Message $message, User $user, bool $flush = false): void
    {
        $message->status = Message::STATUS_NEW;

        $this->notificationManager->unreadMessageNotification($message, $user);

        if ($flush) {
            $this->entityManager->flush();
        }
    }

    public function canUserEditMessage(Message $message, User $user): bool
    {
        return $message->sender->apId === $user->apId || $message->sender->apDomain === $user->apDomain;
    }

    /**
     * @throws InvalidApPostException
     * @throws UserBlockedException
     * @throws InvalidArgumentException
     * @throws InvalidWebfingerException
     * @throws Exception
     * @throws UserDeletedException
     * @throws UserCannotReceiveDirectMessage
     */
    public function createMessage(array $object): MessageThread
    {
        $this->logger->debug('creating message from {o}', ['o' => $object]);
        $obj_to = \App\Utils\JsonldUtils::getArrayValue($object, 'to');
        $obj_cc = \App\Utils\JsonldUtils::getArrayValue($object, 'cc');
        $participantIds = array_merge($obj_to, $obj_cc);
        $participants = array_map(fn ($participant) => $this->activityPubManager->findActorOrCreate(\is_string($participant) ? $participant : $participant['id']), $participantIds);
        $author = $this->activityPubManager->findActorOrCreate($object['attributedTo']);

        if ($author->isDeleted || $author->isTrashed() || $author->isSoftDeleted()) {
            throw new UserDeletedException();
        }

        foreach ($participants as $participant) {
            if ($participant->isBlocked($author)) {
                throw new UserBlockedException();
            }
            if (!$participant->canReceiveDirectMessage($author)) {
                throw new UserCannotReceiveDirectMessage($author, $participant);
            }
        }

        $receivers = $participants;
        $participants[] = $author;
        foreach ($participants as $participant) {
            if (!($participant instanceof User)) {
                throw new LogicException('MessageManager::createMessage() got some non-users as participants: '.implode(', ', array_map(fn ($participant) => $participant->getApId(), $participants)));
            }
        }

        $message = new MessageDto();
        $message->body = $this->activityPubManager->extractMarkdownContent($object);
        $message->apId = $object['id'] ?? null;

        return $this->toExistingOrNewThread($message, $author, ...$receivers);
    }

    public function editMessage(Message $message, array $object): void
    {
        $this->logger->debug('editing message {m}', ['m' => $message->apId]);
        $newBody = $this->activityPubManager->extractMarkdownContent($object);
        if ($message->body !== $newBody) {
            $message->body = $newBody;
            $message->editedAt = new \DateTimeImmutable();
            $this->entityManager->persist($message);
            $this->entityManager->flush();
        }
    }

    /** @return string[] */
    public function findAudience(MessageThread $thread): array
    {
        $res = [];
        foreach ($thread->participants as /* @var User $participant */ $participant) {
            if ($participant->apId && !$participant->isDeleted && !$participant->isBanned) {
                $res[] = $participant->apInboxUrl;
            }
        }

        return array_unique($res);
    }
}
