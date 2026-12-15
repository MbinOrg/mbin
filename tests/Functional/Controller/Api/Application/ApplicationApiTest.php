<?php
declare(strict_types=1);

namespace App\Tests\Functional\Controller\Api\Application;

use App\Enums\EApplicationStatus;
use App\Tests\WebTestCase;
use PHPUnit\Framework\Attributes\TestWith;

class ApplicationApiTest extends WebTestCase
{
    public const array SIGNUP_RESPONSE_KEYS = [
        'userId',
        'username',
        'isBot',
        'createdAt',
        'email',
        'applicationText',
    ];

    public function setUp(): void
    {
        parent::setUp();
        self::createOAuth2PublicAuthCodeClient();
    }

    #[TestWith(['admin'])]
    #[TestWith(['admin:user'])]
    #[TestWith(['admin:user:application'])]
    public function testApiScopes(string $scope)
    {
        // works if the user is a global mod
        $user = $this->getUserByUsername('mod', isModerator: true);
        $this->client->loginUser($user);
        $codes = self::getPublicAuthorizationCodeTokenResponse($this->client, scopes: $scope);
        $token = $codes['token_type'].' '.$codes['access_token'];

        $this->client->request('GET', '/api/admin/users/applications', server: ['HTTP_AUTHORIZATION' => $token]);
        self::assertResponseIsSuccessful();

        // works if the user is an admin
        $user = $this->getUserByUsername('admin', isAdmin: true);
        $this->client->loginUser($user);
        $codes = self::getPublicAuthorizationCodeTokenResponse($this->client, scopes: $scope);
        $token = $codes['token_type'].' '.$codes['access_token'];

        $this->client->request('GET', '/api/admin/users/applications', server: ['HTTP_AUTHORIZATION' => $token]);
        self::assertResponseIsSuccessful();

        // doesn't work if the user is just a user
        $user = $this->getUserByUsername('user');
        $this->client->loginUser($user);
        $codes = self::getPublicAuthorizationCodeTokenResponse($this->client, scopes: $scope);
        $token = $codes['token_type'].' '.$codes['access_token'];

        $this->client->request('GET', '/api/admin/users/applications', server: ['HTTP_AUTHORIZATION' => $token]);
        $response = $this->client->getResponse();
        self::assertEquals(403, $response->getStatusCode());
    }

    public function testRetrieve()
    {
        $username = 'pending_user';
        $applicationText = "I'd like to join";
        $this->getUserByUsername($username, applicationText: $applicationText);
        $token = $this->loginModerator();

        $this->client->request('GET', '/api/admin/users/applications', server: ['HTTP_AUTHORIZATION' => $token]);
        self::assertResponseIsSuccessful();
        $jsonResponse = self::getJsonResponse($this->client);
        self::assertArrayKeysMatch(WebTestCase::PAGINATED_KEYS, $jsonResponse);
        self::assertArrayKeysMatch(WebTestCase::PAGINATION_KEYS, $jsonResponse['pagination']);
        self::assertEquals(1, $jsonResponse['pagination']['count']);
        self::assertCount(1, $jsonResponse['items']);
        self::assertArrayKeysMatch(self::SIGNUP_RESPONSE_KEYS, $jsonResponse['items'][0]);
        self::assertEquals($username, $jsonResponse['items'][0]['username']);
        self::assertEquals($applicationText, $jsonResponse['items'][0]['applicationText']);
    }

    public function testReject()
    {
        $user = $this->getUserByUsername('pending_user', applicationText: "I'd like to join");
        $userId = $user->getId();
        $token = $this->loginModerator();

        $this->client->request('POST', "/api/admin/users/applications/$userId/reject", server: ['HTTP_AUTHORIZATION' => $token]);
        self::assertResponseIsSuccessful();

        $user = $this->userRepository->find($userId);
        self::assertEquals(EApplicationStatus::Rejected, $user->getApplicationStatus());
    }

    public function testApprove()
    {
        $user = $this->getUserByUsername('pending_user', applicationText: "I'd like to join");
        $userId = $user->getId();
        $token = $this->loginModerator();

        $this->client->request('POST', "/api/admin/users/applications/$userId/approve", server: ['HTTP_AUTHORIZATION' => $token]);
        self::assertResponseIsSuccessful();

        $user = $this->userRepository->find($userId);
        self::assertEquals(EApplicationStatus::Approved, $user->getApplicationStatus());
    }

    private function loginModerator(): string
    {
        $user = $this->getUserByUsername('mod', isModerator: true);
        $this->client->loginUser($user);
        $codes = self::getPublicAuthorizationCodeTokenResponse($this->client, scopes: 'admin');
        $token = $codes['token_type'].' '.$codes['access_token'];
        return $token;
    }
}
