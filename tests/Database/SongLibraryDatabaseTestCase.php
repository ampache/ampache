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
use Ampache\Module\Database\database_object;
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
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\ShareRepository;
use Ampache\Repository\ShareRepositoryInterface;
use Ampache\Repository\SongRepository;
use Ampache\Repository\SongRepositoryInterface;
use Mockery;
use PDO;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionProperty;

/**
 * Songs, albums, disks and artists edited through the real models, with the repositories they reach for.
 */
abstract class SongLibraryDatabaseTestCase extends DatabaseTestCase
{
    private mixed $previousDic;

    /** @var array<string, object> */
    private array $services = [];

    protected function album(string $name, int $artist, int $catalog = 1): int
    {
        $album = self::insert('album', ['name' => $name, 'year' => 0, 'album_artist' => $artist, 'catalog' => $catalog]);
        self::insert('artist_map', ['artist_id' => $artist, 'object_type' => 'album', 'object_id' => $album]);
        self::insert('album_map', ['album_id' => $album, 'object_type' => 'album', 'object_id' => $artist]);

        return $album;
    }

    /**
     * @return array{int, int}
     */
    protected function albumAndDisk(int $song): array
    {
        $row = self::$pdo->query('SELECT `album`, `album_disk` FROM `song` WHERE `id` = ' . $song)->fetch(PDO::FETCH_NUM);

        return [(int) $row[0], (int) $row[1]];
    }

    protected function diskAlbum(int $disk): int
    {
        return (int) self::$pdo->query('SELECT `album_id` FROM `album_disk` WHERE `id` = ' . $disk)->fetchColumn();
    }

    protected function hasAlbumMap(int $album, int $artist): bool
    {
        return (bool) self::$pdo->query("SELECT COUNT(*) FROM `album_map` WHERE `object_type` = 'song' AND `album_id` = $album AND `object_id` = $artist")->fetchColumn();
    }

    /**
     * Every map row, so a test can tell an edit left them all alone
     *
     * @return list<array<string, mixed>>
     */
    protected function maps(): array
    {
        return [
            ...self::$pdo->query('SELECT `artist_id`, `object_type`, `object_id` FROM `artist_map` ORDER BY 1, 2, 3')->fetchAll(PDO::FETCH_ASSOC),
            ...self::$pdo->query('SELECT `album_id`, `object_type`, `object_id` FROM `album_map` ORDER BY 1, 2, 3')->fetchAll(PDO::FETCH_ASSOC),
            ...self::$pdo->query('SELECT `id`, `album_id`, `disk`, `catalog`, `disksubtitle` FROM `album_disk` ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    protected function play(int $song, int $album, int $artist, int $date): void
    {
        foreach (['song' => $song, 'album' => $album, 'artist' => $artist] as $type => $id) {
            self::insert('object_count', ['object_type' => $type, 'object_id' => $id, 'date' => $date, 'user' => 2, 'count_type' => 'stream']);
        }
    }

    /**
     * @return int[]
     */
    protected function plays(string $type, int $id): array
    {
        return array_map(intval(...), self::$pdo->query("SELECT `date` FROM `object_count` WHERE `object_type` = '$type' AND `object_id` = $id ORDER BY `date`")->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Swaps in a service a test needs for real, in place of the do-nothing one
     */
    protected function provide(string $id, object $service): void
    {
        $this->services[$id] = $service;
    }

    protected function setUp(): void
    {
        $connection = new DbaDatabaseConnection();
        $logger     = new NullLogger();
        $sampler    = new RandomIdSampler($connection);
        $catalogMap = new CatalogMapRepository($connection, $logger);
        $privileges = Mockery::mock(PrivilegeCheckerInterface::class);
        $privileges->shouldReceive('check')->andReturnTrue();
        $this->services = [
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
            ShareRepositoryInterface::class => new ShareRepository($connection, Mockery::mock(ConfigContainerInterface::class)->shouldIgnoreMissing(), $logger),
            SongRepositoryInterface::class => new SongRepository($connection, $logger),
        ];
        // anything else, such as the tag writer the save ends with, does nothing
        $dic = Mockery::mock(ContainerInterface::class);
        $dic->shouldReceive('get')->andReturnUsing(fn(string $id): mixed => $this->services[$id] ?? Mockery::mock($id)->shouldIgnoreMissing());

        $this->previousDic = $GLOBALS['dic'] ?? null;
        $GLOBALS['dic']    = $dic;

        // the rows and ids an earlier test read are gone
        database_object::clear_cache();
        new ReflectionProperty(Artist::class, '_mapcache')->setValue(null, []);
        new ReflectionProperty(Album::class, '_mapcache')->setValue(null, []);

        self::$pdo->exec('DELETE FROM `song`; DELETE FROM `album`; DELETE FROM `album_disk`; DELETE FROM `artist`; DELETE FROM `artist_map`; DELETE FROM `album_map`; DELETE FROM `object_count`; DELETE FROM `catalog_map`; DELETE FROM `catalog`; DELETE FROM `rating`; DELETE FROM `user_flag`; DELETE FROM `tag_map`; DELETE FROM `share`; DELETE FROM `playlist_data`;');
    }

    protected function song(int $artist, int $album, int $disk, ?int $owner = null): int
    {
        $song = self::insert('song', ['file' => '/tmp/' . uniqid() . '.mp3', 'catalog' => 1, 'artist' => $artist, 'album' => $album, 'album_disk' => $disk, 'disk' => 1, 'user_upload' => $owner, 'enabled' => 1]);
        self::insert('artist_map', ['artist_id' => $artist, 'object_type' => 'song', 'object_id' => $song]);
        self::$pdo->exec("INSERT IGNORE INTO `album_map` (`album_id`, `object_type`, `object_id`) VALUES ($album, 'song', $artist)");

        return $song;
    }

    /**
     * @return int[]
     */
    protected function songArtists(int $song): array
    {
        return array_map(intval(...), self::$pdo->query("SELECT `artist_id` FROM `artist_map` WHERE `object_type` = 'song' AND `object_id` = $song ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN));
    }

    protected function tearDown(): void
    {
        $GLOBALS['dic'] = $this->previousDic;
    }

    protected function value(string $sql): mixed
    {
        return self::$pdo->query($sql)->fetchColumn();
    }
}
