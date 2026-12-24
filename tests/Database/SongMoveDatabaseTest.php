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

use Ampache\Module\Database\database_object;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Module\Database\RandomIdSampler;
use Ampache\Repository\AlbumRepository;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\AlbumDisk;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\Song;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;

/**
 * Editing one song's artist or album moves that song alone: the other songs of its old artist and album, and their
 * maps and disk, stay where they were.
 */
class SongMoveDatabaseTest extends SongLibraryDatabaseTestCase
{
    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function provideOtherPlaysOfTheSameSecondAndUser(): iterable
    {
        // the moved song was streamed with no agent
        yield 'from another agent' => [['agent' => 'phone', 'count_type' => 'stream']];
        yield 'downloaded instead of streamed' => [['count_type' => 'download']];
    }

    public function testAFileWithNoSubtitleLeavesTheSubtitleOfTheDiskAlone(): void
    {
        $artist = self::insert('artist', ['name' => 'Band']);
        $album  = $this->album('Retagged', $artist);
        $disk   = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => 1, 'disksubtitle' => 'Kept']);

        self::assertSame($disk, AlbumDisk::check($album, 1, 1));
        self::assertSame('Kept', self::$pdo->query('SELECT `disksubtitle` FROM `album_disk` WHERE `id` = ' . $disk)->fetchColumn());
    }

    public function testAnExistingDiskCheckedAgainDoesNotCountItsSongsTwice(): void
    {
        $artist = self::insert('artist', ['name' => 'Band']);
        $album  = $this->album('Counted', $artist);
        self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => 1, 'song_count' => 2]);

        // every verify asks for the disk of each song again, here with a subtitle the disk did not have yet
        AlbumDisk::check($album, 1, 1, 'Live');
        AlbumDisk::check($album, 1, 1, 'Live');

        self::assertSame(2, (int) $this->value('SELECT `song_count` FROM `album_disk` WHERE `album_id` = ' . $album . ' AND `disk` = 1'));
    }

    /**
     * @param array<string, string> $otherPlay
     */
    #[DataProvider('provideOtherPlaysOfTheSameSecondAndUser')]
    public function testAnotherSongPlayedInTheSameSecondByTheSameUserKeepsItsAlbumAndArtistPlays(array $otherPlay): void
    {
        $artist    = self::insert('artist', ['name' => 'Artist']);
        $newArtist = self::insert('artist', ['name' => 'New Artist']);
        $oldAlbum  = $this->album('Old', $artist);
        $newAlbum  = $this->album('New', $newArtist);
        $disk      = self::insert('album_disk', ['album_id' => $oldAlbum, 'disk' => 1, 'catalog' => 1]);
        $moved     = $this->song($artist, $oldAlbum, $disk);
        $stays     = $this->song($artist, $oldAlbum, $disk);
        $this->play($moved, $oldAlbum, $artist, 1000);
        foreach (['song' => $stays, 'album' => $oldAlbum, 'artist' => $artist] as $type => $id) {
            self::insert('object_count', ['object_type' => $type, 'object_id' => $id, 'date' => 1000, 'user' => 2] + $otherPlay);
        }

        new Song($moved)->update(['artist' => $newArtist, 'album' => $newAlbum]);

        self::assertSame([1000], $this->plays('album', $newAlbum));
        self::assertSame([1000], $this->plays('album', $oldAlbum));
        self::assertSame([1000], $this->plays('artist', $newArtist));
        self::assertSame([1000], $this->plays('artist', $artist));
    }

    public function testAnotherSongPlayedInTheSameSecondKeepsItsAlbumAndArtistPlays(): void
    {
        $artist    = self::insert('artist', ['name' => 'Artist']);
        $newArtist = self::insert('artist', ['name' => 'New Artist']);
        $oldAlbum  = $this->album('Old', $artist);
        $newAlbum  = $this->album('New', $newArtist);
        $disk      = self::insert('album_disk', ['album_id' => $oldAlbum, 'disk' => 1, 'catalog' => 1]);
        $moved     = $this->song($artist, $oldAlbum, $disk);
        $stays     = $this->song($artist, $oldAlbum, $disk);
        $this->play($moved, $oldAlbum, $artist, 1000);
        // another user played the song that stays in the very same second
        foreach (['song' => $stays, 'album' => $oldAlbum, 'artist' => $artist] as $type => $id) {
            self::insert('object_count', ['object_type' => $type, 'object_id' => $id, 'date' => 1000, 'user' => 3, 'count_type' => 'stream']);
        }

        new Song($moved)->update(['artist' => $newArtist, 'album' => $newAlbum]);

        self::assertSame([1000], $this->plays('album', $newAlbum));
        self::assertSame([1000], $this->plays('album', $oldAlbum));
        self::assertSame([1000], $this->plays('artist', $newArtist));
        self::assertSame([1000], $this->plays('artist', $artist));
    }

    public function testARetaggedSubtitleReachesTheDiskWithoutChangingItsId(): void
    {
        $artist = self::insert('artist', ['name' => 'Band']);
        $album  = $this->album('Retagged', $artist);
        $disk   = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => 1, 'disksubtitle' => 'Old']);

        self::assertSame($disk, AlbumDisk::check($album, 1, 1, 'New'));
        self::assertSame('New', self::$pdo->query('SELECT `disksubtitle` FROM `album_disk` WHERE `id` = ' . $disk)->fetchColumn());
    }

    public function testARoundTripBackToTheFirstAlbumLeavesEveryMapAsItWas(): void
    {
        $artist = self::insert('artist', ['name' => 'Band']);
        $first  = $this->album('First', $artist);
        $second = $this->album('Second', $artist);
        $one    = self::insert('album_disk', ['album_id' => $first, 'disk' => 1, 'catalog' => 1]);
        $two    = self::insert('album_disk', ['album_id' => $second, 'disk' => 1, 'catalog' => 1]);
        $moved  = $this->song($artist, $first, $one);
        $this->song($artist, $first, $one);
        $this->song($artist, $second, $two);
        $before = $this->maps();

        new Song($moved)->update(['album' => $second]);
        // each save is a request of its own, which reads the song afresh
        database_object::clear_cache();
        new Song($moved)->update(['album' => $first]);

        self::assertSame([$first, $one], $this->albumAndDisk($moved));
        self::assertSame($before, $this->maps());
    }

    public function testChangingTheDiskNumberJoinsThatDiskWithoutWipingIt(): void
    {
        $artist = self::insert('artist', ['name' => 'Band']);
        $album  = $this->album('Two Sides', $artist);
        $sideA  = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => 1, 'disksubtitle' => 'Side A']);
        $sideB  = self::insert('album_disk', ['album_id' => $album, 'disk' => 2, 'catalog' => 1, 'disksubtitle' => 'Side B']);
        $moved  = $this->song($artist, $album, $sideA);
        $there  = $this->song($artist, $album, $sideB);
        self::$pdo->exec('UPDATE `song` SET `disk` = 2 WHERE `id` = ' . $there);

        new Song($moved)->update(['disk' => 2]);

        self::assertSame([$album, $sideB], $this->albumAndDisk($moved));
        self::assertSame([$album, $sideB], $this->albumAndDisk($there));
        self::assertSame('Side B', self::$pdo->query('SELECT `disksubtitle` FROM `album_disk` WHERE `id` = ' . $sideB)->fetchColumn());
    }

    public function testMovingACompilationSongCreditsItsOwnArtistOnTheNewAlbum(): void
    {
        $various  = self::insert('artist', ['name' => 'Various Artists']);
        $singer   = self::insert('artist', ['name' => 'Singer']);
        $other    = self::insert('artist', ['name' => 'Other']);
        $sampler  = $this->album('Sampler', $various);
        $solo     = $this->album('Solo', $other);
        $disk     = self::insert('album_disk', ['album_id' => $sampler, 'disk' => 1, 'catalog' => 1]);
        $moved    = $this->song($singer, $sampler, $disk);
        $stays    = $this->song($other, $sampler, $disk);

        new Song($moved)->update(['album' => $solo]);

        self::assertSame([$singer], $this->songArtists($moved));
        self::assertTrue($this->hasAlbumMap($solo, $singer));
        self::assertFalse($this->hasAlbumMap($sampler, $singer), 'no song of the sampler credits the singer any more');
        self::assertTrue($this->hasAlbumMap($sampler, $other));
        self::assertSame([$sampler, $disk], $this->albumAndDisk($stays));
        self::assertSame($various, (int) $this->value('SELECT `album_artist` FROM `album` WHERE `id` = ' . $sampler));
        self::assertSame($other, (int) $this->value('SELECT `album_artist` FROM `album` WHERE `id` = ' . $solo));
    }

    public function testMovingAFeaturingSongKeepsItsGuestAndLeavesTheMainArtistsOtherSongs(): void
    {
        $main   = self::insert('artist', ['name' => 'Main']);
        $guest  = self::insert('artist', ['name' => 'Guest']);
        $new    = self::insert('artist', ['name' => 'New']);
        $album  = $this->album('Duets', $main);
        $disk   = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => 1]);
        $duet   = $this->song($main, $album, $disk);
        $solo   = $this->song($main, $album, $disk);
        self::insert('artist_map', ['artist_id' => $guest, 'object_type' => 'song', 'object_id' => $duet]);
        self::insert('album_map', ['album_id' => $album, 'object_type' => 'song', 'object_id' => $guest]);

        new Song($duet)->update(['artist' => $new]);

        self::assertSame([$guest, $new], $this->songArtists($duet));
        self::assertSame([$main], $this->songArtists($solo));
        self::assertTrue($this->hasAlbumMap($album, $guest));
        self::assertTrue($this->hasAlbumMap($album, $new));
        self::assertTrue($this->hasAlbumMap($album, $main), 'the solo song still credits the main artist');
    }

    public function testMovingASongAndItsDiskInOneSaveCountsTheNewAlbumRight(): void
    {
        $artist = self::insert('artist', ['name' => 'Band']);
        $old    = $this->album('Old', $artist);
        $new    = $this->album('New', $artist);
        $disk   = self::insert('album_disk', ['album_id' => $old, 'disk' => 1, 'catalog' => 1]);
        $moved  = $this->song($artist, $old, $disk);
        $this->song($artist, $old, $disk);
        // the album song count only counts songs of an enabled catalog
        self::$pdo->exec("INSERT IGNORE INTO `catalog` (`id`, `name`, `catalog_type`, `enabled`, `rename_pattern`, `sort_pattern`) VALUES (1, 'Music', 'local', 1, '', '')");

        new Song($moved)->update(['album' => $new, 'disk' => 3]);

        $newDisk = $this->albumAndDisk($moved)[1];
        self::assertSame(1, (int) self::$pdo->query('SELECT `song_count` FROM `album_disk` WHERE `id` = ' . $newDisk)->fetchColumn());
        self::assertSame(1, (int) self::$pdo->query('SELECT `song_count` FROM `album` WHERE `id` = ' . $new)->fetchColumn());
        self::assertSame(
            (int) self::$pdo->query('SELECT COUNT(DISTINCT `disk`) FROM `album_disk` WHERE `album_id` = ' . $new)->fetchColumn(),
            (int) self::$pdo->query('SELECT `disk_count` FROM `album` WHERE `id` = ' . $new)->fetchColumn()
        );
    }

    public function testMovingASongAndItsDiskInOneSaveLeavesNoEmptyDisk(): void
    {
        $artist = self::insert('artist', ['name' => 'Band']);
        $old    = $this->album('Old', $artist);
        $new    = $this->album('New', $artist);
        $disk   = self::insert('album_disk', ['album_id' => $old, 'disk' => 1, 'catalog' => 1]);
        $moved  = $this->song($artist, $old, $disk);

        new Song($moved)->update(['album' => $new, 'disk' => 3]);

        // the song lands on disk 3 straight away, so no disk 1 is made on the new album on the way
        self::assertSame([3], array_map(intval(...), self::$pdo->query('SELECT `disk` FROM `album_disk` WHERE `album_id` = ' . $new)->fetchAll(PDO::FETCH_COLUMN)));
    }

    public function testMovingASongLeavesRatingsFavoritesTagsSharesAndPlaylistsWhereTheyWere(): void
    {
        $artist = self::insert('artist', ['name' => 'Band']);
        $old    = $this->album('Old', $artist);
        $new    = $this->album('New', $artist);
        $disk   = self::insert('album_disk', ['album_id' => $old, 'disk' => 1, 'catalog' => 1]);
        $moved  = $this->song($artist, $old, $disk);
        $this->song($artist, $old, $disk);
        $tag = self::insert('tag', ['name' => 'rock']);
        foreach (['song' => $moved, 'album' => $old] as $type => $id) {
            self::insert('rating', ['user' => 2, 'object_type' => $type, 'object_id' => $id, 'rating' => 4]);
            self::insert('user_flag', ['user' => 2, 'object_type' => $type, 'object_id' => $id]);
            self::insert('tag_map', ['tag_id' => $tag, 'object_type' => $type, 'object_id' => $id, 'user' => 2]);
            self::insert('share', ['user' => 2, 'object_type' => $type, 'object_id' => $id, 'secret' => $type]);
        }
        self::insert('playlist_data', ['playlist' => 1, 'object_type' => 'song', 'object_id' => $moved, 'track' => 1]);
        $before = $this->attachments();

        new Song($moved)->update(['album' => $new]);

        self::assertSame($before, $this->attachments());
    }

    public function testMovingASongOntoADiskWithNoSubtitleLeavesItWithout(): void
    {
        $artist = self::insert('artist', ['name' => 'Band']);
        $old    = $this->album('Old', $artist);
        $new    = $this->album('New', $artist);
        $from   = self::insert('album_disk', ['album_id' => $old, 'disk' => 1, 'catalog' => 1, 'disksubtitle' => 'Live']);
        $to     = self::insert('album_disk', ['album_id' => $new, 'disk' => 1, 'catalog' => 1]);
        $moved  = $this->song($artist, $old, $from);

        new Song($moved)->update(['album' => $new]);

        self::assertSame([$new, $to], $this->albumAndDisk($moved));
        self::assertNull(self::$pdo->query('SELECT `disksubtitle` FROM `album_disk` WHERE `id` = ' . $to)->fetchColumn());
    }

    public function testMovingASongOntoAnAlbumJoinsItsDiskWithoutWipingIt(): void
    {
        $artist = self::insert('artist', ['name' => 'Band']);
        $old    = $this->album('Old', $artist);
        $new    = $this->album('New', $artist);
        $from   = self::insert('album_disk', ['album_id' => $old, 'disk' => 1, 'catalog' => 1]);
        $to     = self::insert('album_disk', ['album_id' => $new, 'disk' => 1, 'catalog' => 1, 'disksubtitle' => 'Side A']);
        $moved  = $this->song($artist, $old, $from);
        $there  = $this->song($artist, $new, $to);

        new Song($moved)->update(['album' => $new]);

        self::assertSame([$new, $to], $this->albumAndDisk($moved));
        self::assertSame([$new, $to], $this->albumAndDisk($there));
        self::assertSame('Side A', self::$pdo->query('SELECT `disksubtitle` FROM `album_disk` WHERE `id` = ' . $to)->fetchColumn());
    }

    public function testMovingASongToAnAlbumOfAnotherCatalogKeepsItInItsOwnCatalog(): void
    {
        $artist  = self::insert('artist', ['name' => 'Band']);
        $old     = $this->album('Old', $artist);
        $there   = $this->album('There', $artist, 2);
        $disk    = self::insert('album_disk', ['album_id' => $old, 'disk' => 1, 'catalog' => 1]);
        $theirs  = self::insert('album_disk', ['album_id' => $there, 'disk' => 1, 'catalog' => 2]);
        $moved   = $this->song($artist, $old, $disk);
        $this->song($artist, $old, $disk);

        new Song($moved)->update(['album' => $there]);

        [$album, $newDisk] = $this->albumAndDisk($moved);
        self::assertSame($there, $album);
        self::assertNotSame($theirs, $newDisk, 'the disk of the other catalog only holds the files of that catalog');
        self::assertSame(1, (int) $this->value('SELECT `catalog` FROM `album_disk` WHERE `id` = ' . $newDisk));
        self::assertSame(1, (int) $this->value('SELECT `catalog` FROM `song` WHERE `id` = ' . $moved));
        self::assertSame(1, (int) $this->value("SELECT COUNT(*) FROM `catalog_map` WHERE `catalog_id` = 1 AND `object_type` = 'album' AND `object_id` = " . $there));
    }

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

    public function testSavingAnAlbumWithAnEmptyNameKeepsItsNameAndSongs(): void
    {
        // an empty name used to resolve to the shared orphan album and merge every song of this one into it
        $orphan = self::insert('artist', ['name' => 'Unknown (Orphaned)']);
        $this->album('Unknown (Orphaned)', $orphan, 0);
        $artist = self::insert('artist', ['name' => 'Band']);
        $album  = $this->album('Kept', $artist);
        $disk   = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => 1]);
        $song   = $this->song($artist, $album, $disk);

        new Album($album)->update(['name' => ' ', 'album_artist' => $artist]);

        self::assertSame('Kept', self::$pdo->query('SELECT `name` FROM `album` WHERE `id` = ' . $album)->fetchColumn());
        self::assertSame($album, $this->albumAndDisk($song)[0]);
    }

    public function testSavingAnArtistWithABlankNameKeepsItsNameAndSongs(): void
    {
        $orphan = self::insert('artist', ['name' => 'Unknown (Orphaned)']);
        $artist = self::insert('artist', ['name' => 'Mine']);
        $album  = $this->album('Mine', $artist);
        $disk   = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => 1]);
        $song   = $this->song($artist, $album, $disk);

        // a blank name used to resolve to the shared orphan artist and merge every song of this one into it
        new Artist($artist)->update(['name' => ' ', 'summary' => 'bio']);

        self::assertSame('Mine', self::$pdo->query('SELECT `name` FROM `artist` WHERE `id` = ' . $artist)->fetchColumn());
        self::assertSame([$artist], $this->songArtists($song));
        self::assertSame(0, (int) self::$pdo->query('SELECT COUNT(*) FROM `artist_map` WHERE `artist_id` = ' . $orphan)->fetchColumn());
    }

    public function testSavingAnArtistWithoutANameKeepsItsName(): void
    {
        self::insert('artist', ['name' => 'Unknown (Orphaned)']);
        $artist = self::insert('artist', ['name' => 'Mine', 'user' => 2]);
        $album  = $this->album('Mine', $artist);
        $disk   = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => 1]);
        $song   = $this->song($artist, $album, $disk, 2);

        new Artist($artist)->update(['summary' => 'bio']);

        self::assertSame('Mine', self::$pdo->query('SELECT `name` FROM `artist` WHERE `id` = ' . $artist)->fetchColumn());
        self::assertSame([$artist], $this->songArtists($song));
    }

    public function testSavingOnlyANewTitleMovesNothing(): void
    {
        $artist = self::insert('artist', ['name' => 'Band']);
        $album  = $this->album('Kept', $artist);
        $disk   = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => 1, 'disksubtitle' => 'Side A']);
        $song   = $this->song($artist, $album, $disk);
        foreach (['artist' => $artist, 'song_artist' => $artist, 'album' => $album, 'album_disk' => $disk] as $type => $id) {
            self::insert('catalog_map', ['catalog_id' => 1, 'object_type' => $type, 'object_id' => $id]);
        }
        $this->play($song, $album, $artist, 1000);
        $before = $this->rowsAsStored();

        // the form posts every field back, the unchanged artist, album and disk among them
        new Song($song)->update(['title' => 'Renamed', 'artist' => (string) $artist, 'album' => (string) $album, 'disk' => '1', 'year' => '0']);

        self::assertSame('Renamed', $this->value('SELECT `title` FROM `song` WHERE `id` = ' . $song));
        self::assertSame($before, $this->rowsAsStored());
    }

    public function testTheDiskIsMadeOnTheNewAlbumWhateverTheOrderOfTheFieldsSaved(): void
    {
        $artist = self::insert('artist', ['name' => 'Band']);
        $old    = $this->album('Old', $artist);
        $new    = $this->album('New', $artist);
        $disk   = self::insert('album_disk', ['album_id' => $old, 'disk' => 1, 'catalog' => 1]);
        $moved  = $this->song($artist, $old, $disk);
        $this->song($artist, $old, $disk);
        self::$pdo->exec("INSERT IGNORE INTO `catalog` (`id`, `name`, `catalog_type`, `enabled`, `rename_pattern`, `sort_pattern`) VALUES (1, 'Music', 'local', 1, '', '')");

        // an api client may send the disk before the album
        new Song($moved)->update(['disk' => 3, 'album' => $new]);

        [$album, $newDisk] = $this->albumAndDisk($moved);
        self::assertSame($new, $album);
        self::assertSame($new, $this->diskAlbum($newDisk));
        self::assertSame(0, (int) self::$pdo->query('SELECT COUNT(*) FROM `album_disk` WHERE `album_id` = ' . $old . ' AND `disk` = 3')->fetchColumn());
    }

    public function testTheLastSongLeavingAnAlbumLetsTheCleanupTakeThatAlbumAlone(): void
    {
        $artist     = self::insert('artist', ['name' => 'Band']);
        $left       = $this->album('Left', $artist);
        $target     = $this->album('Target', $artist);
        $kept       = $this->album('Kept', $artist);
        $leftDisk   = self::insert('album_disk', ['album_id' => $left, 'disk' => 1, 'catalog' => 1]);
        $targetDisk = self::insert('album_disk', ['album_id' => $target, 'disk' => 1, 'catalog' => 1]);
        $keptDisk   = self::insert('album_disk', ['album_id' => $kept, 'disk' => 1, 'catalog' => 1]);
        $moved      = $this->song($artist, $left, $leftDisk);
        $this->song($artist, $target, $targetDisk);
        $this->song($artist, $kept, $keptDisk);

        new Song($moved)->update(['album' => $target]);
        new AlbumRepository(new DbaDatabaseConnection(), new NullLogger(), new RandomIdSampler(new DbaDatabaseConnection()))->collectGarbage();

        self::assertSame([$target, $targetDisk], $this->albumAndDisk($moved));
        self::assertSame([$kept, $target], array_map(intval(...), self::$pdo->query('SELECT `id` FROM `album` ORDER BY `name`')->fetchAll(PDO::FETCH_COLUMN)));
        self::assertSame([$targetDisk, $keptDisk], array_map(intval(...), self::$pdo->query('SELECT `id` FROM `album_disk` ORDER BY `id`')->fetchAll(PDO::FETCH_COLUMN)));
        self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM `artist` WHERE `id` = ' . $artist));
    }

    public function testTheMovedSongTakesItsOwnAlbumAndArtistPlaysAlong(): void
    {
        $old      = self::insert('artist', ['name' => 'Old']);
        $new      = self::insert('artist', ['name' => 'New']);
        $oldAlbum = $this->album('Old', $old);
        $newAlbum = $this->album('New', $new);
        $disk     = self::insert('album_disk', ['album_id' => $oldAlbum, 'disk' => 1, 'catalog' => 1]);
        $moved    = $this->song($old, $oldAlbum, $disk);
        $stays    = $this->song($old, $oldAlbum, $disk);
        $this->play($moved, $oldAlbum, $old, 1000);
        $this->play($stays, $oldAlbum, $old, 2000);

        new Song($moved)->update(['artist' => $new, 'album' => $newAlbum]);

        self::assertSame([1000], $this->plays('album', $newAlbum));
        self::assertSame([2000], $this->plays('album', $oldAlbum));
        self::assertSame([1000], $this->plays('artist', $new));
        self::assertSame([2000], $this->plays('artist', $old));
    }

    public function testTheOldArtistLeavesTheCatalogItHasNoSongLeftIn(): void
    {
        $old   = self::insert('artist', ['name' => 'Old']);
        $new   = self::insert('artist', ['name' => 'New']);
        $album = $this->album('Shared', $new);
        $disk  = self::insert('album_disk', ['album_id' => $album, 'disk' => 1, 'catalog' => 1]);
        $moved = $this->song($old, $album, $disk);
        foreach (['artist', 'song_artist'] as $type) {
            self::insert('catalog_map', ['catalog_id' => 1, 'object_type' => $type, 'object_id' => $old]);
        }

        new Song($moved)->update(['artist' => $new]);

        self::assertSame(0, (int) self::$pdo->query('SELECT COUNT(*) FROM `catalog_map` WHERE `object_id` = ' . $old . " AND `object_type` IN ('artist', 'song_artist', 'album_artist')")->fetchColumn());
    }

    /**
     * What users hung on songs and albums: ratings, favorites, tags, shares and playlist entries
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function attachments(): array
    {
        $rows = [];
        foreach (['rating', 'user_flag', 'tag_map', 'share', 'playlist_data'] as $table) {
            $rows[$table] = self::$pdo->query("SELECT `object_type`, `object_id` FROM `$table` ORDER BY `id`")->fetchAll(PDO::FETCH_ASSOC);
        }

        return $rows;
    }

    /**
     * The maps, disks and plays row by row
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function rowsAsStored(): array
    {
        $rows = [];
        foreach (['artist_map', 'album_map', 'album_disk', 'catalog_map', 'object_count'] as $table) {
            $rows[$table] = self::$pdo->query("SELECT * FROM `$table` ORDER BY 1, 2, 3")->fetchAll(PDO::FETCH_ASSOC);
        }

        return $rows;
    }
}
