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
use Ampache\DatabaseTestCase;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Module\Database\RandomIdSampler;
use Ampache\Repository\AlbumDiskRepository;
use Ampache\Repository\AlbumDiskRepositoryInterface;
use Ampache\Repository\AlbumRepository;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\ArtistRepository;
use Ampache\Repository\ArtistRepositoryInterface;
use Ampache\Repository\CatalogMapRepository;
use Ampache\Repository\CatalogMapRepositoryInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\SongRepository;
use Ampache\Repository\SongRepositoryInterface;
use Mockery;
use PDO;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Editing one song's artist or album moves that song alone: the other songs of its old artist and album, and their
 * maps and disk, stay where they were.
 */
class SongMoveDatabaseTest extends DatabaseTestCase
{
    private mixed $previousDic;

    public function testMovingOneSongOutOfASharedArtistLeavesTheOtherAccountsSongs(): void
    {
        $orphan      = self::insert('artist', ['name' => 'Unknown (Orphaned)']);
        $orphanAlbum = $this->album('Unknown (Orphaned)', $orphan);
        $orphanDisk  = self::insert('album_disk', ['album_id' => $orphanAlbum, 'disk' => 1, 'catalog' => 1]);
        $owned       = self::insert('artist', ['name' => 'Mine', 'user' => 2]);
        $ownedAlbum  = $this->album('Mine', $owned);
        $mine        = $this->song($orphan, $orphanAlbum, $orphanDisk, 2);
        $theirs      = $this->song($orphan, $orphanAlbum, $orphanDisk, 3);

        new Song($mine)->update(['artist' => $owned, 'album' => $ownedAlbum]);

        self::assertSame([$orphanAlbum, $orphanDisk], $this->albumAndDisk($theirs));
        self::assertSame($orphanAlbum, $this->diskAlbum($orphanDisk));
        self::assertSame([$orphan], $this->songArtists($theirs));
        self::assertTrue($this->hasAlbumMap($orphanAlbum, $orphan));
        self::assertSame([$owned], $this->songArtists($mine));
        self::assertSame($ownedAlbum, $this->albumAndDisk($mine)[0]);
        self::assertFalse($this->hasAlbumMap($orphanAlbum, $owned), 'no song of the orphaned album is credited to the new artist');
    }

    public function testMovingOneSongToAnotherAlbumLeavesTheRestOfTheAlbum(): void
    {
        $artist = self::insert('artist', ['name' => 'Band']);
        $old    = $this->album('Old', $artist);
        $new    = $this->album('New', $artist);
        $disk   = self::insert('album_disk', ['album_id' => $old, 'disk' => 1, 'catalog' => 1]);
        $moved  = $this->song($artist, $old, $disk);
        $stays  = $this->song($artist, $old, $disk);

        new Song($moved)->update(['album' => $new]);

        self::assertSame([$old, $disk], $this->albumAndDisk($stays));
        self::assertSame($old, $this->diskAlbum($disk), 'the old disk still belongs to the old album');
        self::assertSame($new, $this->albumAndDisk($moved)[0]);
        self::assertSame($new, $this->diskAlbum($this->albumAndDisk($moved)[1]));
        self::assertTrue($this->hasAlbumMap($old, $artist), 'the artist still has a song on the old album');
        self::assertTrue($this->hasAlbumMap($new, $artist));
    }

