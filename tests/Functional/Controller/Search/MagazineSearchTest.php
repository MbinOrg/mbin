<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Search;

use App\Tests\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

class MagazineSearchTest extends WebTestCase
{
    public function testMagazineListIsFiltered(): void
    {
        $this->loadExampleMagazines();

        $crawler = $this->client->request('GET', '/search/magazine');
        self::assertResponseIsSuccessful();
        $this->assertSelectorCount(0, '.page-search #content .magazines a');

        // unpaginated search
        $crawler = $this->client->submit(
            $crawler->filter('form[method=get]')->selectButton('')->form(['query' => 'mag'])
        );
        $actualMagazines = $crawler->filter('#content table .magazine-inline')->each(fn (Crawler $node) => $node->text());
        $this->assertSame(
            ['SearchTest-magazine-1', 'SearchTest-magazine-2', 'SearchTest-magazine-3', 'SearchTest-magazine-4'],
            $actualMagazines,
        );

        // paginated search
        $crawler = $this->client->submit(
            $crawler->filter('form[method=get]')->selectButton('')->form(['query' => 'forpagination'])
        );
        $actualMagazines = $crawler->filter('#content  table .magazine-inline')->each(fn (Crawler $node) => $node->text());
        self::assertCount(48, $actualMagazines);

        $expectedMagazines = [];
        for ($i = 1; $i <= 48; ++$i) {
            $expectedMagazines[] = 'SearchTest-forpagination-'.str_pad(''.$i, 2, '0', STR_PAD_LEFT);
        }
        $this->assertSame($expectedMagazines, $actualMagazines);

        self::assertSelectorExists('.page-search #content .pagination .pagination__item--next-page');
    }

    public function loadExampleMagazines(): void
    {
        $mags = [];

        $mags[] = $this->getMagazineByName('SearchTest-magazine-1');
        $mags[] = $this->getMagazineByName('SearchTest-magazine-2');
        $mags[] = $this->getMagazineByName('SearchTest-magazine-3');
        $mags[] = $this->getMagazineByName('SearchTest-magazine-4');
        $mags[] = $this->getMagazineByName('SearchTest-testing');

        for ($i = 1; $i <= 49; ++$i) {
            $mags[] = $this->getMagazineByName('SearchTest-forpagination-'.str_pad(''.$i, 2, '0', STR_PAD_LEFT));
        }

        $time = new \DateTimeImmutable('now + 1day');
        foreach ($mags as $mag) {
            $mag->lastActive = $time;
            $this->entityManager->persist($mag);
            $time = $time->sub(new \DateInterval('PT1M'));
        }
        $this->entityManager->flush();
    }
}
