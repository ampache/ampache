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

use Ampache\Module\Song\UploaderRefilingResolver;
use Ampache\Repository\Model\Song;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;

/**
 * Where an uploader may re-file their own song: only under an artist and an album that are theirs, by id or by name.
 */
class UploaderRefilingResolverDatabaseTest extends SongLibraryDatabaseTestCase
{
    private const int OTHER    = 3;
    private const int UPLOADER = 2;

    /** @var array<string, int> */
    private array $ids = [];

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, string>}>
     */
    public static function provideRequestsThatCreateNothing(): iterable
    {
        yield 'nothing asked' => [[], []];
        yield 'their own artist by id' => [['artist' => 'mine'], ['artist' => 'mine']];
        yield 'an artist of another account by id' => [['artist' => 'theirs'], []];
        yield 'an artist nobody owns by id' => [['artist' => 'shared'], []];
        yield 'the add new choice' => [['artist' => '-1', 'album' => '-1'], []];
        yield 'the unchanged choice' => [['artist' => '-2', 'album' => '-2'], []];
        yield 'an id that is no number' => [['artist' => 'abc', 'album' => 'abc'], []];
        yield 'their own artist by name' => [['artist_name' => 'Mine'], ['artist' => 'mine']];
        yield 'their own artist by a padded name' => [['artist_name' => '  Mine '], ['artist' => 'mine']];
        yield 'an artist of another account by name' => [['artist_name' => 'Theirs'], []];
        yield 'an artist nobody owns by name' => [['artist_name' => 'Shared'], []];
        yield 'a name wins over an id' => [['artist' => 'mine', 'artist_name' => 'Theirs'], []];
        yield 'a blank name leaves the id' => [['artist' => 'mine', 'artist_name' => '   '], ['artist' => 'mine']];
        yield 'a name that is no string leaves the id' => [['artist' => 'mine', 'artist_name' => ['Theirs']], ['artist' => 'mine']];
        yield 'their own album by id' => [['album' => 'myAlbum'], ['album' => 'myAlbum']];
        yield 'an album of another account by id' => [['album' => 'theirAlbum'], []];
        yield 'an album nobody owns by id' => [['album' => 'looseAlbum'], []];
        yield 'their own album by name' => [['artist' => 'mine', 'album_name' => 'My Album'], ['artist' => 'mine', 'album' => 'myAlbum']];
        yield 'a new album with no artist of theirs to file it under' => [['album_name' => 'Brand New Album'], []];
        yield 'a new album under an artist of another account' => [['artist' => 'theirs', 'album_name' => 'Brand New Album'], []];
        yield 'both of another account' => [['artist' => 'theirs', 'album' => 'theirAlbum'], []];
        yield 'their artist and an album of another account' => [['artist' => 'mine', 'album' => 'theirAlbum'], ['artist' => 'mine']];
    }

    public function testAnAlbumNameAnotherAccountUsesGivesTheUploaderAnAlbumOfTheirOwn(): void
    {
        $result = $this->resolve($this->ids['song'], ['artist' => (string) $this->ids['mine'], 'album_name' => 'Their Album']);

        self::assertNotSame($this->ids['theirAlbum'], $result['album']);
        self::assertSame(
            ['name' => 'Their Album', 'album_artist' => $this->ids['mine'], 'catalog' => 1],
            $this->albumRow($result['album'])
        );
        self::assertSame($this->ids['theirs'], $this->albumRow($this->ids['theirAlbum'])['album_artist']);
    }

    public function testANewAlbumIsFiledUnderTheArtistTheSongAlreadyHasWhenThatOneIsTheirs(): void
    {
        $song = $this->song($this->ids['mine'], $this->ids['myAlbum'], $this->ids['myDisk'], self::UPLOADER);

        $result = $this->resolve($song, ['album_name' => 'Second Album']);

        self::assertSame(['album'], array_keys($result));
        self::assertSame(
            ['name' => 'Second Album', 'album_artist' => $this->ids['mine'], 'catalog' => 1],
            $this->albumRow($result['album'])
        );
    }

    public function testANewAlbumIsFiledUnderTheArtistTheyAskForInTheCatalogOfTheSong(): void
    {
        $result = $this->resolve($this->ids['song'], ['artist' => (string) $this->ids['mine'], 'album_name' => 'Second Album']);

        self::assertSame($this->ids['mine'], $result['artist']);
        self::assertSame(
            ['name' => 'Second Album', 'album_artist' => $this->ids['mine'], 'catalog' => 1],
            $this->albumRow($result['album'])
        );
    }

    public function testANewArtistNameCreatesAnArtistTheUploaderOwns(): void
    {
        $result = $this->resolve($this->ids['song'], ['artist_name' => 'Brand New', 'album_name' => 'First Album']);

        self::assertSame(
            ['name' => 'Brand New', 'user' => self::UPLOADER],
            self::$pdo->query('SELECT `name`, `user` FROM `artist` WHERE `id` = ' . $result['artist'])->fetch(PDO::FETCH_ASSOC)
        );
        self::assertSame(
            ['name' => 'First Album', 'album_artist' => $result['artist'], 'catalog' => 1],
            $this->albumRow($result['album'])
        );
    }

    /**
     * @param array<string, mixed> $requested
     * @param array<string, string> $expected
     */
    #[DataProvider('provideRequestsThatCreateNothing')]
    public function testOnlyWhatTheUploaderOwnsComesBackAndNothingIsCreated(array $requested, array $expected): void
    {
        $before = $this->rowCounts();

        $result = $this->resolve($this->ids['song'], array_map(
            fn(mixed $value): mixed => (is_string($value) && isset($this->ids[$value])) ? (string) $this->ids[$value] : $value,
            $requested
        ));

        self::assertSame(array_map(fn(string $key): int => $this->ids[$key], $expected), $result);
        self::assertSame($before, $this->rowCounts());
    }

    protected function setUp(): void
    {
        parent::setUp();

        $mine       = self::insert('artist', ['name' => 'Mine', 'user' => self::UPLOADER]);
        $theirs     = self::insert('artist', ['name' => 'Theirs', 'user' => self::OTHER]);
        $shared     = self::insert('artist', ['name' => 'Shared']);
        $myAlbum    = $this->album('My Album', $mine);
        $looseAlbum = $this->album('Loose', $shared);
        $looseDisk  = self::insert('album_disk', ['album_id' => $looseAlbum, 'disk' => 1, 'catalog' => 1]);

        $this->ids = [
            'mine' => $mine,
            'theirs' => $theirs,
            'shared' => $shared,
            'myAlbum' => $myAlbum,
            'myDisk' => self::insert('album_disk', ['album_id' => $myAlbum, 'disk' => 1, 'catalog' => 1]),
            'theirAlbum' => $this->album('Their Album', $theirs),
            'looseAlbum' => $looseAlbum,
            // the uploader's song, still under an artist and an album that are not theirs
            'song' => $this->song($shared, $looseAlbum, $looseDisk, self::UPLOADER),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function albumRow(int $album): array
    {
        return self::$pdo->query('SELECT `name`, `album_artist`, `catalog` FROM `album` WHERE `id` = ' . $album)->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, mixed> $requested
     * @return array{artist?: int, album?: int}
     */
    private function resolve(int $song, array $requested): array
    {
        return new UploaderRefilingResolver(new NullLogger())->resolve(new Song($song), self::UPLOADER, $requested);
    }

    /**
     * @return array{int, int}
     */
    private function rowCounts(): array
    {
        return [(int) $this->value('SELECT COUNT(*) FROM `artist`'), (int) $this->value('SELECT COUNT(*) FROM `album`')];
    }
}
