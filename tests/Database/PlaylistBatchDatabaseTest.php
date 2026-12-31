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

use Ampache\Module\Catalog\CatalogCounterInterface;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\PlaylistRepository;
use Mockery;

/**
 * Long playlists are written in chunks, and the catalogs of what was added are read without loading each item.
 */
class PlaylistBatchDatabaseTest extends SearchDatabaseTestCase
{
    private const int ROWS = 17000;

    public function testCatalogsAreReadForSongsVideosAndEpisodes(): void
    {
        $one     = self::insert('catalog', ['name' => 'one', 'catalog_type' => 'local', 'enabled' => 1]);
        $two     = self::insert('catalog', ['name' => 'two', 'catalog_type' => 'local', 'enabled' => 1]);
        $three   = self::insert('catalog', ['name' => 'three', 'catalog_type' => 'local', 'enabled' => 1]);
        $artist  = self::insert('artist', ['name' => 'A']);
        $album   = self::insert('album', ['name' => 'A', 'album_artist' => $artist, 'catalog' => $one, 'enabled' => 1]);
        $songOne = self::insert('song', ['file' => '/1.mp3', 'catalog' => $one, 'album' => $album, 'artist' => $artist, 'title' => '1', 'enabled' => 1]);
        $songTwo = self::insert('song', ['file' => '/2.mp3', 'catalog' => $two, 'album' => $album, 'artist' => $artist, 'title' => '2', 'enabled' => 1]);
        $songDup = self::insert('song', ['file' => '/3.mp3', 'catalog' => $one, 'album' => $album, 'artist' => $artist, 'title' => '3', 'enabled' => 1]);
        $podcast = self::insert('podcast', ['title' => 'P', 'feed' => 'http://x', 'catalog' => $three]);
        $episode = self::insert('podcast_episode', ['title' => 'E', 'file' => '/e', 'podcast' => $podcast, 'catalog' => $three, 'guid' => 'g', 'state' => 'completed']);

        $repository = $this->repository();
        $songs      = $repository->getCatalogIds('song', [$songOne, $songTwo, $songDup, 999999]);
        sort($songs);

        self::assertSame([$one, $two], $songs);
        self::assertSame([$three], $repository->getCatalogIds('podcast_episode', [$episode]));
        self::assertSame([], $repository->getCatalogIds('video', [1]));
        self::assertSame([], $repository->getCatalogIds('album', [$album]), 'only tables with a catalog column are read');
        self::assertSame([], $repository->getCatalogIds('song', []));
    }

    public function testMoreRowsThanOneStatementHoldsAreAllWrittenInOrder(): void
    {
        $playlist = $this->playlist();
        $rows     = [];
        for ($i = 1; $i <= self::ROWS; ++$i) {
            $rows[] = [$i, 'song', $i];
        }

        $this->repository()->addTracks($playlist, $rows);

        self::assertSame(self::ROWS, (int) self::$pdo->query('SELECT COUNT(*) FROM `playlist_data` WHERE `playlist` = ' . $playlist->getId())->fetchColumn());
        self::assertSame(self::ROWS, (int) self::$pdo->query('SELECT MAX(`track`) FROM `playlist_data` WHERE `playlist` = ' . $playlist->getId())->fetchColumn());
    }

    public function testRenumberingChunksKeepsEveryRow(): void
    {
        $playlist   = $this->playlist();
        $repository = $this->repository();
        $rows       = [];
        for ($i = 1; $i <= self::ROWS; ++$i) {
            $rows[] = [$i, 'song', 10 * $i];
        }

        $repository->addTracks($playlist, $rows);
        $tracks = [];
        foreach ($repository->getTrackIdsInOrder($playlist) as $index => $trackId) {
            $tracks[$trackId] = $index + 1;
        }

        $repository->setTrackNumbers($tracks);

        self::assertSame([1, self::ROWS, self::ROWS], array_map('intval', self::$pdo->query('SELECT MIN(`track`), MAX(`track`), COUNT(DISTINCT `track`) FROM `playlist_data` WHERE `playlist` = ' . $playlist->getId())->fetch(\PDO::FETCH_NUM)));
    }

    private function playlist(): Playlist
    {
        $id       = self::insert('playlist', ['name' => 'batch' . uniqid(), 'user' => 2, 'type' => 'public', 'date' => 1, 'last_update' => 1]);
        $playlist = Mockery::mock(Playlist::class);
        $playlist->shouldReceive('getId')->andReturn($id);

        return $playlist;
    }

    private function repository(): PlaylistRepository
    {
        return new PlaylistRepository(new DbaDatabaseConnection(), Mockery::mock(CatalogCounterInterface::class)->shouldIgnoreMissing());
    }
}
