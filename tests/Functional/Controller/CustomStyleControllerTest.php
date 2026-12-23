<?php
declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Tests\WebTestCase;

class CustomStyleControllerTest extends WebTestCase
{
    public function testIncludesInstanceStyles(): void
    {
        $this->client->request('GET', '/custom-style');
        self::assertResponseIsSuccessful();
        $css = $this->client->getResponse()->getContent();

        $css = implode("\n", array_filter(explode("\n", $css))); // remove empty lines
        $expected = <<<'EOS'
/* site dynamic styles */
:root {
    --mbin-details-detail-label: "Details";
    --mbin-details-spoiler-label: "Spoiler";
}
EOS;
        self::assertSame($expected, $css);
    }

    public function testIncludesNotInstanceStyles(): void
    {
        $this->client->request('GET', '/custom-style?includeSiteStyles=false');
        self::assertResponseIsSuccessful();
        $css = $this->client->getResponse()->getContent();

        $css = implode("\n", array_filter(explode("\n", $css))); // remove empty lines
        self::assertSame('', $css);
    }

    public function testIncludesUserStyles(): void
    {
        $user = $this->getUserByUsername('testIncludesUserStyles-styled');
        $user->customCss = <<<'EOS'
h1 {
    color: blue;
}
EOS;
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $this->client->loginUser($user);
        $this->client->request('GET', '/custom-style');
        self::assertResponseIsSuccessful();
        $css = $this->client->getResponse()->getContent();

        $css = implode("\n", array_filter(explode("\n", $css))); // remove empty lines
        $expected = <<<'EOS'
/* site dynamic styles */
:root {
    --mbin-details-detail-label: "Details";
    --mbin-details-spoiler-label: "Spoiler";
}
/* user styles */
h1 {
    color: blue;
}
EOS;
        self::assertSame($expected, $css);
    }

    public function testIncludesMagazineStyles(): void
    {
        $user = $this->getUserByUsername('testIncludesMagazineStyles-visitor');
        $magazine = $this->getMagazineByName('testIncludesMagazineStyles');
        $magazine->customCss = <<<'EOS'
h1 {
    color: blue;
}
EOS;
        $this->entityManager->persist($magazine);
        $this->entityManager->flush();

        // request without user
        $this->client->request('GET', '/custom-style?magazine='.$magazine->getApName().'@kbin.test');
        self::assertResponseIsSuccessful();
        $css = $this->client->getResponse()->getContent();

        $css = implode("\n", array_filter(explode("\n", $css))); // remove empty lines
        $expected = <<<'EOS'
/* site dynamic styles */
:root {
    --mbin-details-detail-label: "Details";
    --mbin-details-spoiler-label: "Spoiler";
}
/* magazine styles */
h1 {
    color: blue;
}
EOS;
        self::assertSame($expected, $css);

        // request with user
        $this->client->loginUser($user);
        $this->client->request('GET', '/custom-style?magazine='.$magazine->getApName().'@kbin.test');
        self::assertResponseIsSuccessful();
        $css = $this->client->getResponse()->getContent();

        $css = implode("\n", array_filter(explode("\n", $css))); // remove empty lines
        $expected = <<<'EOS'
/* site dynamic styles */
:root {
    --mbin-details-detail-label: "Details";
    --mbin-details-spoiler-label: "Spoiler";
}
/* magazine styles */
h1 {
    color: blue;
}
EOS;
        self::assertSame($expected, $css);
    }

    public function testIncludesNotMagazineStyles(): void
    {
        $user = $this->getUserByUsername('testIncludesNotMagazineStyles-visitor');
        $user->ignoreMagazinesCustomCss = true;
        $magazine = $this->getMagazineByName('testIncludesNotMagazineStyles');
        $magazine->customCss = <<<'EOS'
h1 {
    color: blue;
}
EOS;
        $this->entityManager->persist($user);
        $this->entityManager->persist($magazine);
        $this->entityManager->flush();

        $this->client->loginUser($user);
        $this->client->request('GET', '/custom-style?magazine='.$magazine->getApName().'@kbin.test');
        self::assertResponseIsSuccessful();
        $css = $this->client->getResponse()->getContent();

        $css = implode("\n", array_filter(explode("\n", $css))); // remove empty lines
        $expected = <<<'EOS'
/* site dynamic styles */
:root {
    --mbin-details-detail-label: "Details";
    --mbin-details-spoiler-label: "Spoiler";
}
EOS;
        self::assertSame($expected, $css);
    }

