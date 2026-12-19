<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\MentionManager;
use App\Service\SettingsManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class MentionManagerTest extends WebTestCase
{
    #[DataProvider('provider')]
    public function testExtract(string $input, ?array $output): void
    {
        // Create a SettingsManager mock
        $settingsManagerMock = $this->createMock(SettingsManager::class);

        // Configure the stubs
        $settingsManagerMock->expects($this->never())->method('get')->with('KBIN_DOMAIN');
        $settingsManagerMock->expects($this->never())->method('getValue')->with('KBIN_DOMAIN');

        // Replace the actual setting service with the mock in the container
        $this->getContainer()->set(SettingsManager::class, $settingsManagerMock);
        $manager = $this->getContainer()->get(MentionManager::class);
        $this->assertEquals($output, $manager->extract($input));
    }

    public static function provider(): array
    {
        return [
            ['Lorem @john ipsum', ['@john']],
            ['@john lorem ipsum', ['@john']],
            ['Lorem ipsum@john', null],
            ['Lorem [@john](https://already.resolved.ap.url) ipsum', ['@john']],
            ['Lorem @john@some.instance Ipsum', ['@john@some.instance']],
            ['Lorem https://some.instance/@john/12345 ipsum', null], // post on another instance
            ['Lorem https://some.instance/@john@other.instance/12345 ipsum', null], // AP post on another instance
        ];
    }
}
