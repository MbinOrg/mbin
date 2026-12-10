<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Api\User;

use App\DTO\UserSettingsDto;
use App\DTO\UserStylesDto;
use App\Entity\User;
use App\Enums\EDirectMessageSettings;
use App\Enums\EFrontContentOptions;
use App\Repository\Criteria;
use App\Tests\WebTestCase;

class UserUpdateApiTest extends WebTestCase
{
    public function testApiCannotUpdateCurrentUserProfileWithoutScope(): void
    {
        self::createOAuth2AuthCodeClient();
        $testUser = $this->getUserByUsername('JohnDoe');
        $this->client->loginUser($testUser);
        $codes = self::getAuthorizationCodeTokenResponse($this->client, scopes: 'read user:profile:read');

        $this->client->jsonRequest(
            'PUT', '/api/users/profile',
            parameters: [
                'about' => 'Updated during test',
            ],
            server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]
        );
        self::assertResponseStatusCodeSame(403);
    }

    public function testApiCanUpdateCurrentUserProfile(): void
    {
        self::createOAuth2AuthCodeClient();
        $testUser = $this->getUserByUsername('JohnDoe');
        $this->client->loginUser($testUser);
        $codes = self::getAuthorizationCodeTokenResponse($this->client, scopes: 'read user:profile:edit user:profile:read');

        $this->client->request('GET', '/api/users/'.(string) $testUser->getId(), server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]);
        self::assertResponseIsSuccessful();

        $jsonData = self::getJsonResponse($this->client);

        self::assertIsArray($jsonData);
        self::assertArrayKeysMatch(self::USER_RESPONSE_KEYS, $jsonData);
        self::assertSame($testUser->getId(), $jsonData['userId']);
        self::assertNull($jsonData['about']);

        $this->client->jsonRequest(
            'PUT', '/api/users/profile',
            parameters: [
                'about' => 'Updated during test',
            ],
            server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]
        );
        self::assertResponseIsSuccessful();

        $jsonData = self::getJsonResponse($this->client);

        self::assertIsArray($jsonData);
        self::assertArrayKeysMatch(self::USER_RESPONSE_KEYS, $jsonData);
        self::assertSame($testUser->getId(), $jsonData['userId']);
        self::assertEquals('Updated during test', $jsonData['about']);

        $this->client->request('GET', '/api/users/'.(string) $testUser->getId(), server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]);
        self::assertResponseIsSuccessful();

        $jsonData = self::getJsonResponse($this->client);

        self::assertIsArray($jsonData);
        self::assertArrayKeysMatch(self::USER_RESPONSE_KEYS, $jsonData);
        self::assertSame($testUser->getId(), $jsonData['userId']);
        self::assertEquals('Updated during test', $jsonData['about']);
    }

    public function testApiCanUpdateCurrentUserTitle(): void
    {
        self::createOAuth2AuthCodeClient();
        $testUser = $this->getUserByUsername('JohnDoe');
        $this->client->loginUser($testUser);
        $codes = self::getAuthorizationCodeTokenResponse($this->client, scopes: 'read user:profile:edit user:profile:read');

        $this->client->request('GET', '/api/users/'.$testUser->getId(), server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]);
        self::assertResponseIsSuccessful();

        $jsonData = self::getJsonResponse($this->client);

        self::assertIsArray($jsonData);
        self::assertArrayKeysMatch(self::USER_RESPONSE_KEYS, $jsonData);
        self::assertSame($testUser->getId(), $jsonData['userId']);
        self::assertNull($jsonData['title']);

        // region set title
        $this->client->jsonRequest(
            'PUT', '/api/users/profile',
            parameters: [
                'title' => 'Custom user-name',
            ],
            server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]
        );
        self::assertResponseIsSuccessful();

        $jsonData = self::getJsonResponse($this->client);

        self::assertIsArray($jsonData);
        self::assertArrayKeysMatch(self::USER_RESPONSE_KEYS, $jsonData);
        self::assertSame($testUser->getId(), $jsonData['userId']);
        self::assertEquals('Custom user-name', $jsonData['title']);

        $this->client->request('GET', '/api/users/'.$testUser->getId(), server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]);
        self::assertResponseIsSuccessful();

        $jsonData = self::getJsonResponse($this->client);

        self::assertIsArray($jsonData);
        self::assertArrayKeysMatch(self::USER_RESPONSE_KEYS, $jsonData);
        self::assertSame($testUser->getId(), $jsonData['userId']);
        self::assertEquals('Custom user-name', $jsonData['title']);
        // endregion

        // region reset title
        $this->client->jsonRequest(
            'PUT', '/api/users/profile',
            parameters: [],
            server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]
        );
        self::assertResponseIsSuccessful();

        $jsonData = self::getJsonResponse($this->client);

        self::assertIsArray($jsonData);
        self::assertArrayKeysMatch(self::USER_RESPONSE_KEYS, $jsonData);
        self::assertSame($testUser->getId(), $jsonData['userId']);
        self::assertNull($jsonData['title']);

        $this->client->request('GET', '/api/users/'.$testUser->getId(), server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]);
        self::assertResponseIsSuccessful();

        $jsonData = self::getJsonResponse($this->client);

        self::assertIsArray($jsonData);
        self::assertArrayKeysMatch(self::USER_RESPONSE_KEYS, $jsonData);
        self::assertSame($testUser->getId(), $jsonData['userId']);
        self::assertNull($jsonData['title']);
        // endregion
    }

    public function testApiCannotUpdateCurrentUserTitleWithWhitespaces()
    {
        self::createOAuth2AuthCodeClient();
        $testUser = $this->getUserByUsername('JohnDoe');
        $this->client->loginUser($testUser);
        $codes = self::getAuthorizationCodeTokenResponse($this->client, scopes: 'read user:profile:edit user:profile:read');

        $this->client->request('GET', '/api/users/'.$testUser->getId(), server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]);
        self::assertResponseIsSuccessful();

        $this->client->jsonRequest(
            'PUT', '/api/users/profile',
            parameters: [
                'title' => "    \t",
            ],
            server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]
        );
        self::assertResponseStatusCodeSame(400);

        $this->client->jsonRequest(
            'PUT', '/api/users/profile',
            parameters: [
                'title' => '',
            ],
            server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]
        );
        self::assertResponseStatusCodeSame(400);

        $this->client->jsonRequest(
            'PUT', '/api/users/profile',
            parameters: [
                'title' => '  .  ',
            ],
            server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]
        );
        self::assertResponseStatusCodeSame(400);
    }

    public function testApiCannotUpdateCurrentUserSettingsWithoutScope(): void
    {
        self::createOAuth2AuthCodeClient();
        $testUser = $this->getUserByUsername('JohnDoe');
        $this->client->loginUser($testUser);
        $codes = self::getAuthorizationCodeTokenResponse($this->client, scopes: 'read user:profile:read');

        $settings = (new UserSettingsDto(
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            User::HOMEPAGE_MOD,
            Criteria::SORT_HOT,
            Criteria::SORT_HOT,
            false,
            false,
            ['test'],
            ['en'],
            directMessageSetting: EDirectMessageSettings::Everyone->value,
            frontDefaultContent: EFrontContentOptions::Combined->value,
        ))->jsonSerialize();

        $this->client->jsonRequest(
            'PUT', '/api/users/settings',
            parameters: $settings,
            server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]
        );
        self::assertResponseStatusCodeSame(403);
    }

    public function testApiCanUpdateCurrentUserSettings(): void
    {
        self::createOAuth2AuthCodeClient();
        $testUser = $this->getUserByUsername('JohnDoe');
        $this->client->loginUser($testUser);
        $codes = self::getAuthorizationCodeTokenResponse($this->client, scopes: 'read user:profile:edit user:profile:read');

        $settings = (new UserSettingsDto(
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            false,
            User::HOMEPAGE_MOD,
            Criteria::SORT_NEW,
            Criteria::SORT_TOP,
            false,
            false,
            ['test'],
            ['en'],
            directMessageSetting: EDirectMessageSettings::FollowersOnly->value,
            frontDefaultContent: EFrontContentOptions::Threads->value,
            discoverable: false,
            indexable: false,
        ))->jsonSerialize();

        $this->client->jsonRequest(
            'PUT', '/api/users/settings',
            parameters: $settings,
            server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]
        );
        self::assertResponseIsSuccessful();

        $jsonData = self::getJsonResponse($this->client);

        self::assertIsArray($jsonData);
        self::assertArrayKeysMatch(UserRetrieveApiTest::USER_SETTINGS_KEYS, $jsonData);

        self::assertFalse($jsonData['notifyOnNewEntry']);
        self::assertFalse($jsonData['notifyOnNewEntryReply']);
        self::assertFalse($jsonData['notifyOnNewEntryCommentReply']);
        self::assertFalse($jsonData['notifyOnNewPost']);
        self::assertFalse($jsonData['notifyOnNewPostReply']);
        self::assertFalse($jsonData['notifyOnNewPostCommentReply']);
        self::assertFalse($jsonData['hideAdult']);
        self::assertFalse($jsonData['showProfileSubscriptions']);
        self::assertFalse($jsonData['showProfileFollowings']);
        self::assertFalse($jsonData['addMentionsEntries']);
        self::assertFalse($jsonData['addMentionsPosts']);
        self::assertFalse($jsonData['discoverable']);
        self::assertEquals(User::HOMEPAGE_MOD, $jsonData['homepage']);
        self::assertEquals(Criteria::SORT_NEW, $jsonData['frontDefaultSort']);
        self::assertEquals(Criteria::SORT_TOP, $jsonData['commentDefaultSort']);
        self::assertEquals(['test'], $jsonData['featuredMagazines']);
        self::assertEquals(['en'], $jsonData['preferredLanguages']);
        self::assertEquals(EDirectMessageSettings::FollowersOnly->value, $jsonData['directMessageSetting']);
        self::assertEquals(EFrontContentOptions::Threads->value, $jsonData['frontDefaultContent']);
        self::assertFalse($jsonData['indexable']);

        $this->client->request('GET', '/api/users/settings', server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]);
        self::assertResponseIsSuccessful();

        $jsonData = self::getJsonResponse($this->client);

        self::assertIsArray($jsonData);
        self::assertArrayKeysMatch(UserRetrieveApiTest::USER_SETTINGS_KEYS, $jsonData);

        self::assertFalse($jsonData['notifyOnNewEntry']);
        self::assertFalse($jsonData['notifyOnNewEntryReply']);
        self::assertFalse($jsonData['notifyOnNewEntryCommentReply']);
        self::assertFalse($jsonData['notifyOnNewPost']);
        self::assertFalse($jsonData['notifyOnNewPostReply']);
        self::assertFalse($jsonData['notifyOnNewPostCommentReply']);
        self::assertFalse($jsonData['hideAdult']);
        self::assertFalse($jsonData['showProfileSubscriptions']);
        self::assertFalse($jsonData['showProfileFollowings']);
        self::assertFalse($jsonData['addMentionsEntries']);
        self::assertFalse($jsonData['addMentionsPosts']);
        self::assertFalse($jsonData['discoverable']);
        self::assertEquals(User::HOMEPAGE_MOD, $jsonData['homepage']);
        self::assertEquals(Criteria::SORT_NEW, $jsonData['frontDefaultSort']);
        self::assertEquals(Criteria::SORT_TOP, $jsonData['commentDefaultSort']);
        self::assertEquals(['test'], $jsonData['featuredMagazines']);
        self::assertEquals(['en'], $jsonData['preferredLanguages']);
        self::assertEquals(EDirectMessageSettings::FollowersOnly->value, $jsonData['directMessageSetting']);
        self::assertEquals(EFrontContentOptions::Threads->value, $jsonData['frontDefaultContent']);
        self::assertFalse($jsonData['indexable']);
    }

    public function testApiCannotUpdateCurrentUserStylesWithoutScope(): void
    {
        self::createOAuth2AuthCodeClient();
        $testUser = $this->getUserByUsername('JohnDoe');
        $this->client->loginUser($testUser);
        $codes = self::getAuthorizationCodeTokenResponse($this->client, scopes: 'read user:profile:read');

        $settings = (new UserStylesDto(
            '',
            null,
            null,
            true,
            true,
            true,
        ))->jsonSerialize();

        $this->client->jsonRequest(
            'PUT', '/api/users/styles',
            parameters: $settings,
            server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]
        );
        self::assertResponseStatusCodeSame(403);
    }

    public function testApiCanUpdateCurrentUserStyles(): void
    {
        self::createOAuth2AuthCodeClient();
        $testUser = $this->getUserByUsername('JohnDoe');
        $this->client->loginUser($testUser);
        $codes = self::getAuthorizationCodeTokenResponse($this->client, scopes: 'read user:profile:edit user:profile:read');

        $settings = (new UserStylesDto(
            '.page{}',
            '.content{}',
            '.profile{}',
            true,
            true,
            true,
        ))->jsonSerialize();

        $this->client->jsonRequest(
            'PUT', '/api/users/styles',
            parameters: $settings,
            server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]
        );
        self::assertResponseIsSuccessful();

        $jsonData = self::getJsonResponse($this->client);

        self::assertIsArray($jsonData);
        self::assertArrayKeysMatch(UserRetrieveApiTest::USER_STYLES_KEYS, $jsonData);

        self::assertTrue($jsonData['ignoreMagazinesCustomCss']);
        self::assertTrue($jsonData['ignoreUserContentCss']);
        self::assertTrue($jsonData['ignoreUserProfileCss']);
        self::assertSame('.page{}', $jsonData['customCss']);
        self::assertSame('.profile {}', $jsonData['customPublicProfileCss']);
        self::assertSame('.fediCustomCss.fediCustomCss-software-mbin.fediCustomCss-user-aHR0cHM6Ly9rYmluLnRlc3QvdS9Kb2huRG9l.content {}', $jsonData['customPublicContentCss']);

        $this->client->request('GET', '/api/users/styles', server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]);
        self::assertResponseIsSuccessful();

        $jsonData = self::getJsonResponse($this->client);

        self::assertIsArray($jsonData);
        self::assertArrayKeysMatch(UserRetrieveApiTest::USER_STYLES_KEYS, $jsonData);

        self::assertTrue($jsonData['ignoreMagazinesCustomCss']);
        self::assertTrue($jsonData['ignoreUserContentCss']);
        self::assertTrue($jsonData['ignoreUserProfileCss']);
        self::assertSame('.page{}', $jsonData['customCss']);
        self::assertSame('.profile {}', $jsonData['customPublicProfileCss']);
        self::assertSame('.fediCustomCss.fediCustomCss-software-mbin.fediCustomCss-user-aHR0cHM6Ly9rYmluLnRlc3QvdS9Kb2huRG9l.content {}', $jsonData['customPublicContentCss']);
    }

    public function testApiCannotUpdateCurrentUserContentStylesInvalid(): void
    {
        $testUser = $this->getUserByUsername('JohnDoe');

        $testUser->ignoreMagazinesCustomCss = false;
        $testUser->ignoreUserContentCss = false;
        $testUser->ignoreUserProfileCss = false;
        $testUser->customCss = '1';
        $testUser->customPublicContentCss = '2';
        $testUser->customPublicProfileCss = '3';
        $this->entityManager->persist($testUser);
        $this->entityManager->flush();

        self::createOAuth2AuthCodeClient();
        $this->client->loginUser($testUser);
        $codes = self::getAuthorizationCodeTokenResponse($this->client, scopes: 'read user:profile:edit user:profile:read');

        $settings = (new UserStylesDto(
            '.page{}',
            'div{}',
            '.profile{}',
            true,
            true,
            true,
        ))->jsonSerialize();

        $this->client->jsonRequest(
            'PUT', '/api/users/styles',
            parameters: $settings,
            server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]
        );
        self::assertResponseStatusCodeSame(400);

        $respData = $this->client->getResponse()->getContent();
        self::assertStringContainsString('The CSS contained rules with disallowed selectors at line 1', $respData);

        $this->client->request('GET', '/api/users/styles', server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]);
        self::assertResponseIsSuccessful();

        $jsonData = self::getJsonResponse($this->client);

        self::assertIsArray($jsonData);
        self::assertArrayKeysMatch(UserRetrieveApiTest::USER_STYLES_KEYS, $jsonData);

        self::assertFalse($jsonData['ignoreMagazinesCustomCss']);
        self::assertFalse($jsonData['ignoreUserContentCss']);
        self::assertFalse($jsonData['ignoreUserProfileCss']);
        self::assertSame('1', $jsonData['customCss']);
        self::assertSame('2', $jsonData['customPublicContentCss']);
        self::assertSame('3', $jsonData['customPublicProfileCss']);
    }
}
