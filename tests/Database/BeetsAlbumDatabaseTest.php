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

use Ampache\Module\Beets\JsonHandler;
use Ampache\Module\Catalog\Catalog_beets;
use Ampache\Module\Database\database_object;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;

/**
 * The beets command line hands every field over as a string, names included, and its songs still find their artist
 * and album, on add as on verify.
 */
class BeetsAlbumDatabaseTest extends SongLibraryDatabaseTestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideNamesThatStartWithANumber(): iterable
    {
        yield 'artist 10cc' => ['10cc', 'Sheet Music'];
        yield 'artist 2Pac' => ['2Pac', 'Me Against the World'];
        yield 'album 1984' => ['Van Halen', '1984'];
    }

    // the release id, album artist and type were read under names beets does not use, so they stayed empty (#4054)
    public function testABeetsSongKeepsItsReleaseIdAlbumArtistAndType(): void
    {
        $json = json_encode([
            'id' => 7, 'format' => 'MP3', 'disc' => 1, 'length' => 200.5, 'comments' => '', 'bitrate' => 320000, 'genre' => 'Rock',
            'album' => 'Beets Release', 'year' => 2001, 'albumartist' => 'Beets Album Artist', 'mb_albumid' => '0c7a1b4e-1111-4b2b-9d3c-5a6f7e8d9c0b',
            'mb_trackid' => '9f8e7d6c-2222-4a3b-8c4d-1e2f3a4b5c6d', 'albumtype' => 'album', 'albumstatus' => 'official', 'catalognum' => 'CAT-01',
        ]);
        $song            = new JsonHandler('http://beets.test')->parse((string) $json);
        $song['catalog'] = 1;

        $catalog = new ReflectionClass(Catalog_beets::class)->newInstanceWithoutConstructor();
        $album   = new ReflectionMethod($catalog, 'checkAlbum')->invoke($catalog, $song);

        self::assertSame('9f8e7d6c-2222-4a3b-8c4d-1e2f3a4b5c6d', $song['mbid']);
        self::assertSame(
            ['0c7a1b4e-1111-4b2b-9d3c-5a6f7e8d9c0b', 'album', 'official', 'CAT-01', 'Beets Album Artist'],
            array_values(self::$pdo->query('SELECT `album`.`mbid`, `release_type`, `release_status`, `catalog_number`, `artist`.`name` FROM `album` LEFT JOIN `artist` ON `artist`.`id` = `album`.`album_artist` WHERE `album`.`id` = ' . $album)->fetch(PDO::FETCH_ASSOC))
        );
    }

    public function testAStringOnlyBeetsSongFindsItsAlbum(): void
    {
        $album = self::insert('album', ['name' => 'Beets Album', 'year' => 2001, 'original_year' => 1999, 'catalog' => 1]);
        $song  = ['catalog' => 1, 'album' => 'Beets Album', 'year' => '2001', 'original_year' => '1999', 'mb_releasegroupid' => '', 'release_type' => '', 'barcode' => ''];

        $catalog = new ReflectionClass(Catalog_beets::class)->newInstanceWithoutConstructor();

        self::assertSame($album, new ReflectionMethod($catalog, 'checkAlbum')->invoke($catalog, $song));
    }

    // a name was taken for an id, so "10cc" re-filed the song onto artist 10 and "1984" onto album 1984
    #[DataProvider('provideNamesThatStartWithANumber')]
    public function testVerifyingASongTwiceLeavesItWhereItWas(string $artistName, string $albumName): void
    {
        // the ids a name starting with a number would be read as
        self::insert('artist', ['id' => 2, 'name' => 'Decoy Two']);
        self::insert('artist', ['id' => 10, 'name' => 'Decoy Ten']);
        self::insert('album', ['id' => 1984, 'name' => 'Decoy Album', 'year' => 0, 'catalog' => 1]);
        $artist = self::insert('artist', ['name' => $artistName]);
        $album  = self::insert('album', ['name' => $albumName, 'year' => 1990, 'catalog' => 1]);
        $disk   = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => 1, 'song_count' => 1]);
        $song   = $this->song($artist, $album, $disk);
        $file   = (string) $this->value('SELECT `file` FROM `song` WHERE `id` = ' . $song);
        $before = $this->maps();

        $catalog     = new ReflectionClass(Catalog_beets::class)->newInstanceWithoutConstructor();
        $catalog->id = 1;
        // every field comes as a string, and a song with no original year sends an empty one
        $beetsSong = ['file' => $file, 'title' => 'Title', 'artist' => $artistName, 'album' => $albumName, 'year' => '1990', 'original_year' => '', 'disk' => '1', 'track' => '1', 'mb_artistid' => '', 'mb_releasegroupid' => '', 'release_type' => '', 'mbid' => ''];
        $catalog->verifySong($beetsSong);
        // the next verify is a run of its own
        database_object::clear_cache();
        $catalog->verifySong($beetsSong);

        self::assertSame([$artist], $this->songArtists($song));
        self::assertSame($artist, (int) $this->value('SELECT `artist` FROM `song` WHERE `id` = ' . $song));
        self::assertSame([$album, $disk], $this->albumAndDisk($song));
        self::assertSame($before, $this->maps());
        self::assertSame(1, (int) $this->value('SELECT `song_count` FROM `album_disk` WHERE `id` = ' . $disk));
    }
}