    public function testIncludesProfileStyles(): void
    {
        $user = $this->getUserByUsername('testIncludesProfileStyles-visitor');
        $profileUser = $this->getUserByUsername('testIncludesProfileStyles-styled');
        $profileUser->customPublicProfileCss = <<<'EOS'
h1 {
    color: blue;
}
EOS;
        $this->entityManager->persist($profileUser);
        $this->entityManager->flush();

        // request without user
        $this->client->request('GET', '/custom-style?profile='.$profileUser->getUsername().'@kbin.test');
        self::assertResponseIsSuccessful();
        $css = $this->client->getResponse()->getContent();

        $css = implode("\n", array_filter(explode("\n", $css))); // remove empty lines
        $expected = <<<'EOS'
/* site dynamic styles */
:root {
    --mbin-details-detail-label: "Details";
    --mbin-details-spoiler-label: "Spoiler";
}
/* testIncludesProfileStyles\2D styled public profile styles */
h1 {
    color: blue;
}
EOS;
        self::assertSame($expected, $css);

        // request with user
        $this->client->loginUser($user);
        $this->client->request('GET', '/custom-style?profile='.$profileUser->getUsername().'@kbin.test');
        self::assertResponseIsSuccessful();
        $css = $this->client->getResponse()->getContent();

        $css = implode("\n", array_filter(explode("\n", $css))); // remove empty lines
        $expected = <<<'EOS'
/* site dynamic styles */
:root {
    --mbin-details-detail-label: "Details";
    --mbin-details-spoiler-label: "Spoiler";
}
/* testIncludesProfileStyles\2D styled public profile styles */
h1 {
    color: blue;
}
EOS;
        self::assertSame($expected, $css);
    }

    public function testIncludesNotProfileStyles(): void
    {
        $user = $this->getUserByUsername('testIncludesNotProfileStyles-visitor');
        $user->ignoreUserProfileCss = true;
        $profileUser = $this->getUserByUsername('testIncludesNotProfileStyles-styled');
        $profileUser->customPublicProfileCss = <<<'EOS'
h1 {
    color: blue;
}
EOS;
        $this->entityManager->persist($user);
        $this->entityManager->persist($profileUser);
        $this->entityManager->flush();

        // request with user
        $this->client->loginUser($user);
        $this->client->request('GET', '/custom-style?profile='.$profileUser->getUsername().'@kbin.test');
        self::assertResponseIsSuccessful();
        $css = $this->client->getResponse()->getContent();

        $css = implode("\n", array_filter(explode("\n", $css))); // remove empty lines
        $expected = <<<'EOS'
/* site dynamic styles */
:root {
    --mbin-details-detail-label: "Details";
    --mbin-details-spoiler-label: "Spoiler";
}
EOS;
        self::assertSame($expected, $css);
    }

    public function testIncludesContentStyles(): void
    {
        $user = $this->getUserByUsername('testIncludesContentStyles-visitor');
        $contentUser1 = $this->getUserByUsername('testIncludesContentStyles-styled1');
        $contentUser1->customPublicContentCss = <<<'EOS'
h1 {
    color: blue;
}
EOS;
        $contentUser2 = $this->getUserByUsername('testIncludesContentStyles-styled2');
        $contentUser2->customPublicContentCss = <<<'EOS'
h1 {
    color: green;
}
EOS;
        $contentUserUnused = $this->getUserByUsername('testIncludesContentStyles-styled3');
        $contentUserUnused->customPublicContentCss = <<<'EOS'
h2 {
    color: green;
}
EOS;
        $this->entityManager->persist($user);
        $this->entityManager->persist($contentUser1);
        $this->entityManager->persist($contentUser2);
        $this->entityManager->persist($contentUserUnused);
        $this->entityManager->flush();

        // request without user
        $this->client->request('GET', '/custom-style?userNames='.$contentUser1->getUsername().'@kbin.test,'.$contentUser2->getUsername().'@kbin.test');
        self::assertResponseIsSuccessful();
        $css = $this->client->getResponse()->getContent();

        $css = implode("\n", array_filter(explode("\n", $css))); // remove empty lines
        $expected = <<<'EOS'
/* site dynamic styles */
:root {
    --mbin-details-detail-label: "Details";
    --mbin-details-spoiler-label: "Spoiler";
}
/* testIncludesNotProfileStyles\2D styled1 public content styles */
h1 {
    color: blue;
}
/* testIncludesNotProfileStyles\2D styled2 public content styles */
h1 {
    color: green;
}
EOS;
        self::assertSame($expected, $css);

        // request with user
        $this->client->loginUser($user);
        $this->client->request('GET', '/custom-style?userNames='.$contentUser1->getUsername().'@kbin.test,'.$contentUser2->getUsername().'@kbin.test');
        self::assertResponseIsSuccessful();
        $css = $this->client->getResponse()->getContent();

        $css = implode("\n", array_filter(explode("\n", $css))); // remove empty lines
        $expected = <<<'EOS'
/* site dynamic styles */
:root {
    --mbin-details-detail-label: "Details";
    --mbin-details-spoiler-label: "Spoiler";
}
/* testIncludesNotProfileStyles\2D styled1 public content styles */
h1 {
    color: blue;
}
/* testIncludesNotProfileStyles\2D styled2 public content styles */
h1 {
    color: green;
}
EOS;
        self::assertSame($expected, $css);
    }

