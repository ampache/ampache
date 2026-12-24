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

use Ampache\Config\AmpConfig;
use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Api\Edit\EditObjectAction;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Song\UploaderRefilingResolver;
use Ampache\Repository\LabelRepositoryInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\AlbumDisk;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\ShareRepositoryInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;

/**
 * An uploader saving the edit dialog of their own song, album, disk or artist: they may re-file their song under an
 * artist and album of their own, and nothing they post reaches what another account uploaded.
 */
class UploaderEditDatabaseTest extends SongLibraryDatabaseTestCase
{
    private const int OTHER    = 3;
    private const int UPLOADER = 2;

    /** @var array<string, int> */
    private array $ids = [];

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function provideNamelessArtistEdits(): iterable
    {
        yield 'no name' => [['summary' => 'bio']];
        yield 'blank name' => [['name' => ' ', 'summary' => 'bio']];
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function provideRefusedSongEdits(): iterable
    {
        yield 'artist id of another account' => [['artist' => 'theirArtist']];
        yield 'album id of another account' => [['album' => 'theirAlbum']];
        yield 'artist name of another account' => [['artist_name' => 'Theirs']];
        yield 'album name of another account' => [['album_name' => 'Their Album']];
        yield 'artist and album of another account' => [['artist' => 'theirArtist', 'album' => 'theirAlbum']];
        yield 'another owner' => [['user_upload' => 'other']];
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function provideRenamesOntoAnArtistNotTheirOwn(): iterable
    {
        yield 'name alone' => [['name' => 'Theirs']];
        yield 'name and a forged mbid' => [['name' => 'Theirs', 'mbid' => '99999999-8888-7777-6666-555555555555']];
        yield 'name of a catalog artist nobody owns' => [['name' => 'Nobodys']];
    }

    // a content manager renaming an album after another one of the same artist still merges the two, as before
    public function testAManagerRenamingAnAlbumAfterAnotherStillMergesThem(): void
    {
        $this->arrangeLibrary();
        $second = $this->album('Mine Too', $this->ids['myArtist']);
        $disk   = self::insert('album_disk', ['album_id' => $second, 'disk' => 1, 'catalog' => 1]);
        $song   = $this->song($this->ids['myArtist'], $second, $disk, self::UPLOADER);

        $this->edit('album', $second, ['name' => 'Mine', 'album_artist' => (string) $this->ids['myArtist']], true);

        self::assertSame($this->ids['myAlbum'], $this->albumAndDisk($song)[0]);
        self::assertSame($this->ids['myAlbum'], $this->albumAndDisk($this->ids['myOwnSong'])[0]);
    }

    // a content manager renaming an artist after another one still merges the two, as before
    public function testAManagerRenamingAnArtistAfterAnotherStillMergesThem(): void
    {
        $this->arrangeLibrary();

        $this->edit('artist', $this->ids['myArtist'], ['name' => 'Theirs'], true);

        self::assertSame([$this->ids['theirArtist']], $this->songArtists($this->ids['myOwnSong']));
        self::assertSame([$this->ids['theirArtist']], $this->songArtists($this->ids['theirOwnSong']));
    }

    /**
     * @param array<string, string> $posted
     */
    #[DataProvider('provideRefusedSongEdits')]
    public function testAnUploaderCannotFileTheirSongUnderWhatAnotherAccountOwns(array $posted): void
    {
        $this->arrangeLibrary();
        $before = [$this->maps(), $this->albumAndDisk($this->ids['mine']), $this->songArtists($this->ids['mine'])];

        $this->edit('song', $this->ids['mine'], array_map(fn(string $value): string => (string) ($this->ids[$value] ?? $value), $posted));

        self::assertSame($before, [$this->maps(), $this->albumAndDisk($this->ids['mine']), $this->songArtists($this->ids['mine'])]);
        self::assertSame(self::UPLOADER, (int) $this->value('SELECT `user_upload` FROM `song` WHERE `id` = ' . $this->ids['mine']));
    }

    public function testAnUploaderCannotHandTheirAlbumToAnotherArtist(): void
    {
        $this->arrangeLibrary();

        $this->edit('album', $this->ids['myAlbum'], ['name' => 'Mine Renamed', 'album_artist' => (string) $this->ids['theirArtist']]);

        self::assertSame($this->ids['myArtist'], (int) $this->value('SELECT `album_artist` FROM `album` WHERE `id` = ' . $this->ids['myAlbum']));
        self::assertSame('Mine Renamed', $this->value('SELECT `name` FROM `album` WHERE `id` = ' . $this->ids['myAlbum']));
    }

    public function testAnUploaderCannotMoveTheirDiskToAnotherCatalog(): void
    {
        $this->arrangeLibrary();

        $this->edit('album_disk', $this->ids['myDisk'], ['catalog' => '2']);

        self::assertSame(1, (int) $this->value('SELECT `catalog` FROM `album_disk` WHERE `id` = ' . $this->ids['myDisk']));
    }

    public function testAnUploaderFilesTheirSongUnderANewArtistAndAlbumOfTheirOwn(): void
    {
        $this->arrangeLibrary();
        $orphansBefore = $this->orphanRows();

        $this->edit('song', $this->ids['mine'], ['artist_name' => 'Brand New', 'album_name' => 'First Album']);

        $artist = (int) $this->value("SELECT `id` FROM `artist` WHERE `name` = 'Brand New'");
        $album  = (int) $this->value("SELECT `id` FROM `album` WHERE `name` = 'First Album'");
        self::assertSame(self::UPLOADER, (int) $this->value('SELECT `user` FROM `artist` WHERE `id` = ' . $artist));
        self::assertSame($artist, (int) $this->value('SELECT `album_artist` FROM `album` WHERE `id` = ' . $album));
        self::assertSame([$artist], $this->songArtists($this->ids['mine']));
        self::assertSame($album, $this->albumAndDisk($this->ids['mine'])[0]);
        self::assertSame($orphansBefore, $this->orphanRows());
    }

    // the album is moved first, so the new disk number is made on the new album and none is left empty on the old one
    public function testAnUploaderMovingTheirSongToAnotherAlbumAndDiskLeavesNoEmptyDisk(): void
    {
        $this->arrangeLibrary();
        $second     = $this->album('Mine Too', $this->ids['myArtist']);
        $secondDisk = self::insert('album_disk', ['album_id' => $second, 'disk' => 1, 'catalog' => 1]);
        $this->song($this->ids['myArtist'], $second, $secondDisk, self::UPLOADER);
        $moved = $this->song($this->ids['myArtist'], $this->ids['myAlbum'], $this->ids['myDisk'], self::UPLOADER);

        $this->edit('song', $moved, ['album' => (string) $second, 'disk' => '2']);

        [$album, $disk] = $this->albumAndDisk($moved);
        self::assertSame($second, $album);
        self::assertSame([$second, 2], [$this->diskAlbum($disk), (int) $this->value('SELECT `disk` FROM `album_disk` WHERE `id` = ' . $disk)]);
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM `album_disk` WHERE NOT EXISTS (SELECT 1 FROM `song` WHERE `song`.`album_disk` = `album_disk`.`id`)'));
        self::assertSame(1, (int) $this->value('SELECT `disk_count` FROM `album` WHERE `id` = ' . $this->ids['myAlbum']));
        self::assertSame(2, (int) $this->value('SELECT `disk_count` FROM `album` WHERE `id` = ' . $second));
        self::assertSame(1, (int) $this->value('SELECT `song_count` FROM `album_disk` WHERE `id` = ' . $disk));
    }

    public function testAnUploaderRenamingTheirArtistAfterAnotherOfTheirOwnMergesThem(): void
    {
        $this->arrangeLibrary();
        $second = self::insert('artist', ['name' => 'Mine Too', 'user' => self::UPLOADER]);
        $song   = $this->song($second, $this->ids['myAlbum'], $this->ids['myDisk'], self::UPLOADER);

        $response = $this->edit('artist', $this->ids['myArtist'], ['name' => 'Mine Too']);

        self::assertSame(200, $response?->getStatusCode());
        self::assertSame([$second], $this->songArtists($this->ids['myOwnSong']));
        self::assertSame([$second], $this->songArtists($song));
    }

    /**
     * @param array<string, string> $posted
     */
    #[DataProvider('provideRenamesOntoAnArtistNotTheirOwn')]
    public function testAnUploaderRenamingTheirArtistAfterOneNotTheirOwnIsRefusedWithAMessage(array $posted): void
    {
        $this->arrangeLibrary();
        $before = $this->maps();

        $response = $this->edit('artist', $this->ids['myArtist'], $posted + ['summary' => 'bio']);

        // the whole save is refused and says why, rather than quietly keeping the old name and saving the rest
        self::assertSame(409, $response?->getStatusCode());
        self::assertSame('That name already exists', (string) $response->getBody());
        self::assertSame('text/plain; charset=UTF-8', $response->getHeaderLine('Content-Type'));
        self::assertSame(['Mine', null], array_values(self::$pdo->query('SELECT `name`, `summary` FROM `artist` WHERE `id` = ' . $this->ids['myArtist'])->fetch(PDO::FETCH_ASSOC)));
        self::assertSame([$this->ids['myArtist']], $this->songArtists($this->ids['myOwnSong']));
        self::assertSame([$this->ids['theirArtist']], $this->songArtists($this->ids['theirOwnSong']));
        self::assertSame($before, $this->maps());
    }

    // a scan copies an mbid onto every artist sharing the name, and the save looks the new name up by that mbid
    public function testAnUploaderRenamingTheirArtistKeepsTheirSongsWhenTheOrphanSharesItsMbid(): void
    {
        $this->arrangeLibrary();
        self::$pdo->exec("UPDATE `artist` SET `mbid` = '11111111-2222-3333-4444-555555555555' WHERE `id` IN (" . $this->ids['orphan'] . ', ' . $this->ids['myArtist'] . ')');
        $orphansBefore = $this->orphanRows();

        $response = $this->edit('artist', $this->ids['myArtist'], ['name' => 'Brand New']);

        // no artist goes by the new name, so the refusal names the mbid that matched
        self::assertSame('That MusicBrainz ID belongs to another artist', (string) $response?->getBody());
        self::assertSame([$this->ids['myArtist']], $this->songArtists($this->ids['myOwnSong']));
        self::assertSame($orphansBefore, $this->orphanRows());
    }

    // the mbid of the artist finds the artist itself first, so the save renames it and merges nothing
    public function testAnUploaderRenamingTheirArtistWithItsOwnMbidAfterAnotherIsNotRefused(): void
    {
        $this->arrangeLibrary();
        self::$pdo->exec("UPDATE `artist` SET `mbid` = '11111111-2222-3333-4444-666666666666' WHERE `id` = " . $this->ids['myArtist']);

        $response = $this->edit('artist', $this->ids['myArtist'], ['name' => 'Theirs']);

        self::assertSame(200, $response?->getStatusCode());
        self::assertSame('Theirs', $this->value('SELECT `name` FROM `artist` WHERE `id` = ' . $this->ids['myArtist']));
        self::assertSame([$this->ids['myArtist']], $this->songArtists($this->ids['myOwnSong']));
        self::assertSame([$this->ids['theirArtist']], $this->songArtists($this->ids['theirOwnSong']));
    }

    public function testAnUploaderSavingTheirAlbumWithAnEmptyNameKeepsItsNameAndSongs(): void
    {
        $this->arrangeLibrary();

        $this->edit('album', $this->ids['myAlbum'], ['name' => '']);

        self::assertSame('Mine', $this->value('SELECT `name` FROM `album` WHERE `id` = ' . $this->ids['myAlbum']));
        self::assertSame([$this->ids['myAlbum'], $this->ids['myDisk']], $this->albumAndDisk($this->ids['myOwnSong']));
    }

    // the name is unchanged, so nothing is looked up and an mbid the orphan shares cannot refuse the save
    public function testAnUploaderSavingTheirArtistUnderItsOwnNameIsNotRefusedWhenTheOrphanSharesItsMbid(): void
    {
        $this->arrangeLibrary();
        self::$pdo->exec("UPDATE `artist` SET `mbid` = '11111111-2222-3333-4444-555555555555' WHERE `id` IN (" . $this->ids['orphan'] . ', ' . $this->ids['myArtist'] . ')');

        $response = $this->edit('artist', $this->ids['myArtist'], ['name' => 'Mine', 'summary' => 'bio']);

        self::assertSame(200, $response?->getStatusCode());
        self::assertSame('bio', $this->value('SELECT `summary` FROM `artist` WHERE `id` = ' . $this->ids['myArtist']));
    }

    /**
     * @param array<string, string> $posted
     */
    #[DataProvider('provideNamelessArtistEdits')]
    public function testAnUploaderSavingTheirArtistWithoutANameKeepsItsNameAndSongs(array $posted): void
    {
        $this->arrangeLibrary();
        $orphansBefore = $this->orphanRows();

        $response = $this->edit('artist', $this->ids['myArtist'], $posted);

        self::assertSame(200, $response?->getStatusCode());
        self::assertSame(['Mine', 'bio'], array_values(self::$pdo->query('SELECT `name`, `summary` FROM `artist` WHERE `id` = ' . $this->ids['myArtist'])->fetch(PDO::FETCH_ASSOC)));
        self::assertSame([$this->ids['myArtist']], $this->songArtists($this->ids['myOwnSong']));
        self::assertSame($orphansBefore, $this->orphanRows());
    }

    public function testAnUploaderTakesTheirSongOutOfTheOrphansIntoTheirOwnArtistAndAlbum(): void
    {
        $this->arrangeLibrary();
        $orphansBefore = $this->orphanRows();

        $this->edit('song', $this->ids['mine'], ['artist' => (string) $this->ids['myArtist'], 'album' => (string) $this->ids['myAlbum']]);

        self::assertSame([$this->ids['myArtist']], $this->songArtists($this->ids['mine']));
        self::assertSame($this->ids['myAlbum'], $this->albumAndDisk($this->ids['mine'])[0]);
        self::assertSame($orphansBefore, $this->orphanRows(), 'the songs another account left in the orphans stay as they were');
        self::assertSame([$this->ids['orphanAlbum'], $this->ids['orphanDisk']], $this->albumAndDisk($this->ids['theirs']));
    }

    protected function setUp(): void
    {
        parent::setUp();

        AmpConfig::set('upload_allow_edit', true, true);
    }

    protected function tearDown(): void
    {
        AmpConfig::set('upload_allow_edit', false, true);

        parent::tearDown();
    }

    /**
     * Two accounts that each uploaded a song left in the shared orphans, and an artist, album and song of their own
     */
    private function arrangeLibrary(): void
    {
        $orphan      = self::insert('artist', ['name' => 'Unknown (Orphaned)']);
        $orphanAlbum = $this->album('Unknown (Orphaned)', $orphan, 0);
        $orphanDisk  = self::insert('album_disk', ['album_id' => $orphanAlbum, 'disk' => 1, 'catalog' => 0]);
        $myArtist    = self::insert('artist', ['name' => 'Mine', 'user' => self::UPLOADER]);
        $myAlbum     = $this->album('Mine', $myArtist);
        $myDisk      = self::insert('album_disk', ['album_id' => $myAlbum, 'disk' => 1, 'catalog' => 1]);
        $theirArtist = self::insert('artist', ['name' => 'Theirs', 'user' => self::OTHER]);
        $theirAlbum  = $this->album('Their Album', $theirArtist);
        $theirDisk   = self::insert('album_disk', ['album_id' => $theirAlbum, 'disk' => 1, 'catalog' => 1]);
        // an artist a catalog scan made, which no account owns
        self::insert('artist', ['name' => 'Nobodys']);

        $this->ids = [
            'orphan' => $orphan,
            'orphanAlbum' => $orphanAlbum,
            'orphanDisk' => $orphanDisk,
            'myArtist' => $myArtist,
            'myAlbum' => $myAlbum,
            'myDisk' => $myDisk,
            'theirArtist' => $theirArtist,
            'theirAlbum' => $theirAlbum,
            'other' => self::OTHER,
            'mine' => $this->song($orphan, $orphanAlbum, $orphanDisk, self::UPLOADER),
            'theirs' => $this->song($orphan, $orphanAlbum, $orphanDisk, self::OTHER),
            'myOwnSong' => $this->song($myArtist, $myAlbum, $myDisk, self::UPLOADER),
            'theirOwnSong' => $this->song($theirArtist, $theirAlbum, $theirDisk, self::OTHER),
        ];
    }

    /**
     * Saves the edit dialog of an item as its uploader, or as a content manager
     *
     * @param array<string, string> $posted
     */
    private function edit(string $type, int $id, array $posted, bool $manager = false): ?ResponseInterface
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(($manager) ? 1 : self::UPLOADER);

        $gatekeeper = $this->createStub(GuiGatekeeperInterface::class);
        $gatekeeper->method('getUser')->willReturn($user);
        $gatekeeper->method('mayAccess')->willReturnCallback(
            static fn(AccessTypeEnum $accessType, AccessLevelEnum $level): bool => $manager || $level === AccessLevelEnum::USER
        );
        // upload_allow_edit is on, so the uploader edits what they own
        $gatekeeper->method('mayEditUpload')->willReturnCallback(
            static fn(?int $ownerId): bool => $manager || $ownerId === self::UPLOADER
        );

        $config = $this->createStub(ConfigContainerInterface::class);
        $config->method('isFeatureEnabled')->willReturnCallback(
            static fn(string $key): bool => $key === ConfigurationKeyEnum::UPLOAD_ALLOW_EDIT
        );

        $loader = $this->createStub(LibraryItemLoaderInterface::class);
        $loader->method('load')->willReturnCallback(static fn(LibraryItemEnum $itemType, int $itemId): Song|Album|AlbumDisk|Artist => match ($itemType) {
            LibraryItemEnum::ALBUM => new Album($itemId),
            LibraryItemEnum::ALBUM_DISK => new AlbumDisk($itemId),
            LibraryItemEnum::ARTIST => new Artist($itemId),
            default => new Song($itemId),
        });

        $factory = new Psr17Factory();

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['type' => $type . '_row', 'id' => (string) $id]);
        $request->method('getParsedBody')->willReturn(['id' => (string) $id] + $posted);

        return new EditObjectAction(
            $config,
            $this->createStub(LabelRepositoryInterface::class),
            $loader,
            new NullLogger(),
            $factory,
            $this->createStub(ShareRepositoryInterface::class),
            $this->createStub(BrowseFactoryInterface::class),
            $factory,
            new UploaderRefilingResolver(new NullLogger())
        )->run($request, $gatekeeper);
    }

    /**
     * The orphan artist, album and disk, and the song another account left there, as stored
     *
     * @return array<string, mixed>
     */
    private function orphanRows(): array
    {
        return [
            'artist_map' => $this->songArtists($this->ids['theirs']),
            'album_map' => [$this->hasAlbumMap($this->ids['orphanAlbum'], $this->ids['orphan'])],
            'album_disk' => self::$pdo->query('SELECT `id`, `album_id`, `disk`, `catalog` FROM `album_disk` WHERE `id` = ' . $this->ids['orphanDisk'])->fetchAll(),
            'album' => self::$pdo->query('SELECT `id`, `name`, `album_artist`, `catalog` FROM `album` WHERE `id` = ' . $this->ids['orphanAlbum'])->fetchAll(),
            'artist' => self::$pdo->query('SELECT `id`, `name`, `user` FROM `artist` WHERE `id` = ' . $this->ids['orphan'])->fetchAll(),
        ];
    }
}
