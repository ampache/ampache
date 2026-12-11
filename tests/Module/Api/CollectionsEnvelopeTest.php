<?php

declare(strict_types=1);

/**
 * vim:set softtabstop=4 shiftwidth=4 expandtab:
 *
 * LICENSE: GNU Affero General Public License, version 3 (AGPL-3.0-or-later)
 * Copyright Ampache.org, 2001-2026
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 */

namespace Ampache\Module\Api;

use Ampache\MockeryTestCase;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\ApiChildRepositoryInterface;
use Ampache\Repository\BookmarkRepositoryInterface;
use Ampache\Repository\LabelRepositoryInterface;
use Ampache\Repository\LicenseRepositoryInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\PlaylistFolderRepositoryInterface;
use Ampache\Repository\PodcastRepositoryInterface;
use Ampache\Repository\SongRepositoryInterface;

/**
 * A list of collections answers with `total_count` and `md5` like every other list. An empty list keeps the
 * per-collection renderer a no-op, so this stays DB-free.
 */
class CollectionsEnvelopeTest extends MockeryTestCase
{
    public function testFolderItemsCarryTheCountAndMd5InJsonAndXml(): void
    {
        $folders = $this->mock(PlaylistFolderRepositoryInterface::class);
        $folders->shouldReceive('getHiddenFolders')->andReturn([]);
        $user = $this->mock(User::class);
        $user->shouldReceive('getId')->andReturn(1);

        $repositories    = $this->repositories();
        $repositories[4] = $folders;
        $json            = new Json8_Data(...$repositories);
        $xml             = new Xml8_Data(...$repositories);
        $json->set_count(3);
        $xml->set_count(3);

        $decoded = json_decode($json->playlist_folder_items(null, [], $user, 'some-auth'), true);

        self::assertSame(['total_count', 'md5', 'playlist_folder'], array_keys($decoded));
        self::assertSame(3, $decoded['total_count']);
        self::assertSame(md5(serialize([])), $decoded['md5']);
        self::assertStringContainsString('<total_count>3</total_count>', $xml->playlist_folder_items(null, [], $user, 'some-auth'));
    }

    public function testJsonListIsStillKeyedWithListMetadata(): void
    {
        $subject = new Json8_Data(...$this->repositories());
        $subject->set_count(7);

        $decoded = json_decode($subject->collections([], $this->mock(User::class), 'some-auth'), true);

        self::assertSame(['total_count', 'md5', 'collection'], array_keys($decoded));
    }

    public function testJsonSingleCollectionIsAnObjectNotAKeyedList(): void
    {
        $subject = new Json8_Data(...$this->repositories());
        $subject->set_count(7);

        $decoded = json_decode($subject->collections([], $this->mock(User::class), 'some-auth', false), true);

        self::assertSame([], $decoded);
    }

    public function testJsonSingleFolderIsAnObjectNotAKeyedList(): void
    {
        $folders = $this->mock(PlaylistFolderRepositoryInterface::class);
        $folders->shouldReceive('getItemCounts')->andReturn([]);
        $folders->shouldReceive('getHiddenFolders')->andReturn([]);
        $user = $this->mock(User::class);
        $user->shouldReceive('getId')->andReturn(1);

        $repositories    = $this->repositories();
        $repositories[4] = $folders;
        $subject         = new Json8_Data(...$repositories);

        $decoded = json_decode($subject->playlist_folders([null], $user, false), true);

        self::assertArrayNotHasKey('playlist_folder', $decoded);
        self::assertArrayNotHasKey('total_count', $decoded);
        self::assertSame('0', $decoded['id']);
    }

    /**
     * The builders that read counts from the database need a server; `verify_live_actions.py` covers them.
     */
    public function testXmlListBuildersDropTheHeaderForASingleItem(): void
    {
        $subject  = new Xml8_Data(...$this->repositories());
        $user     = $this->mock(User::class);
        $user->id = 1;

        foreach ([
            $subject->shares([], $user, list: false),
            $subject->live_streams([], $user, list: false),
            $subject->catalogs([], $user, list: false),
            $subject->genres([], $user, list: false),
            $subject->labels([], $user, list: false),
        ] as $xml) {
            self::assertStringNotContainsString('<total_count>', $xml);
            self::assertStringNotContainsString('<md5>', $xml);
        }
    }

    public function testXmlListCarriesTheCountAndMd5(): void
    {
        $subject = new Xml8_Data(...$this->repositories());
        $subject->set_count(7);

        $xml = $subject->collections([], $this->mock(User::class), 'some-auth');

        self::assertStringContainsString('<total_count>7</total_count>', $xml);
        self::assertStringContainsString('<md5>' . md5(serialize([])) . '</md5>', $xml);
    }

    public function testXmlNestedListHasNoEnvelope(): void
    {
        $subject = new Xml8_Data(...$this->repositories());

        $xml = $subject->collections([], $this->mock(User::class), 'some-auth', false);

        self::assertStringNotContainsString('total_count', $xml);
        self::assertStringNotContainsString('<md5>', $xml);
    }

    public function testXmlSingleItemKeepsTheDocumentButNoListMetadata(): void
    {
        $subject = new Xml8_Data(...$this->repositories());
        $subject->set_count(7);

        $xml = $subject->collections([], $this->mock(User::class), 'some-auth', list: false);

        self::assertStringContainsString('<root', $xml);
        self::assertStringNotContainsString('total_count', $xml);
        self::assertStringNotContainsString('<md5>', $xml);
    }

    /**
     * @return array<int, object>
     */
    private function repositories(): array
    {
        $folders = $this->mock(PlaylistFolderRepositoryInterface::class);
        $folders->shouldReceive('getPlacementMap')->andReturn([]);

        return [
            $this->mock(AlbumRepositoryInterface::class),
            $this->mock(BookmarkRepositoryInterface::class),
            $this->mock(LabelRepositoryInterface::class),
            $this->mock(LicenseRepositoryInterface::class),
            $folders,
            $this->mock(PodcastRepositoryInterface::class),
            $this->mock(SongRepositoryInterface::class),
            $this->mock(ApiChildRepositoryInterface::class),
        ];
    }
}