    public function testMovingOneSongToAnotherArtistKeepsTheAlbumCreditAnotherSongStillHolds(): void
    {
        $old    = self::insert('artist', ['name' => 'Old']);
        $new    = self::insert('artist', ['name' => 'New']);
        $album  = $this->album('Shared', $old);
        $disk   = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => 1]);
        $first  = $this->song($old, $album, $disk);
        $second = $this->song($old, $album, $disk);

        new Song($first)->update(['artist' => $new]);

        self::assertSame([$new], $this->songArtists($first));
        self::assertTrue($this->hasAlbumMap($album, $new));
        self::assertTrue($this->hasAlbumMap($album, $old), 'the second song still credits the old artist');

        new Song($second)->update(['artist' => $new]);

        self::assertFalse($this->hasAlbumMap($album, $old), 'no song of the album credits the old artist any more');
    }

    protected function setUp(): void
    {
        $connection = new DbaDatabaseConnection();
        $logger     = new NullLogger();
        $sampler    = new RandomIdSampler($connection);
        $catalogMap = new CatalogMapRepository($connection, $logger);
        $privileges = Mockery::mock(PrivilegeCheckerInterface::class);
        $privileges->shouldReceive('check')->andReturnTrue();
        $services = [
            AlbumDiskRepositoryInterface::class => new AlbumDiskRepository(
                $connection,
                Mockery::mock(ConfigContainerInterface::class)->shouldIgnoreMissing(),
                Mockery::mock(ModelFactoryInterface::class),
                $catalogMap
            ),
            AlbumRepositoryInterface::class => new AlbumRepository($connection, $logger, $sampler),
            ArtistRepositoryInterface::class => new ArtistRepository($connection, $logger, $sampler),
            CatalogMapRepositoryInterface::class => $catalogMap,
            LoggerInterface::class => $logger,
            PrivilegeCheckerInterface::class => $privileges,
            SongRepositoryInterface::class => new SongRepository($connection, $logger),
        ];
        // anything else, such as the tag writer the save ends with, does nothing
        $dic = Mockery::mock(ContainerInterface::class);
        $dic->shouldReceive('get')->andReturnUsing(static fn(string $id): mixed => $services[$id] ?? Mockery::mock($id)->shouldIgnoreMissing());

        $this->previousDic = $GLOBALS['dic'] ?? null;
        $GLOBALS['dic']    = $dic;

        self::$pdo->exec('DELETE FROM `song`; DELETE FROM `album`; DELETE FROM `album_disk`; DELETE FROM `artist`; DELETE FROM `artist_map`; DELETE FROM `album_map`;');
    }

    protected function tearDown(): void
    {
        $GLOBALS['dic'] = $this->previousDic;
    }

    private function album(string $name, int $artist): int
    {
        $album = self::insert('album', ['name' => $name, 'album_artist' => $artist, 'catalog' => 1]);
        self::insert('artist_map', ['artist_id' => $artist, 'object_type' => 'album', 'object_id' => $album]);
        self::insert('album_map', ['album_id' => $album, 'object_type' => 'album', 'object_id' => $artist]);

        return $album;
    }

    /**
     * @return array{int, int}
     */
    private function albumAndDisk(int $song): array
    {
        $row = self::$pdo->query('SELECT `album`, `album_disk` FROM `song` WHERE `id` = ' . $song)->fetch(PDO::FETCH_NUM);

        return [(int) $row[0], (int) $row[1]];
    }

    private function diskAlbum(int $disk): int
    {
        return (int) self::$pdo->query('SELECT `album_id` FROM `album_disk` WHERE `id` = ' . $disk)->fetchColumn();
    }

    private function hasAlbumMap(int $album, int $artist): bool
    {
        return (bool) self::$pdo->query("SELECT COUNT(*) FROM `album_map` WHERE `object_type` = 'song' AND `album_id` = $album AND `object_id` = $artist")->fetchColumn();
    }

    private function song(int $artist, int $album, int $disk, ?int $owner = null): int
    {
        $song = self::insert('song', ['file' => '/tmp/' . uniqid() . '.mp3', 'catalog' => 1, 'artist' => $artist, 'album' => $album, 'album_disk' => $disk, 'disk' => 1, 'user_upload' => $owner, 'enabled' => 1]);
        self::insert('artist_map', ['artist_id' => $artist, 'object_type' => 'song', 'object_id' => $song]);
        self::$pdo->exec("INSERT IGNORE INTO `album_map` (`album_id`, `object_type`, `object_id`) VALUES ($album, 'song', $artist)");

        return $song;
    }

    /**
     * @return int[]
     */
    private function songArtists(int $song): array
    {
        return array_map(intval(...), self::$pdo->query("SELECT `artist_id` FROM `artist_map` WHERE `object_type` = 'song' AND `object_id` = $song")->fetchAll(PDO::FETCH_COLUMN));
    }
}
