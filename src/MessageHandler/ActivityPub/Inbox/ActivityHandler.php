<?php

declare(strict_types=1);

namespace App\MessageHandler\ActivityPub\Inbox;

use App\Entity\Instance;
use App\Entity\Magazine;
use App\Entity\User;
use App\Exception\InboxForwardingException;
use App\Exception\InvalidApObjectException;
use App\Exception\InvalidUserPublicKeyException;
use App\Message\ActivityPub\Inbox\ActivityMessage;
use App\Message\ActivityPub\Inbox\AddMessage;
use App\Message\ActivityPub\Inbox\AnnounceMessage;
use App\Message\ActivityPub\Inbox\BlockMessage;
use App\Message\ActivityPub\Inbox\CreateMessage;
use App\Message\ActivityPub\Inbox\DeleteMessage;
use App\Message\ActivityPub\Inbox\DislikeMessage;
use App\Message\ActivityPub\Inbox\FlagMessage;
use App\Message\ActivityPub\Inbox\FollowMessage;
use App\Message\ActivityPub\Inbox\LikeMessage;
use App\Message\ActivityPub\Inbox\LockMessage;
use App\Message\ActivityPub\Inbox\RemoveMessage;
use App\Message\ActivityPub\Inbox\UpdateMessage;
use App\Message\Contracts\MessageInterface;
use App\MessageHandler\MbinMessageHandler;
use App\Repository\InstanceRepository;
use App\Service\ActivityPub\ApHttpClientInterface;
use App\Service\ActivityPub\SignatureValidator;
use App\Service\ActivityPubManager;
use App\Service\RemoteInstanceManager;
use App\Service\SettingsManager;
use App\Utils\LogContext;
use App\Utils\UrlUtils;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
class ActivityHandler extends MbinMessageHandler
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly KernelInterface $kernel,
        private readonly SignatureValidator $signatureValidator,
        private readonly SettingsManager $settingsManager,
        private readonly MessageBusInterface $bus,
        private readonly ActivityPubManager $activityPubManager,
        private readonly ApHttpClientInterface $apHttpClient,
        private readonly InstanceRepository $instanceRepository,
        private readonly RemoteInstanceManager $remoteInstanceManager,
        private readonly LoggerInterface $logger,
        #[WithMonologChannel('extended_error')]
        protected readonly LoggerInterface $loggerEx,
    ) {
        parent::__construct($this->entityManager, $this->kernel);
    }

    public function __invoke(ActivityMessage $message): void
    {
        $this->workWrapper($message);
    }

    #[\Override]
    public function doWork(MessageInterface $message): void
    {
        if (!($message instanceof ActivityMessage)) {
            throw new \LogicException("ActivityHandler called, but is wasn\'t an ActivityMessage. Type: ".\get_class($message));
        }

        $payload = @json_decode($message->payload, true);

        if (null === $payload) {
            $this->loggerEx->warning('[ActivityHandler::doWork] Activity message from was empty or invalid JSON. Truncated content: {content}. Ignoring it.', [
                'content' => substr($message->payload ?? 'No payload provided', 0, 200),
            ]);
            throw new UnrecoverableMessageHandlingException('Activity message from was empty or invalid JSON');
        }

        if ($message->request && $message->headers) {
            try {
                $this->signatureValidator->validate($message->request, $message->headers, $message->payload);
            } catch (InboxForwardingException $exception) {
                $this->logger->info("[ActivityHandler::doWork] The message was forwarded by {receivedFrom}. Dispatching a new activity message '{origin}'", ['receivedFrom' => $exception->receivedFrom, 'origin' => $exception->realOrigin]);

                if (!$this->settingsManager->isBannedInstance($exception->realOrigin)) {
                    $body = $this->apHttpClient->getActivityObject($exception->realOrigin, false);
                    $this->bus->dispatch(new ActivityMessage($body));
                } else {
                    $this->logger->info('[ActivityHandler::doWork] The instance is banned, url: {url}', ['url' => $exception->realOrigin]);
                }

                return;
            } catch (InvalidUserPublicKeyException $exception) {
                $this->logger->warning("[ActivityHandler::doWork] Unable to extract public key for '{user}'.", ['user' => $exception->apProfileId]);

                return;
            }
        }

        if (null === ($payload['id'] ?? null)) {
            $this->loggerEx->warning('[ActivityHandler::doWork] Activity message has no id field which is required: {json}. Ignoring it.', [
                'json' => substr(json_encode($message->payload), 0, 600),
            ]);
            throw new UnrecoverableMessageHandlingException('Activity message has no id field');
        }

        $idHost = parse_url($payload['id'], PHP_URL_HOST);
        if ($idHost) {
            $instance = $this->instanceRepository->findOneBy(['domain' => $idHost]);
            if (!$instance) {
                $instance = new Instance($idHost);
                $instance->setLastSuccessfulReceive();
                $this->entityManager->persist($instance);
                $this->entityManager->flush();
            } else {
                $lastDate = $instance->getLastSuccessfulReceive();
                if ($lastDate < new \DateTimeImmutable('now - 5 minutes')) {
                    $instance->setLastSuccessfulReceive();
                    $this->entityManager->persist($instance);
                    $this->entityManager->flush();
                }
            }
            $this->remoteInstanceManager->updateInstance($instance);
        }

        $this->verifyActivityActorOrigin($payload);

        $senderHost = LogContext::host($payload['id']);
        if (isset($payload['payload'])) {
            $payload = $payload['payload'];
        }

        // Incoming activities can contain private messages. Inspect $payload in a local debugger if needed.
        $logContext = [
            'activity_type' => LogContext::type($payload['type'] ?? null) ?? 'untyped',
            'activity_id' => LogContext::identifier($payload['id'] ?? null) ?? 'unknown',
            'sender_host' => LogContext::host($payload['id'] ?? null) ?? $senderHost ?? 'unknown host',
        ];

        try {
            if (isset($payload['actor']) || isset($payload['attributedTo'])) {
                if (!$this->verifyInstanceDomain($payload['actor'] ?? $this->activityPubManager->getSingleActorFromAttributedTo($payload['attributedTo']))) {
                    return;
                }
                $user = $this->activityPubManager->findActorOrCreate($payload['actor'] ?? $this->activityPubManager->getSingleActorFromAttributedTo($payload['attributedTo']));
            } else {
                if (!$this->verifyInstanceDomain($payload['id'])) {
                    return;
                }
                $user = $this->activityPubManager->findActorOrCreate($payload['id']);
            }
        } catch (\Exception $e) {
            $this->logger->error('[ActivityHandler::doWork] Could not resolve actor for {activity_type} activity {activity_id} from {sender_host} ({exception_type})', $logContext + ['exception_type' => $e::class]);

            return;
        }

        if ($user instanceof User && $user->isBanned) {
            return;
        }

        if (null === $user) {
            $this->logger->warning('[ActivityHandler::doWork] Discarded {activity_type} activity {activity_id} from {sender_host}: no matching actor', $logContext);

            return;
        }

        $this->handle($payload);
    }

    private function handle(?array $payload)
    {
        if (\is_null($payload)) {
            return;
        }

        if ('Announce' === $payload['type']) {
            // we check for an array here, because boosts are announces with an url (string) as the object
            if (\is_array($payload['object'])) {
                $actorObject = $this->activityPubManager->findActorOrCreate($payload['actor']);
                if ($actorObject instanceof Magazine && $actorObject->lastOriginUpdate < (new \DateTimeImmutable())->modify('-3 hours')) {
                    if (isset($payload['object']['type']) && 'Create' === $payload['object']['type']) {
                        $actorObject->lastOriginUpdate = new \DateTimeImmutable();
                        $this->entityManager->persist($actorObject);
                        $this->entityManager->flush();
                    }
                }

                $payload = $payload['object'];
                $actor = $payload['actor'] ?? $payload['attributedTo'] ?? null;
                if ($actor) {
                    $user = $this->activityPubManager->findActorOrCreate($actor);
                    if ($user instanceof User && null === $user->apId) {
                        // don't do anything if we get an announce activity for something a local user did (unless it's a boost, see comment above)
                        $this->logger->warning('[ActivityHandler::handle] Ignoring this message because it announces an activity from a local user');

                        return;
                    }
                }
            }
        }

        $this->logger->debug('[ActivityHandler::handle] Handling {activity_type} activity {activity_id}', [
            'activity_type' => LogContext::type($payload['type'] ?? null) ?? 'untyped',
            'activity_id' => LogContext::identifier($payload['id'] ?? null) ?? 'with unknown ID',
        ]);

        switch ($payload['type']) {
            case 'Create':
                $this->bus->dispatch(new CreateMessage($payload['object'], fullCreatePayload: $payload));
                break;
            case 'Note':
            case 'Page':
            case 'Article':
            case 'Question':
            case 'Video':
                $this->bus->dispatch(new CreateMessage($payload));
                // no break
            case 'Announce':
                $this->bus->dispatch(new AnnounceMessage($payload));
                break;
            case 'Like':
                $this->bus->dispatch(new LikeMessage($payload));
                break;
            case 'Dislike':
                $this->bus->dispatch(new DislikeMessage($payload));
                break;
            case 'Follow':
                $this->bus->dispatch(new FollowMessage($payload));
                break;
            case 'Delete':
                $this->bus->dispatch(new DeleteMessage($payload));
                break;
            case 'Undo':
                $this->handleUndo($payload);
                break;
            case 'Accept':
            case 'Reject':
                $this->handleAcceptAndReject($payload);
                break;
            case 'Update':
                $this->bus->dispatch(new UpdateMessage($payload));
                break;
            case 'Add':
                $this->bus->dispatch(new AddMessage($payload));
                break;
            case 'Remove':
                $this->bus->dispatch(new RemoveMessage($payload));
                break;
            case 'Flag':
                $this->bus->dispatch(new FlagMessage($payload));
                break;
            case 'Block':
                $this->bus->dispatch(new BlockMessage($payload));
                break;
            case 'Lock':
                $this->bus->dispatch(new LockMessage($payload));
                break;
        }
    }

    private function handleUndo(array $payload): void
    {
        if (\is_array($payload['object'])) {
            $type = $payload['object']['type'];
        } else {
            $type = $payload['type'];
        }

        switch ($type) {
            case 'Follow':
                $this->bus->dispatch(new FollowMessage($payload));
                break;
            case 'Announce':
                $this->bus->dispatch(new AnnounceMessage($payload));
                break;
            case 'Like':
                $this->bus->dispatch(new LikeMessage($payload));
                break;
            case 'Dislike':
                $this->bus->dispatch(new DislikeMessage($payload));
                break;
            case 'Block':
                $this->bus->dispatch(new BlockMessage($payload));
                break;
            case 'Lock':
                $this->bus->dispatch(new LockMessage($payload));
                break;
        }
    }

    private function handleAcceptAndReject(array $payload): void
    {
        if (\is_array($payload['object'])) {
            $type = $payload['object']['type'];
        } else {
            $type = $payload['type'];
        }

        if ('Follow' === $type) {
            $this->bus->dispatch(new FollowMessage($payload));
        }
    }

    private function verifyInstanceDomain(?string $id): bool
    {
        if (!\is_null($id) && \in_array(
            str_replace('www.', '', parse_url($id, PHP_URL_HOST)),
            $this->instanceRepository->getBannedInstanceUrls()
        )) {
            return false;
        }

        return true;
    }

    private function verifyActivityActorOrigin(array $apObject): void
    {
        $id = $apObject['id'] ?? null;
        if (!\is_string($id)) {
            throw new InvalidApObjectException('AP Object is missing id', $apObject);
        }
        $objectOrigin = UrlUtils::getOrigin($id);
        if (!$objectOrigin) {
            throw new InvalidApObjectException('AP Object ID is an invalid URL', $apObject);
        }

        $actors = [];
        if (isset($apObject['actor'])) {
            $actors[] = $apObject['actor'];
        }
        if (isset($apObject['attributedTo'])) {
            $actors = [...$actors, ...$this->activityPubManager->getActorFromAttributedTo($apObject['attributedTo'], false)];
        }

        foreach ($actors as $actor) {
            if (\is_string($actor)) {
                $id = $actor;
            } elseif (\is_array($actor)) {
                $id = $actor['id'] ?? null;
            } else {
                throw new InvalidApObjectException('AP Object actor/attributedTo is malformed', $apObject);
            }

            if (!$id) {
                throw new InvalidApObjectException('AP Object actor/attributedTo is missing id', $apObject);
            }
            $actorOrigin = UrlUtils::getOrigin($id);
            if (!$actorOrigin) {
                throw new InvalidApObjectException('AP Object actor/attributedTo ID is an invalid URL', $apObject);
            }

            if ($actorOrigin !== $objectOrigin) {
                throw new InvalidApObjectException('AP Object and its actor/attributedTo have different origins', $apObject);
            }
        }

        $embeddedObjects = [];
        if (isset($apObject['object'])) {
            $embeddedObjects[] = $apObject['object'];
        }
        if (isset($apObject['payload'])) {
            $embeddedObjects[] = $apObject['payload'];
        }
        foreach ($embeddedObjects as $child) {
            if (\is_array($child) && isset($child['type'])) {
                $this->verifyActivityActorOrigin($child);
            }
        }
    }
}
