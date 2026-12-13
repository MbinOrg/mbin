<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\ActivityPub;

use App\Factory\ActivityPub\EntryCommentNoteFactory;
use App\Tests\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

class EntryCommentControllerTest extends WebTestCase
{
    public function testDeletedParentIsATombstoneAndItsReplyRemainsReadable(): void
    {
        $author = $this->getUserByUsername('author');
        $entry = $this->getEntryByTitle('Discussion', user: $author);
        $parent = $this->createEntryComment('Deleted text', $entry, $author);
        $reply = $this->createEntryComment('Visible reply', $entry, $author, $parent);
        $factory = $this->getService(EntryCommentNoteFactory::class);
        $parentId = $factory->getActivityPubId($parent);
        $replyId = $factory->getActivityPubId($reply);

        $this->entityManager->refresh($parent);
        $this->entryCommentManager->delete($author, $parent);
        self::assertTrue($parent->isSoftDeleted());

        $headers = ['HTTP_ACCEPT' => 'application/activity+json'];
        $this->client->request('GET', $parentId, [], [], $headers);
        self::assertResponseStatusCodeSame(Response::HTTP_GONE);
        self::assertResponseHeaderSame('Content-Type', 'application/activity+json');
        self::assertSame(['id' => $parentId, 'type' => 'Tombstone'], json_decode($this->client->getResponse()->getContent(), true));

        $this->client->request('GET', $replyId, [], [], $headers);
        self::assertResponseIsSuccessful();
        $note = json_decode($this->client->getResponse()->getContent(), true);
        self::assertSame('Note', $note['type']);
        self::assertSame($parentId, $note['inReplyTo']);
        self::assertSame('Visible reply', $note['source']['content']);
    }
}
