<?php
declare(strict_types=1);

namespace App\Tests\Unit\Utils;

use App\Utils\UrlUtils;
use PHPUnit\Framework\TestCase;

class UrlUtilsTest extends TestCase
{
    public function testCheckUrlSubpathNotAscending(): void
    {
        self::assertTrue(UrlUtils::checkUrlSubpathNotAscending('https://example.com/prefix/', 'abc'));
        self::assertTrue(UrlUtils::checkUrlSubpathNotAscending('https://example.com/prefix/', 'abc/../def'));
        self::assertTrue(UrlUtils::checkUrlSubpathNotAscending('https://example.com/prefix/', './abc//def'));
        self::assertTrue(UrlUtils::checkUrlSubpathNotAscending('https://example.com/prefix/', 'https://example.com/prefix/abc'));

        self::assertFalse(UrlUtils::checkUrlSubpathNotAscending('https://example.com/prefix', './abc'));
        self::assertFalse(UrlUtils::checkUrlSubpathNotAscending('https://example.com/prefix/', '/abc/'));
        self::assertFalse(UrlUtils::checkUrlSubpathNotAscending('https://example.com/prefix/', '../prefix2'));
        self::assertFalse(UrlUtils::checkUrlSubpathNotAscending('https://example.com/prefix/', '../prefix2/abc'));
        self::assertFalse(UrlUtils::checkUrlSubpathNotAscending('https://example.com/prefix/', 'https://example.com/prefix2/abc'));
        self::assertFalse(UrlUtils::checkUrlSubpathNotAscending('https://example.com/prefix/', 'https://example.net/prefix/abc'));
    }

    public function testCheckValidUrl(): void
    {
        self::assertTrue(UrlUtils::checkValidUrl('http://example.com'));
        self::assertTrue(UrlUtils::checkValidUrl('https://example.com/path'));
        self::assertTrue(UrlUtils::checkValidUrl('example.com'));
        self::assertTrue(UrlUtils::checkValidUrl('https://user:pass@example.com'));

        self::assertFalse(UrlUtils::checkValidUrl('ftp://example.com/file.tar'));
        self::assertTrue(UrlUtils::checkValidUrl('ftp://example.com/file.tar', true));

        self::assertFalse(UrlUtils::checkValidUrl('user:pass@example.com'));
        self::assertFalse(UrlUtils::checkValidUrl('ssh://example.com', true));
        self::assertFalse(UrlUtils::checkValidUrl('javascript:alert();'));
        self::assertFalse(UrlUtils::checkValidUrl("https://\texample.com/"));
        self::assertFalse(UrlUtils::checkValidUrl("https://\0example.com/"));
        self::assertFalse(UrlUtils::checkValidUrl(''));
        self::assertFalse(UrlUtils::checkValidUrl('  '));
        self::assertFalse(UrlUtils::checkValidUrl(" \t "));
    }

    public function testGetOrigin(): void
    {
        self::assertSame('https://example.com:443', UrlUtils::getOrigin('https://example.com/abc'));
        self::assertSame('https://example.com:443', UrlUtils::getOrigin('https://EXAMPLe.com/abc'));
        self::assertSame('https://example.com:443', UrlUtils::getOrigin('HTTPS://example.com/abc'));
        self::assertSame('http://example.com:80', UrlUtils::getOrigin('http://example.com/abc'));
        self::assertSame('https://example.com:8080', UrlUtils::getOrigin('https://example.com:8080/abc'));
        self::assertSame(null, UrlUtils::getOrigin('example.com/abc'));
        self::assertSame(null, UrlUtils::getOrigin('ftp://example.com:22/abc'));
        self::assertSame(null, UrlUtils::getOrigin('/abc'));
        self::assertSame(null, UrlUtils::getOrigin('abc'));
    }

    public function testGetFileExtension(): void
    {
        self::assertSame('jpg', UrlUtils::getFileExtension('https://zoo.wroclaw.pl/wp-content/uploads/2021/08/Manul-scaled-1.jpg'));
        self::assertSame('jpg', UrlUtils::getFileExtension('https://external-content.duckduckgo.com/iu/?u=https%3A%2F%2Fzoo.wroclaw.pl%2Fwp-content%2Fuploads%2F2021%2F08%2FManul-scaled-1.jpg&f=1&nofb=1&ipt=a7e0102236d562bd13acfe182f82c417cb16e21ad2c17c4fd605a47e822c5b63&ipo=images'));
        self::assertSame('jpeg', UrlUtils::getFileExtension('https://lemmy.world/pictrs/image/5be9cdbe-405a-4082-9329-c73dbf33bc7d.jpeg'));
        self::assertSame('webp', UrlUtils::getFileExtension('https://lemmy.world/pictrs/image/5be9cdbe-405a-4082-9329-c73dbf33bc7d.jpeg?format=webp'));
        self::assertSame('webp', UrlUtils::getFileExtension('https://lemmy.world/pictrs/image/070d58fe-55a0-435c-bc34-3a2562ff54c4.jpeg?format=webp&thumbnail=256'));
        self::assertSame('jpeg', UrlUtils::getFileExtension('https://lemmy.world/api/v3/image_proxy?url=https%3A%2F%2Flemmy.world%2Fpictrs%2Fimage%2F5be9cdbe-405a-4082-9329-c73dbf33bc7d.jpeg'));
        self::assertSame('jpg', UrlUtils::getFileExtension('https://cdn.bsky.app/img/feed_fullsize/plain/did:plc:wf7nfy2us3h5gpa7zfettmzl/bafkreiaummlblmrrncpj75axpg646fzno3vra7urvlxfstggqnv5slgsum?.jpg'));
    }
}
