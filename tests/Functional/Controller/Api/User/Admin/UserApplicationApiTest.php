<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Api\User\Admin;

use App\Entity\User;
use App\Enums\EApplicationStatus;
use App\Tests\WebTestCase;

class UserApplicationApiTest extends WebTestCase
{
    public function testApiCannotRetrieveApplicationsAnonymously(): void
    {
        $this->client->request('GET', '/api/admin/users/applications');
        self::assertResponseStatusCodeSame(401);
    }

    public function testApiCannotRetrieveApplicationsWithoutScope(): void
    {
        self::createOAuth2AuthCodeClient();
        $admin = $this->getUserByUsername('admin', isAdmin: true);
        $this->client->loginUser($admin);
        $codes = self::getAuthorizationCodeTokenResponse($this->client, scopes: 'read');

        $this->client->request('GET', '/api/admin/users/applications', server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testApiCannotRetrieveApplicationsWithoutAdminAccount(): void
    {
        self::createOAuth2AuthCodeClient();
        $user = $this->getUserByUsername('JohnDoe');
        $this->client->loginUser($user);
        $codes = self::getAuthorizationCodeTokenResponse($this->client, scopes: 'read admin:user:application');

        $this->client->request('GET', '/api/admin/users/applications', server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testApiCannotApproveApplicationWithoutScope(): void
    {
        self::createOAuth2AuthCodeClient();
        $admin = $this->getUserByUsername('admin', isAdmin: true);
        $applicant = $this->createPendingApplicant();
        $this->client->loginUser($admin);
        $codes = self::getAuthorizationCodeTokenResponse($this->client, scopes: 'read');

        $this->client->request('GET', "/api/admin/users/applications/{$applicant->getId()}/approve", server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]);
        self::assertResponseStatusCodeSame(403);

        $applicant = $this->userRepository->find($applicant->getId());
        self::assertSame(EApplicationStatus::Pending, $applicant->getApplicationStatus());
    }

    public function testApiCannotRejectApplicationWithoutScope(): void
    {
        self::createOAuth2AuthCodeClient();
        $admin = $this->getUserByUsername('admin', isAdmin: true);
        $applicant = $this->createPendingApplicant();
        $this->client->loginUser($admin);
        $codes = self::getAuthorizationCodeTokenResponse($this->client, scopes: 'read');

        $this->client->request('GET', "/api/admin/users/applications/{$applicant->getId()}/reject", server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]);
        self::assertResponseStatusCodeSame(403);

        $applicant = $this->userRepository->find($applicant->getId());
        self::assertSame(EApplicationStatus::Pending, $applicant->getApplicationStatus());
    }

    public function testApiCanRetrieveApplicationsWithApplicationScope(): void
    {
        self::createOAuth2AuthCodeClient();
        $admin = $this->getUserByUsername('admin', isAdmin: true);
        $applicant = $this->createPendingApplicant();
        $this->client->loginUser($admin);
        $codes = self::getAuthorizationCodeTokenResponse($this->client, scopes: 'read admin:user:application');

        $this->client->request('GET', '/api/admin/users/applications', server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]);
        self::assertResponseIsSuccessful();

        $jsonData = self::getJsonResponse($this->client);
        self::assertContains($applicant->getId(), array_column($jsonData['items'], 'userId'));
    }

    public function testApiCanApproveApplicationWithAdminUserScope(): void
    {
        self::createOAuth2AuthCodeClient();
        $admin = $this->getUserByUsername('admin', isAdmin: true);
        $applicant = $this->createPendingApplicant();
        $this->client->loginUser($admin);
        $codes = self::getAuthorizationCodeTokenResponse($this->client, scopes: 'read admin:user');

        $this->client->request('GET', "/api/admin/users/applications/{$applicant->getId()}/approve", server: ['HTTP_AUTHORIZATION' => $codes['token_type'].' '.$codes['access_token']]);
        self::assertResponseIsSuccessful();

        $applicant = $this->userRepository->find($applicant->getId());
        self::assertSame(EApplicationStatus::Approved, $applicant->getApplicationStatus());
    }

    private function createPendingApplicant(): User
    {
        $applicant = $this->getUserByUsername('applicant');
        $applicant->setApplicationStatus(EApplicationStatus::Pending);
        $this->entityManager->persist($applicant);
        $this->entityManager->flush();

        return $applicant;
    }
}