    public function testIncludesNotContentStyles(): void
    {
        $user = $this->getUserByUsername('testIncludesNotContentStyles-visitor');
        $user->ignoreUserContentCss = true;
        $contentUser1 = $this->getUserByUsername('testIncludesNotContentStyles-styled1');
        $contentUser1->customPublicContentCss = <<<'EOS'
h1 {
    color: blue;
}
EOS;
        $contentUser2 = $this->getUserByUsername('testIncludesNotContentStyles-styled2');
        $contentUser2->customPublicContentCss = <<<'EOS'
h1 {
    color: green;
}
EOS;
        $contentUserUnused = $this->getUserByUsername('testIncludesNotContentStyles-styled3');
        $contentUserUnused->customPublicContentCss = <<<'EOS'
h2 {
    color: green;
}
EOS;
        $this->entityManager->persist($user);
        $this->entityManager->persist($contentUser1);
        $this->entityManager->persist($contentUser2);
        $this->entityManager->persist($contentUserUnused);
        $this->entityManager->flush();

        $this->client->loginUser($user);
        $this->client->request('GET', '/custom-style?userNames='.$contentUser1->getUsername().'@kbin.test,'.$contentUser2->getUsername().'@kbin.test');
        self::assertResponseIsSuccessful();
        $css = $this->client->getResponse()->getContent();

        $css = implode("\n", array_filter(explode("\n", $css))); // remove empty lines
        $expected = <<<'EOS'
/* site dynamic styles */
:root {
    --mbin-details-detail-label: "Details";
    --mbin-details-spoiler-label: "Spoiler";
}
EOS;
        self::assertSame($expected, $css);
    }

    public function testGlobalHideSetting(): void
    {
        $user = $this->getUserByUsername('testGlobalHideSetting-styled');
        $user->customCss = <<<'EOS'
div {
    color: blue;
}
EOS;
        $magazine = $this->getMagazineByName('testGlobalHideSetting-mag');
        $magazine->customCss = <<<'EOS'
h1 {
    color: blue;
}
EOS;
        $profileUser = $this->getUserByUsername('testGlobalHideSetting-profile');
        $profileUser->customPublicProfileCss = <<<'EOS'
h2 {
    color: blue;
}
EOS;
        $contentUser = $this->getUserByUsername('testGlobalHideSetting-content');
        $contentUser->customPublicContentCss = <<<'EOS'
h3 {
    color: blue;
}
EOS;
        $this->entityManager->persist($user);
        $this->entityManager->persist($magazine);
        $this->entityManager->persist($profileUser);
        $this->entityManager->persist($contentUser);
        $this->entityManager->flush();

        $this->client->loginUser($user);
        $reqUrl = '/custom-style?magazine='.$magazine->getApName().'&profile='.$profileUser->getApName().'&userNames='.$contentUser->getUsername().'@kbin.test';

        $this->client->request('GET', $reqUrl);
        self::assertResponseIsSuccessful();
        $css = $this->client->getResponse()->getContent();

        $css = implode("\n", array_filter(explode("\n", $css))); // remove empty lines
        $expected = <<<'EOS'
/* site dynamic styles */
:root {
    --mbin-details-detail-label: "Details";
    --mbin-details-spoiler-label: "Spoiler";
}
/* magazine styles */
h1 {
    color: blue;
}
/* testGlobalHideSetting\2D profile public profile styles */
h2 {
    color: blue;
}
/* testGlobalHideSetting\2D content public content styles */
h3 {
    color: blue;
}
/* user styles */
div {
    color: blue;
}
EOS;
        self::assertSame($expected, $css);

        $this->settingsManager->set('MBIN_CUSTOM_CSS_ENABLED', false);

        $this->client->request('GET', $reqUrl);
        self::assertResponseIsSuccessful();
        $css = $this->client->getResponse()->getContent();

        $css = implode("\n", array_filter(explode("\n", $css))); // remove empty lines
        $expected = <<<'EOS'
/* site dynamic styles */
:root {
    --mbin-details-detail-label: "Details";
    --mbin-details-spoiler-label: "Spoiler";
}
/* user styles */
div {
    color: blue;
}
EOS;
        self::assertSame($expected, $css);
    }
}
