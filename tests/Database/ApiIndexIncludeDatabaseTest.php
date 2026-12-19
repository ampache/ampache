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

use Ampache\Module\Api\Json8_Data;
use Ampache\Module\Api\Xml8_Data;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\ApiChildRepository;
use Ampache\Repository\BookmarkRepositoryInterface;
use Ampache\Repository\LabelRepositoryInterface;
use Ampache\Repository\LicenseRepositoryInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\PlaylistFolderRepositoryInterface;
use Ampache\Repository\PodcastRepositoryInterface;
use Ampache\Repository\SongRepositoryInterface;
use Mockery;

/**
 * The child objects an index lists with `include` are the ones the parent's own song and album lists would give.
 */
class ApiIndexIncludeDatabaseTest extends SearchDatabaseTestCase
{
    public function testAnAlbumListsItsPlayableSongsInDiskAndTrackOrder(): void
    {
        $album = self::insert('album', ['name' => 'Inc', 'catalog' => $this->catalog()]);
        $b     = self::insert('song', ['file' => '/i2.mp3', 'catalog' => $this->catalog(), 'album' => $album, 'enabled' => 1, 'disk' => 1, 'track' => 2]);
        $a     = self::insert('song', ['file' => '/i1.mp3', 'catalog' => $this->catalog(), 'album' => $album, 'enabled' => 1, 'disk' => 1, 'track' => 1]);
        self::insert('song', ['file' => '/i3.mp3', 'catalog' => $this->catalog(), 'album' => $album, 'enabled' => 0, 'disk' => 1, 'track' => 3]);

        self::assertSame([(string) $a, (string) $b], $this->children('album', $album));
    }

    public function testAnArtistListsTheAlbumsOfEnabledCatalogsOnce(): void
    {
        $on     = self::insert('catalog', ['name' => 'On', 'catalog_type' => 'local', 'rename_pattern' => '', 'sort_pattern' => '', 'enabled' => 1]);
        $off    = self::insert('catalog', ['name' => 'Off', 'catalog_type' => 'local', 'rename_pattern' => '', 'sort_pattern' => '', 'enabled' => 0]);
        $artist = self::insert('artist', ['name' => 'Inc Artist']);
        $shown  = self::insert('album', ['name' => 'Shown', 'catalog' => $on]);
        $hidden = self::insert('album', ['name' => 'Hidden', 'catalog' => $off]);
        foreach ([$shown, $hidden] as $album) {
            self::insert('album_map', ['album_id' => $album, 'object_id' => $artist, 'object_type' => 'album']);
            self::insert('album_map', ['album_id' => $album, 'object_id' => $artist, 'object_type' => 'song']);
        }

        self::assertSame([(string) $shown], $this->children('artist', $artist));
    }

    public function testAPlaylistListsOnlyItsSongs(): void
    {
        $playlist = self::insert('playlist', ['name' => 'Mixed', 'user' => 1, 'type' => 'public']);
        $song     = self::insert('song', ['file' => '/i4.mp3', 'catalog' => $this->catalog()]);
        $video    = self::insert('video', ['file' => '/i5.mkv', 'catalog' => $this->catalog()]);
        self::insert('playlist_data', ['playlist' => $playlist, 'object_id' => $song, 'object_type' => 'song', 'track' => 1]);
        self::insert('playlist_data', ['playlist' => $playlist, 'object_id' => $video, 'object_type' => 'video', 'track' => 2]);

        self::assertSame([(string) $song], $this->children('playlist', $playlist));
    }

    public function testJsonAndXmlAgreeOnAnAlbumsChildren(): void
    {
        $album = self::insert('album', ['name' => 'Same', 'catalog' => $this->catalog()]);
        $song  = self::insert('song', ['file' => '/i6.mp3', 'catalog' => $this->catalog(), 'album' => $album, 'enabled' => 1]);
        self::insert('song', ['file' => '/i7.mp3', 'catalog' => $this->catalog(), 'album' => $album, 'enabled' => 0]);

        $xml = (new Xml8_Data(...$this->repositories()))->index([$album], 'album', $this->user(), true);

        preg_match_all('/<song id="(\d+)"/', $xml, $found);
        self::assertSame([(string) $song], $found[1]);
    }

    private function catalog(): int
    {
        return (int) (self::$pdo->query("SELECT `id` FROM `catalog` WHERE `enabled` = 1 LIMIT 1")->fetchColumn() ?: self::insert('catalog', ['name' => 'Enabled', 'catalog_type' => 'local', 'rename_pattern' => '', 'sort_pattern' => '', 'enabled' => 1]));
    }

    /**
     * @return list<string>
     */
    private function children(string $type, int $id): array
    {
        $json    = (new Json8_Data(...$this->repositories()))->index([$id], $type, $this->user(), true);
        $decoded = json_decode($json, true);
        $first   = reset($decoded[$type]);

        return array_map(static fn(array $child): string => $child['id'], $first['children'] ?? $first['songs'] ?? $first['albums'] ?? $first['playlist'] ?? $first['podcast_episode'] ?? $first);
    }

    /**
     * @return array<int, object>
     */
    private function repositories(): array
    {
        return [
            Mockery::mock(AlbumRepositoryInterface::class)->shouldIgnoreMissing(),
            Mockery::mock(BookmarkRepositoryInterface::class)->shouldIgnoreMissing(),
            Mockery::mock(LabelRepositoryInterface::class)->shouldIgnoreMissing(),
            Mockery::mock(LicenseRepositoryInterface::class)->shouldIgnoreMissing(),
            Mockery::mock(PlaylistFolderRepositoryInterface::class)->shouldIgnoreMissing(),
            Mockery::mock(PodcastRepositoryInterface::class)->shouldIgnoreMissing(),
            Mockery::mock(SongRepositoryInterface::class)->shouldIgnoreMissing(),
            new ApiChildRepository(new DbaDatabaseConnection()),
        ];
    }

    private function user(): User
    {
        $user = Mockery::mock(User::class);
        $user->shouldReceive('getId')->andReturn(1);

        return $user;
    }
}
