<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Api\Magazine\Moderate;

use App\DTO\ReportDto;
use App\Tests\Functional\Controller\Api\Magazine\MagazineRetrieveApiTest;
use App\Tests\WebTestCase;

class MagazineRetrieveReportsApiTest extends WebTestCase
{
    public const REPORT_RESPONSE_KEYS = ['reportId', 'type', 'magazine', 'reason', 'reported', 'reporting', 'subject', 'status', 'weight', 'createdAt', 'consideredAt', 'consideredBy'];

    public function testApiCannotRetrieveMagazineReportByIdAnonymous(): void
    {
        $user = $this->getUserByUsername('JohnDoe');
        $magazine = $this->getMagazineByName('test');
        $reportedUser = $this->getUserByUsername('hapless_fool');
        $entry = $this->getEntryByTitle('Report test', body: 'This is gonna be reported', magazine: $magazine, user: $reportedUser);

        $reportManager = $this->reportManager;
        $report = $reportManager->report(ReportDto::create($entry, 'I don\'t like it'), $user);
        $this->client->request('GET', "/api/moderate/magazine/{$magazine->getId()}/reports/{$report->getId()}");

        self::assertResponseStatusCodeSame(401);
    }

    public function testApiCannotRetrieveMagazineReportByIdWithoutScope(): void
    {
        $user = $this->getUserByUsername('JohnDoe');
        $this->client->loginUser($user);
        self::createOAuth2AuthCodeClient();
        $magazine = $this->getMagazineByName('test');
        $reportedUser = $this->getUserByUsername('hapless_fool');
        $entry = $this->getEntryByTitle('Report test', body: 'This is gonna be reported', magazine: $magazine, user: $reportedUser);

        $reportManager = $this->reportManager;
        $report = $reportManager->report(ReportDto::create($entry, 'I don\'t like it'), $user);

        $codes = self::getAuthorizationCodeTokenResponse($this->client);
        $token = $codes['token_type'].' '.$codes['access_token'];

        $this->client->request('GET', "/api/moderate/magazine/{$magazine->getId()}/reports/{$report->getId()}", server: ['HTTP_AUTHORIZATION' => $token]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testApiCannotRetrieveMagazineReportByIdIfNotMod(): void
    {
        $user = $this->getUserByUsername('JohnDoe');
        $this->client->loginUser($user);
        self::createOAuth2AuthCodeClient();
        $magazine = $this->getMagazineByName('test', $this->getUserByUsername('JaneDoe'));
        $reportedUser = $this->getUserByUsername('hapless_fool');
        $entry = $this->getEntryByTitle('Report test', body: 'This is gonna be reported', magazine: $magazine, user: $reportedUser);

        $reportManager = $this->reportManager;
        $report = $reportManager->report(ReportDto::create($entry, 'I don\'t like it'), $user);

        $codes = self::getAuthorizationCodeTokenResponse($this->client, scopes: 'read write moderate:magazine:reports:read');
        $token = $codes['token_type'].' '.$codes['access_token'];

        $this->client->request('GET', "/api/moderate/magazine/{$magazine->getId()}/reports/{$report->getId()}", server: ['HTTP_AUTHORIZATION' => $token]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testApiCanRetrieveMagazineReportById(): void
    {
        $user = $this->getUserByUsername('JohnDoe');
        $this->client->loginUser($user);
        self::createOAuth2AuthCodeClient();
        $magazine = $this->getMagazineByName('test');
        $reportedUser = $this->getUserByUsername('hapless_fool');
        $entry = $this->getEntryByTitle('Report test', body: 'This is gonna be reported', magazine: $magazine, user: $reportedUser);

        $reportManager = $this->reportManager;
        $report = $reportManager->report(ReportDto::create($entry, 'I don\'t like it'), $user);

        $codes = self::getAuthorizationCodeTokenResponse($this->client, scopes: 'read write moderate:magazine:reports:read');
        $token = $codes['token_type'].' '.$codes['access_token'];

        $this->client->request('GET', "/api/moderate/magazine/{$magazine->getId()}/reports/{$report->getId()}", server: ['HTTP_AUTHORIZATION' => $token]);

        self::assertResponseIsSuccessful();
        $jsonData = self::getJsonResponse($this->client);

        self::assertIsArray($jsonData);
        self::assertArrayKeysMatch(self::REPORT_RESPONSE_KEYS, $jsonData);
        self::assertEquals($report->reason, $jsonData['reason']);
        self::assertEquals('entry_report', $jsonData['type']);
        self::assertArrayKeysMatch(MagazineRetrieveApiTest::MAGAZINE_SMALL_RESPONSE_KEYS, $jsonData['magazine']);
        self::assertSame($magazine->getId(), $jsonData['magazine']['magazineId']);
        self::assertArrayKeysMatch(self::USER_SMALL_RESPONSE_KEYS, $jsonData['reported']);
        self::assertSame($reportedUser->getId(), $jsonData['reported']['userId']);
        self::assertArrayKeysMatch(self::USER_SMALL_RESPONSE_KEYS, $jsonData['reporting']);
        self::assertSame($user->getId(), $jsonData['reporting']['userId']);
        self::assertArrayKeysMatch(self::ENTRY_RESPONSE_KEYS, $jsonData['subject']);
        self::assertSame($entry->getId(), $jsonData['subject']['entryId']);
        self::assertEquals('pending', $jsonData['status']);
        self::assertSame(1, $jsonData['weight']);
        self::assertNull($jsonData['consideredAt']);
        self::assertNull($jsonData['consideredBy']);
        self::assertEqualsWithDelta($report->createdAt->getTimestamp(), \DateTimeImmutable::createFromFormat(\DateTimeImmutable::ATOM, $jsonData['createdAt'])->getTimestamp(), 10.0);
    }

    public function testApiCannotRetrieveMagazineReportsAnonymous(): void
    {
        $magazine = $this->getMagazineByName('test');
        $this->client->request('GET', "/api/moderate/magazine/{$magazine->getId()}/reports");

        self::assertResponseStatusCodeSame(401);
    }

    public function testApiCannotRetrieveMagazineReportsWithoutScope(): void
    {
        $this->client->loginUser($this->getUserByUsername('JohnDoe'));
        self::createOAuth2AuthCodeClient();
        $magazine = $this->getMagazineByName('test');

        $codes = self::getAuthorizationCodeTokenResponse($this->client);
        $token = $codes['token_type'].' '.$codes['access_token'];

        $this->client->request('GET', "/api/moderate/magazine/{$magazine->getId()}/reports", server: ['HTTP_AUTHORIZATION' => $token]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testApiCannotRetrieveMagazineReportsIfNotMod(): void
    {
        $this->client->loginUser($this->getUserByUsername('JohnDoe'));
        self::createOAuth2AuthCodeClient();

        $codes = self::getAuthorizationCodeTokenResponse($this->client, scopes: 'read write moderate:magazine:reports:read');
        $token = $codes['token_type'].' '.$codes['access_token'];

        $magazine = $this->getMagazineByName('test', $this->getUserByUsername('JaneDoe'));
        $this->client->request('GET', "/api/moderate/magazine/{$magazine->getId()}/reports", server: ['HTTP_AUTHORIZATION' => $token]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testApiCanRetrieveMagazineReports(): void
    {
        $user = $this->getUserByUsername('JohnDoe');
        $this->client->loginUser($user);
        self::createOAuth2AuthCodeClient();
        $magazine = $this->getMagazineByName('test');

        $reportedUser = $this->getUserByUsername('hapless_fool');
        $entry = $this->getEntryByTitle('Report test', body: 'This is gonna be reported', magazine: $magazine, user: $reportedUser);

        $reportManager = $this->reportManager;
        $report = $reportManager->report(ReportDto::create($entry, 'I don\'t like it'), $user);

        $codes = self::getAuthorizationCodeTokenResponse($this->client, scopes: 'read write moderate:magazine:reports:read');
        $token = $codes['token_type'].' '.$codes['access_token'];

        $this->client->request('GET', "/api/moderate/magazine/{$magazine->getId()}/reports", server: ['HTTP_AUTHORIZATION' => $token]);

        self::assertResponseIsSuccessful();
        $jsonData = self::getJsonResponse($this->client);

        self::assertIsArray($jsonData);
        self::assertArrayKeysMatch(self::PAGINATED_KEYS, $jsonData);
        self::assertIsArray($jsonData['pagination']);
        self::assertArrayKeysMatch(self::PAGINATION_KEYS, $jsonData['pagination']);
        self::assertSame(1, $jsonData['pagination']['count']);
        self::assertIsArray($jsonData['items']);
        self::assertCount(1, $jsonData['items']);

        self::assertArrayKeysMatch(self::REPORT_RESPONSE_KEYS, $jsonData['items'][0]);
        self::assertEquals($report->reason, $jsonData['items'][0]['reason']);
        self::assertEquals('entry_report', $jsonData['items'][0]['type']);
        self::assertArrayKeysMatch(MagazineRetrieveApiTest::MAGAZINE_SMALL_RESPONSE_KEYS, $jsonData['items'][0]['magazine']);
        self::assertSame($magazine->getId(), $jsonData['items'][0]['magazine']['magazineId']);
        self::assertArrayKeysMatch(self::USER_SMALL_RESPONSE_KEYS, $jsonData['items'][0]['reported']);
        self::assertSame($reportedUser->getId(), $jsonData['items'][0]['reported']['userId']);
        self::assertArrayKeysMatch(self::USER_SMALL_RESPONSE_KEYS, $jsonData['items'][0]['reporting']);
        self::assertSame($user->getId(), $jsonData['items'][0]['reporting']['userId']);
        self::assertArrayKeysMatch(self::ENTRY_RESPONSE_KEYS, $jsonData['items'][0]['subject']);
        self::assertSame($entry->getId(), $jsonData['items'][0]['subject']['entryId']);
        self::assertEquals('pending', $jsonData['items'][0]['status']);
        self::assertSame(1, $jsonData['items'][0]['weight']);
        self::assertNull($jsonData['items'][0]['consideredAt']);
        self::assertNull($jsonData['items'][0]['consideredBy']);
        self::assertEqualsWithDelta($report->createdAt->getTimestamp(), \DateTimeImmutable::createFromFormat(\DateTimeImmutable::ATOM, $jsonData['items'][0]['createdAt'])->getTimestamp(), 10.0);
    }

    public function testApiMagazineReportsRespectPerPage(): void
    {
        $user = $this->getUserByUsername('JohnDoe');
        $this->client->loginUser($user);
        self::createOAuth2AuthCodeClient();
        $magazine = $this->getMagazineByName('test');
        $reportedUser = $this->getUserByUsername('hapless_fool');
        foreach (['first', 'second', 'third'] as $title) {
            $entry = $this->getEntryByTitle($title, body: 'This is gonna be reported', magazine: $magazine, user: $reportedUser);
            $this->reportManager->report(ReportDto::create($entry, 'I don\'t like it'), $user);
        }

        $codes = self::getAuthorizationCodeTokenResponse($this->client, scopes: 'read write moderate:magazine:reports:read');
        $token = $codes['token_type'].' '.$codes['access_token'];

        $this->client->request('GET', "/api/moderate/magazine/{$magazine->getId()}/reports?perPage=1", server: ['HTTP_AUTHORIZATION' => $token]);

        self::assertResponseIsSuccessful();
        $jsonData = self::getJsonResponse($this->client);

        self::assertCount(1, $jsonData['items']);
        self::assertSame(3, $jsonData['pagination']['count']);
        self::assertSame(1, $jsonData['pagination']['perPage']);
        self::assertSame(3, $jsonData['pagination']['maxPage']);
    }
}
