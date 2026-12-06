<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Contracts\MessageInterface;
use App\Message\LinkEmbedMessage;
use App\Repository\EmbedRepository;
use App\Service\EmbedService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class LinkEmbedHandler extends MbinMessageHandler
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly KernelInterface $kernel,
        private readonly EmbedRepository $embedRepository,
        private readonly EmbedService $embed,
        private readonly CacheItemPoolInterface $markdownCache,
    ) {
        parent::__construct($this->entityManager, $this->kernel);
    }

    public function __invoke(LinkEmbedMessage $message): void
    {
        $this->workWrapper($message);
    }

    #[\Override]
    public function doWork(MessageInterface $message): void
    {
        if (!($message instanceof LinkEmbedMessage)) {
            throw new \LogicException();
        }
        preg_match_all('#\bhttps?://[^,\s()<>]+(?:\([\w\d]+\)|([^,[:punct:]\s]|/))#', $message->body, $match);

        foreach ($match[0] as $url) {
            try {
                $valid = $this->embed->fetch($url)->isValid();
                if ($valid) {
                    $entity = new \App\Entity\Embed($url, true);
                    $this->embedRepository->add($entity);
                }
            } catch (\Exception $e) {
                $valid = false;
            }

            if (!$valid) {
                $entity = new \App\Entity\Embed($url, false);
                $this->embedRepository->add($entity);
            }
        }

        $this->markdownCache->deleteItem(hash('sha256', json_encode(['content' => $message->body])));
    }
}
