<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\DTO\UserDto;
use App\Entity\User;
use App\Message\ActivityPub\Outbox\DeliverMessage;
use App\Message\Contracts\MessageInterface;
use App\Message\DeleteImageV2Message;
use App\Message\DeleteUserMessage;
use App\Service\ActivityPub\ActivityJsonBuilder;
use App\Service\ActivityPub\Wrapper\DeleteWrapper;
use App\Service\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
class DeleteUserHandler extends MbinMessageHandler
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly KernelInterface $kernel,
        private readonly UserManager $userManager,
        private readonly DeleteWrapper $deleteWrapper,
        private readonly MessageBusInterface $bus,
        private readonly EntityManagerInterface $entityManager,
        private readonly ActivityJsonBuilder $activityJsonBuilder,
    ) {
        parent::__construct($this->entityManager, $this->kernel);
    }

    public function __invoke(DeleteUserMessage $message): void
    {
        $this->workWrapper($message);
    }

    #[\Override]
    public function doWork(MessageInterface $message): void
    {
        if (!($message instanceof DeleteUserMessage)) {
            throw new \LogicException();
        }
        /** @var ?User $user */
        $user = $this->entityManager
            ->getRepository(User::class)
            ->find($message->id);

        if (!$user) {
            throw new UnrecoverableMessageHandlingException('User not found');
        } elseif ($user->isDeleted && null === $user->markedForDeletionAt) {
            // user already deleted
            return;
        }

        $isLocal = null === $user->apId;

        $privateKey = $user->getPrivateKey();
        $publicKey = $user->getPublicKey();

        $inboxes = $this->userManager->findAllKnownInboxesNotBannedNotDead();

        // note: email cannot be null. For remote accounts email is set to their 'handle@domain.tld' who knows why...
        $userDto = UserDto::create($user->username, email: $user->username, createdAt: $user->createdAt);
        $userDto->plainPassword = ''.time();
        if (!$isLocal) {
            $userDto->apId = $user->apId;
            $userDto->apProfileId = $user->apProfileId;
        }

        try {
            $this->userManager->detachAvatar($user);
        } catch (\Exception|\Error $e) {
            $this->logger->error("[ClearDeletedUserHandler::__invoke] Couldn't delete the avatar of {user} at '{path}': {message}", ['user' => $user->username, 'path' => $user->avatar?->filePath, 'message' => \get_class($e).': '.$e->getMessage()]);
        }
        try {
            $this->userManager->detachCover($user);
        } catch (\Exception|\Error $e) {
            $this->logger->error("[ClearDeletedUserHandler::__invoke] Couldn't delete the cover of {user} at '{path}': {message}", ['user' => $user->username, 'path' => $user->cover?->filePath, 'message' => \get_class($e).': '.$e->getMessage()]);
        }

        $imagesOfUser = $this->userManager->getAllImagesShaAndFilepathOfUser($user);
        $deleteImagesPayload = [];
        foreach ($imagesOfUser as $row) {
            $deleteImagesPayload[$row[0]] = $row[1];
        }

        $this->entityManager->beginTransaction();
        try {
            // delete the original user, so all the content is cascade deleted
            $this->entityManager->remove($user);
            $this->entityManager->flush();

            // recreate a user with the same name, so this handle is blocked
            $user = $this->userManager->create($userDto, verifyUserEmail: false, rateLimit: false, preApprove: true);
            $user->isDeleted = true;
            $user->markedForDeletionAt = null;
            $user->isVerified = false;

            if ($isLocal) {
                $user->privateKey = $privateKey;
                $user->publicKey = $publicKey;
            }

            $this->entityManager->persist($user);
            $this->entityManager->flush();

            if ($isLocal) {
                $this->sendDeleteMessages($inboxes, $user);
            }

            $this->entityManager->commit();
        } catch (\Exception $e) {
            $this->entityManager->rollback();

            throw $e;
        }

        // dispatch at end or else reference-check would keep images
        // because of the reference check this call can be safely placed outside the try{}
        try {
            $this->bus->dispatch(new DeleteImageV2Message($deleteImagesPayload));
        } catch (\Exception $e) {
            $this->logger->error('DeleteUserHandler: error while dispatching DeleteImageV2Message: {t} {m}', ['t' => \get_class($e), 'm' => $e->getMessage()]);
        }
    }

    private function sendDeleteMessages(array $targetInboxes, User $deletedUser): void
    {
        if (null !== $deletedUser->apId) {
            return;
        }

        $activity = $this->deleteWrapper->buildForUser($deletedUser);
        $message = $this->activityJsonBuilder->buildActivityJson($activity);

        foreach ($targetInboxes as $inbox) {
            $this->bus->dispatch(new DeliverMessage($inbox, $message));
        }
    }
}
