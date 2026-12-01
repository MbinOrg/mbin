<?php

declare(strict_types=1);

namespace App\Command;

use App\Message\ActivityPub\Inbox\ActivityMessage;
use App\Service\ActivityPub\ApHttpClientInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(
    name: 'mbin:ap:import',
    description: 'This command allows you to import an AP resource.'
)]
class ApImportObject extends Command
{
    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly ApHttpClientInterface $client,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addArgument('url', InputArgument::REQUIRED);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $body = $this->client->getActivityObject($input->getArgument('url'), false);

        $this->bus->dispatch(new ActivityMessage($body));

        return Command::SUCCESS;
    }
}
