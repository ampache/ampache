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

use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\AlbumDisk;
use Ampache\Repository\Model\Artist;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Each field of the album, disk and artist dialogs as the models save it.
 */
class AlbumArtistEditDatabaseTest extends SongLibraryDatabaseTestCase
{
    private int $album;
    private int $artist;
    private int $disk;
    private int $song;

    /**
     * @return iterable<string, array{string, string, mixed}>
     */
    public static function provideAlbumFields(): iterable
    {
        yield 'year' => ['year', '1999', 1999];
        yield 'mbid' => ['mbid', '99999999-8888-7777-6666-555555555555', '99999999-8888-7777-6666-555555555555'];
        yield 'release group mbid' => ['mbid_group', '11111111-8888-7777-6666-555555555555', '11111111-8888-7777-6666-555555555555'];
        yield 'release type' => ['release_type', 'ep', 'ep'];
        yield 'release status' => ['release_status', 'bootleg', 'bootleg'];
        yield 'original year' => ['original_year', '1975', 1975];
        yield 'barcode' => ['barcode', '0123456789012', '0123456789012'];
        yield 'catalog number' => ['catalog_number', 'CAT-1', 'CAT-1'];
        yield 'version' => ['version', 'Deluxe', 'Deluxe'];
    }

    /**
     * @return iterable<string, array{string, string, mixed}>
     */
    public static function provideArtistFields(): iterable
    {
        yield 'summary' => ['summary', 'Four people', 'Four people'];
        yield 'place formed' => ['placeformed', 'Somewhere', 'Somewhere'];
        yield 'year formed' => ['yearformed', '1975', 1975];
        yield 'mbid' => ['mbid', '99999999-8888-7777-6666-555555555555', '99999999-8888-7777-6666-555555555555'];
        yield 'owner' => ['user', '9', 9];
        yield 'an owner that is no number' => ['user', 'someone', 2];
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function provideNamelessAlbumForms(): iterable
    {
        yield 'no name' => [['year' => '1999']];
        yield 'blank name' => [['name' => ' ', 'year' => '1999']];
    }

    public function testADiskDialogSavesTheFieldsOfItsAlbumToo(): void
    {
        new AlbumDisk($this->disk)->update($this->albumForm(['year' => '1999', 'barcode' => '0123456789012']));

        self::assertSame([1999, '0123456789012'], [$this->albumRow()['year'], $this->albumRow()['barcode']]);
    }

    public function testADiskSavesItsNumberSubtitleAndCatalogAndStaysTheSameDisk(): void
    {
        // with a second disk the album no longer answers for its only one, so the disk has to save itself
        self::insert('album_disk', ['album_id' => $this->album, 'disk' => 2, 'catalog' => 1]);
        self::$pdo->exec('UPDATE `album` SET `disk_count` = 2 WHERE `id` = ' . $this->album);

        $id = new AlbumDisk($this->disk)->update($this->albumForm(['disk' => '3', 'disksubtitle' => 'Live', 'catalog' => '1']));

        self::assertSame($this->disk, $id);
        self::assertSame(['album_id' => $this->album, 'disk' => 3, 'disksubtitle' => 'Live', 'catalog' => 1], $this->diskRow());
        self::assertSame(2, (int) $this->value('SELECT COUNT(*) FROM `album_disk`'));
    }

    public function testAnAlbumArtistNameCreatesTheArtistTheAlbumMovesTo(): void
    {
        // a typed artist ('Add New', or the search that replaces a long select) posts its name and no id
        $form = $this->albumForm(['album_artist_name' => 'Never Seen']);
        unset($form['album_artist']);

        new Album($this->album)->update($form);

        self::assertSame(
            (int) $this->value("SELECT `id` FROM `artist` WHERE `name` = 'Never Seen'"),
            $this->albumRow()['album_artist']
        );
    }

    public function testAnAlbumSavedAsItIsChangesNothing(): void
    {
        $before = [$this->albumRow(), $this->maps(), $this->value('SELECT `year` FROM `song` WHERE `id` = ' . $this->song)];

        new Album($this->album)->update($this->albumForm([]));

        self::assertSame($before, [$this->albumRow(), $this->maps(), $this->value('SELECT `year` FROM `song` WHERE `id` = ' . $this->song)]);
    }

    /**
     * @param array<string, string> $posted
     */
    #[DataProvider('provideNamelessAlbumForms')]
    public function testAnAlbumSavedWithoutANameKeepsItsPrefixAndName(array $posted): void
    {
        self::$pdo->exec("UPDATE `album` SET `prefix` = 'The' WHERE `id` = " . $this->album);

        $id = new Album($this->album)->update($posted);

        self::assertSame($this->album, $id);
        self::assertSame(['The', 'Record', 1999], [$this->albumRow()['prefix'], $this->albumRow()['name'], $this->albumRow()['year']]);
    }

    #[DataProvider('provideAlbumFields')]
    public function testAnAlbumSavesEachFieldAndKeepsItsNameArtistAndSongs(string $key, string $posted, mixed $expected): void
    {
        $id = new Album($this->album)->update($this->albumForm([$key => $posted]));

        $row = $this->albumRow();
        self::assertSame($this->album, $id);
        self::assertSame($expected, $row[$key]);
        self::assertSame(['Record', $this->artist], [$row['name'], $row['album_artist']]);
        self::assertSame([$this->album, $this->disk], $this->albumAndDisk($this->song));
    }

    #[DataProvider('provideArtistFields')]
    public function testAnArtistSavesEachFieldAndKeepsItsNameAndSongs(string $key, string $posted, mixed $expected): void
    {
        $id = new Artist($this->artist)->update(['name' => 'Band', $key => $posted]);

        $row = $this->artistRow();
        self::assertSame($this->artist, $id);
        self::assertSame($expected, $row[$key]);
        self::assertSame('Band', $row['name']);
        self::assertSame([$this->artist], $this->songArtists($this->song));
    }

    public function testANewAlbumNameIsSplitIntoPrefixAndNameAndKeepsTheAlbum(): void
    {
        $id = new Album($this->album)->update($this->albumForm(['name' => 'The Other Record']));

        self::assertSame($this->album, $id);
        self::assertSame(
            ['prefix' => 'The', 'name' => 'Other Record'],
            self::$pdo->query('SELECT `prefix`, `name` FROM `album` WHERE `id` = ' . $this->album)->fetch(PDO::FETCH_ASSOC)
        );
    }

    public function testANewAlbumVersionMarksItsSongsUpdated(): void
    {
        new Album($this->album)->update($this->albumForm(['version' => 'Deluxe']));

        // a version is part of the album like its name, so its songs count as changed
        self::assertGreaterThan(0, $this->value('SELECT `update_time` FROM `song` WHERE `id` = ' . $this->song));
    }

    public function testANewAlbumYearReachesItsSongs(): void
    {
        new Album($this->album)->update($this->albumForm(['year' => '1999']));

        self::assertSame(1999, $this->value('SELECT `year` FROM `song` WHERE `id` = ' . $this->song));
    }

    public function testANewArtistNameIsSplitIntoPrefixAndNameAndKeepsTheArtist(): void
    {
        $id = new Artist($this->artist)->update(['name' => 'The Other Band']);

        self::assertSame($this->artist, $id);
        self::assertSame(['The', 'Other Band'], [$this->artistRow()['prefix'], $this->artistRow()['name']]);
        self::assertSame([$this->artist], $this->songArtists($this->song));
    }

    public function testAnotherAlbumArtistTakesTheAlbumAndItsMapAlong(): void
    {
        $other = self::insert('artist', ['name' => 'Other Band']);

        new Album($this->album)->update($this->albumForm(['album_artist' => (string) $other]));

        self::assertSame($other, $this->albumRow()['album_artist']);
        self::assertSame(
            [$other],
            self::$pdo->query("SELECT `object_id` FROM `album_map` WHERE `object_type` = 'album' AND `album_id` = " . $this->album)->fetchAll(PDO::FETCH_COLUMN)
        );
        // the album is listed under its new artist, and no longer under the old one
        self::assertSame(
            [$other],
            self::$pdo->query("SELECT `artist_id` FROM `artist_map` WHERE `object_type` = 'album' AND `object_id` = " . $this->album)->fetchAll(PDO::FETCH_COLUMN)
        );
        // the song keeps the artist it is credited to
        self::assertSame([$this->artist], $this->songArtists($this->song));
    }

    public function testTheAlbumDialogSavesTheNumberAndSubtitleOfItsOnlyDisk(): void
    {
        new Album($this->album)->update($this->albumForm(['disk' => '2', 'disksubtitle' => 'Live']));

        self::assertSame(['album_id' => $this->album, 'disk' => 2, 'disksubtitle' => 'Live', 'catalog' => 1], $this->diskRow());
        self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM `album_disk`'));
    }

    public function testTheStateOfAnAlbumReachesItsSongsOnlyForAManagerAndOnlyWhenItMoves(): void
    {
        $this->signIn(AccessLevelEnum::CONTENT_MANAGER);
        new Album($this->album)->update($this->albumForm(['enabled' => '0']));
        self::assertSame([1, 1], [$this->albumRow()['enabled'], $this->value('SELECT `enabled` FROM `song` WHERE `id` = ' . $this->song)]);

        $this->signIn(AccessLevelEnum::MANAGER);
        new Album($this->album)->update($this->albumForm(['enabled' => '0']));
        self::assertSame([0, 0], [$this->albumRow()['enabled'], $this->value('SELECT `enabled` FROM `song` WHERE `id` = ' . $this->song)]);

        // a song turned back on by hand survives a save that leaves the album off
        self::$pdo->exec('UPDATE `song` SET `enabled` = 1 WHERE `id` = ' . $this->song);
        Album::clear_cache();
        new Album($this->album)->update($this->albumForm(['enabled' => '0', 'year' => '1999']));
        self::assertSame(1, $this->value('SELECT `enabled` FROM `song` WHERE `id` = ' . $this->song));
    }

    public function testTheStateOfAnArtistReachesItsAlbumsAndSongsOnlyForAManager(): void
    {
        $this->signIn(AccessLevelEnum::CONTENT_MANAGER);
        new Artist($this->artist)->update(['name' => 'Band', 'enabled' => '0']);
        self::assertSame([1, 1, 1], $this->enabledStates());

        $this->signIn(AccessLevelEnum::MANAGER);
        new Artist($this->artist)->update(['name' => 'Band', 'enabled' => '0']);
        self::assertSame([0, 0, 0], $this->enabledStates());
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->artist = self::insert('artist', ['name' => 'Band', 'user' => 2]);
        $this->album  = $this->album('Record', $this->artist);
        $this->disk   = self::insert('album_disk', ['album_id' => $this->album, 'disk' => 1, 'catalog' => 1]);
        $this->song   = $this->song($this->artist, $this->album, $this->disk, 2);
        self::$pdo->exec('UPDATE `album` SET `year` = 2001, `disk_count` = 1 WHERE `id` = ' . $this->album);
        self::$pdo->exec('UPDATE `song` SET `year` = 2001 WHERE `id` = ' . $this->song);
    }

    /**
     * The album dialog posts every field each time, so a save starts from what is stored
     *
     * @param array<string, string> $changed
     * @return array<string, string>
     */
    private function albumForm(array $changed): array
    {
        $row = $this->albumRow();

        return $changed + [
            'name' => (string) $row['name'],
            'album_artist' => (string) $row['album_artist'],
            'year' => (string) $row['year'],
            'mbid' => (string) $row['mbid'],
            'mbid_group' => (string) $row['mbid_group'],
            'release_type' => (string) $row['release_type'],
            'release_status' => (string) $row['release_status'],
            'original_year' => (string) $row['original_year'],
            'barcode' => (string) $row['barcode'],
            'catalog_number' => (string) $row['catalog_number'],
            'version' => (string) $row['version'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function albumRow(): array
    {
        return self::$pdo->query('SELECT * FROM `album` WHERE `id` = ' . $this->album)->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * @return array<string, mixed>
     */
    private function artistRow(): array
    {
        return self::$pdo->query('SELECT * FROM `artist` WHERE `id` = ' . $this->artist)->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * @return array<string, mixed>
     */
    private function diskRow(): array
    {
        return self::$pdo->query('SELECT `album_id`, `disk`, `disksubtitle`, `catalog` FROM `album_disk` WHERE `id` = ' . $this->disk)->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * @return list<int>
     */
    private function enabledStates(): array
    {
        return [
            $this->artistRow()['enabled'],
            $this->albumRow()['enabled'],
            $this->value('SELECT `enabled` FROM `song` WHERE `id` = ' . $this->song),
        ];
    }

    private function signIn(AccessLevelEnum $role): void
    {
        $privilegeChecker = $this->createStub(PrivilegeCheckerInterface::class);
        $privilegeChecker->method('check')->willReturnCallback(
            static fn(AccessTypeEnum $type, AccessLevelEnum $level): bool => $role->value >= $level->value
        );
        $this->provide(PrivilegeCheckerInterface::class, $privilegeChecker);
    }
}
