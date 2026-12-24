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

namespace Ampache\Database;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Repository\ApiChildRepository;
use Ampache\Repository\CatalogRepository;
use Mockery;

/**
 * The legacy child lookups keep listing everything, the filtered ones only what a client can play.
 */
class ApiChildRepositoryDatabaseTest extends SearchDatabaseTestCase
{
    public function testAlbumSongsInADisabledCatalogAreNotPlayable(): void
    {
        $off   = $this->catalog(0);
        $album = self::insert('album', ['name' => 'Dark', 'catalog' => $off]);
        self::insert('song', ['file' => '/d1.mp3', 'catalog' => $off, 'album' => $album, 'enabled' => 1]);

        self::assertSame([], (new ApiChildRepository(new DbaDatabaseConnection()))->getSongIdsOfAlbum($album, true));
    }

    public function testAlbumSongsLegacyListsDisabledSongsAndFilteredDoesNot(): void
    {
        $catalog = $this->catalog(1);
        $album   = self::insert('album', ['name' => 'Legacy', 'catalog' => $catalog]);
        $first   = self::insert('song', ['file' => '/c1.mp3', 'catalog' => $catalog, 'album' => $album, 'enabled' => 1, 'track' => 2]);
        $second  = self::insert('song', ['file' => '/c2.mp3', 'catalog' => $catalog, 'album' => $album, 'enabled' => 1, 'track' => 1]);
        $off     = self::insert('song', ['file' => '/c3.mp3', 'catalog' => $catalog, 'album' => $album, 'enabled' => 0, 'track' => 3]);

        $repo = new ApiChildRepository(new DbaDatabaseConnection());

        self::assertEqualsCanonicalizing([$first, $second, $off], $repo->getSongIdsOfAlbum($album, false));
        self::assertSame([$second, $first], $repo->getSongIdsOfAlbum($album, true));
    }

    public function testArtistAlbumsFilterByCreditKindAndCatalog(): void
    {
        $on     = $this->catalog(1);
        $off    = $this->catalog(0);
        $artist = self::insert('artist', ['name' => 'Credited']);
        $shown  = self::insert('album', ['name' => 'Shown', 'catalog' => $on]);
        $hidden = self::insert('album', ['name' => 'Hidden', 'catalog' => $off]);
        self::insert('album_map', ['album_id' => $shown, 'object_id' => $artist, 'object_type' => 'album']);
        self::insert('album_map', ['album_id' => $hidden, 'object_id' => $artist, 'object_type' => 'song']);

        $repo = new ApiChildRepository(new DbaDatabaseConnection());

        self::assertEqualsCanonicalizing([$shown, $hidden], $repo->getAlbumIdsOfArtist($artist, null, false));
        self::assertSame([$shown], $repo->getAlbumIdsOfArtist($artist, null, true));
        self::assertSame([$shown], $repo->getAlbumIdsOfArtist($artist, 'album', false));
        self::assertSame([$hidden], $repo->getAlbumIdsOfArtist($artist, 'song', false));
        self::assertSame([], $repo->getAlbumIdsOfArtist($artist, 'song', true));
    }

    public function testCatalogActivityIsTheNewestTimeAndZeroWithNoCatalog(): void
    {
        $repo = new CatalogRepository(new DbaDatabaseConnection(), Mockery::mock(ConfigContainerInterface::class));
        self::$pdo->exec('DELETE FROM `catalog`');
        self::assertSame(['update' => 0, 'add' => 0, 'clean' => 0], $repo->getLastActivity());

        self::insert('catalog', ['name' => 'A', 'catalog_type' => 'local', 'rename_pattern' => '', 'sort_pattern' => '', 'last_update' => 10, 'last_add' => 20, 'last_clean' => 30]);
        self::insert('catalog', ['name' => 'B', 'catalog_type' => 'local', 'rename_pattern' => '', 'sort_pattern' => '', 'last_update' => 15, 'last_add' => 5, 'last_clean' => 0]);

        self::assertSame(['update' => 15, 'add' => 20, 'clean' => 30], $repo->getLastActivity());
    }

    public function testEpisodesOfAPodcastAreListedOnce(): void
    {
        $podcast = self::insert('podcast', ['feed' => 'https://example.com/child.xml', 'catalog' => 1]);
        $one     = self::insert('podcast_episode', ['file' => '/pe1.mp3', 'catalog' => 1, 'podcast' => $podcast]);

        self::assertSame([$one], (new ApiChildRepository(new DbaDatabaseConnection()))->getEpisodeIdsOfPodcast($podcast));
    }

    public function testMaxIdsAreZeroForAnEmptyTableAndTheHighestOtherwise(): void
    {
        $repo = new CatalogRepository(new DbaDatabaseConnection(), Mockery::mock(ConfigContainerInterface::class));
        self::$pdo->exec('DELETE FROM `video`');
        $song = self::insert('song', ['file' => '/mx.mp3', 'catalog' => 1]);

        $ids = $repo->getMaxIds();

        self::assertSame(0, $ids['video']);
        self::assertSame((int) self::$pdo->query('SELECT MAX(`id`) FROM `song`')->fetchColumn(), $ids['song']);
        self::assertGreaterThanOrEqual($song, $ids['song']);
    }

    public function testPlaylistItemsKeepTheirOrderAndTypeAndCanBeNarrowedToSongs(): void
    {
        $playlist = self::insert('playlist', ['name' => 'Items', 'user' => 1, 'type' => 'public']);
        self::insert('playlist_data', ['playlist' => $playlist, 'object_id' => 70, 'object_type' => 'video', 'track' => 1]);
        self::insert('playlist_data', ['playlist' => $playlist, 'object_id' => 71, 'object_type' => 'song', 'track' => 2]);

        $repo = new ApiChildRepository(new DbaDatabaseConnection());

        self::assertSame([['object_id' => 70, 'object_type' => 'video'], ['object_id' => 71, 'object_type' => 'song']], $repo->getPlaylistItems($playlist, false));
        self::assertSame([['object_id' => 71, 'object_type' => 'song']], $repo->getPlaylistItems($playlist, true));
    }

    private function catalog(int $enabled): int
    {
        return self::insert('catalog', ['name' => 'C' . $enabled . uniqid(), 'catalog_type' => 'local', 'rename_pattern' => '', 'sort_pattern' => '', 'enabled' => $enabled]);
    }
}
