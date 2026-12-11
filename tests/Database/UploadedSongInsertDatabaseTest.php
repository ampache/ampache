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

use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Repository\Model\Song;
use Ampache\Repository\UserRepository;
use Ampache\Repository\UserRepositoryInterface;
use PDO;
use Psr\Log\NullLogger;

/**
 * Where a new file is filed when its tags name no artist or no album: under the uploader's own name, and in the
 * shared orphans only when nobody uploaded it.
 */
class UploadedSongInsertDatabaseTest extends SongLibraryDatabaseTestCase
{
    private const int ALICE = 2;
    private const int BOB   = 3;

    public function testAnUntaggedFileNobodyUploadedGoesToTheOrphans(): void
    {
        self::assertSame(
            ['artist' => 'Unknown (Orphaned)', 'artist_owner' => null, 'album' => 'Unknown (Orphaned)', 'album_artist' => 'Unknown (Orphaned)', 'user_upload' => null],
            $this->filed(null, '', '')
        );
    }

    public function testAnUntaggedUploadIsFiledUnderTheUploadersName(): void
    {
        self::assertSame(
            ['artist' => 'alice', 'artist_owner' => self::ALICE, 'album' => 'alice', 'album_artist' => 'alice', 'user_upload' => self::ALICE],
            $this->filed(self::ALICE, '', '')
        );
    }

    public function testAnUploadWithAnArtistButNoAlbumGetsAnAlbumNamedAfterTheUploaderUnderThatArtist(): void
    {
        self::assertSame(
            ['artist' => 'Band', 'artist_owner' => self::ALICE, 'album' => 'alice', 'album_artist' => 'Band', 'user_upload' => self::ALICE],
            $this->filed(self::ALICE, 'Band', '')
        );
    }

    public function testATaggedUploadCreatesItsArtistForTheUploader(): void
    {
        $song = $this->filed(self::ALICE, 'Band', 'Record');
        // one file cannot tell whether the album has one artist or many, so the album artist is settled later
        unset($song['album_artist']);

        self::assertSame(['artist' => 'Band', 'artist_owner' => self::ALICE, 'album' => 'Record', 'user_upload' => self::ALICE], $song);
    }

    public function testTwoUploadersEachGetTheirOwnArtistAndAlbumAndKeepThemOnTheNextUpload(): void
    {
        $this->filed(self::ALICE, '', '');
        $this->filed(self::ALICE, '', '');
        $bob = $this->filed(self::BOB, '', '');

        self::assertSame(self::BOB, $bob['artist_owner']);
        self::assertSame(
            [['name' => 'alice', 'user' => self::ALICE, 'songs' => 2], ['name' => 'bob', 'user' => self::BOB, 'songs' => 1]],
            self::$pdo->query('SELECT `artist`.`name`, `artist`.`user`, COUNT(`song`.`id`) AS `songs` FROM `artist` JOIN `song` ON `song`.`artist` = `artist`.`id` GROUP BY `artist`.`id` ORDER BY `artist`.`name`')->fetchAll(PDO::FETCH_ASSOC)
        );
        self::assertSame(2, (int) $this->value('SELECT COUNT(DISTINCT `album`) FROM `song`'));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->provide(UserRepositoryInterface::class, new UserRepository(new DbaDatabaseConnection(), new NullLogger()));
        self::$pdo->exec('DELETE FROM `user`');
        self::insert('user', ['id' => self::ALICE, 'username' => 'alice', 'access' => 25]);
        self::insert('user', ['id' => self::BOB, 'username' => 'bob', 'access' => 25]);
    }

    /**
     * Adds a file with these tags and returns where it ended up
     *
     * @return array<string, mixed>
     */
    private function filed(?int $uploader, string $artist, string $album): array
    {
        $tags = array_fill_keys([
            'albumartist', 'albumartist_id', 'barcode', 'bitrate', 'bpm', 'catalog_number', 'channels', 'comment', 'composer', 'disksubtitle', 'label',
            'language', 'license_id', 'lyrics', 'mb_albumartistid', 'mb_albumid', 'mb_albumid_group', 'mb_artistid', 'mbid',
            'original_year', 'r128_album_gain', 'r128_track_gain', 'rate', 'release_status', 'release_type',
            'replaygain_album_gain', 'replaygain_album_peak', 'replaygain_track_gain', 'replaygain_track_peak', 'version', 'year',
        ], null);
        $song = Song::insert([
            'file' => '/music/' . uniqid() . '.mp3',
            'catalog' => 1,
            'title' => 'A Song',
            'artist' => $artist,
            'album' => $album,
            'user_upload' => $uploader,
            'artists' => [],
            'mb_artistid_array' => [],
            'mb_albumartistid_array' => [],
            'genre' => [],
            'disk' => 1,
            'mode' => 'cbr',
            'size' => 1,
            'time' => 1,
            'track' => 1,
        ] + $tags);

        return self::$pdo->query(
            'SELECT `artist`.`name` AS `artist`, `artist`.`user` AS `artist_owner`, `album`.`name` AS `album`, `album_artist`.`name` AS `album_artist`, `song`.`user_upload`'
            . ' FROM `song` JOIN `artist` ON `artist`.`id` = `song`.`artist` JOIN `album` ON `album`.`id` = `song`.`album`'
            . ' LEFT JOIN `artist` AS `album_artist` ON `album_artist`.`id` = `album`.`album_artist` WHERE `song`.`id` = ' . (int) $song
        )->fetch(PDO::FETCH_ASSOC);
    }
}
