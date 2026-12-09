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
use Ampache\Module\Song\Tag\SongTagWriterInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Each field of the song dialog as the model saves it, and the rights the model checks again on its own for
 * whatever reaches it.
 */
class SongEditDatabaseTest extends SongLibraryDatabaseTestCase
{
    private const int OWNER    = 2;
    private const int STRANGER = 3;

    private int $album;
    private int $artist;
    private mixed $previousUser;
    private int $song;
    private int $tagWrites = 0;

    /**
     * @return iterable<string, array{string, string, mixed, bool, bool}>
     */
    public static function provideFields(): iterable
    {
        // key, posted value, stored value, saved for the owner, rewrites the file tags
        yield 'title' => ['title', 'New Title', 'New Title', true, true];
        yield 'track' => ['track', '7', 7, true, true];
        yield 'year' => ['year', '1999', 1999, true, true];
        yield 'composer' => ['composer', 'Someone', 'Someone', true, true];
        yield 'comment' => ['comment', 'A note', 'A note', true, true];
        yield 'label' => ['label', 'Some Label', 'Some Label', true, true];
        yield 'license' => ['license', '4', 4, true, true];
        yield 'mbid' => ['mbid', '99999999-8888-7777-6666-555555555555', '99999999-8888-7777-6666-555555555555', false, true];
        yield 'owner' => ['user_upload', '9', 9, true, false];
        yield 'state' => ['enabled', '0', 0, false, false];
        yield 'lyrics' => ['lyrics', "one\r\ntwo", "one\ntwo", true, false];
    }

    public function testABlankTitleKeepsTheTitle(): void
    {
        $this->signIn(AccessLevelEnum::ADMIN, 1);

        $this->save(['title' => '  ']);

        self::assertSame('Old Title', $this->stored('title'));
    }

    public function testAContentManagerDoesNotChangeTheStateAManagerDoes(): void
    {
        $this->signIn(AccessLevelEnum::CONTENT_MANAGER, 1);
        $this->save(['enabled' => '0']);
        self::assertSame(1, $this->stored('enabled'));

        $this->signIn(AccessLevelEnum::MANAGER, 1);
        $this->save(['enabled' => '0']);
        self::assertSame(0, $this->stored('enabled'));
    }

    #[DataProvider('provideFields')]
    public function testAManagerSavesEachField(string $key, string $posted, mixed $expected, bool $ownerMay, bool $rewritesTags): void
    {
        $this->signIn(AccessLevelEnum::MANAGER, 1);

        $this->save([$key => $posted]);

        self::assertSame($expected, $this->stored($key));
        self::assertSame(($rewritesTags) ? 1 : 0, $this->tagWrites);
    }

    public function testAMenuChoiceThatIsNoArtistOrAlbumMovesNothing(): void
    {
        $this->signIn(AccessLevelEnum::MANAGER, 1);
        $before = [$this->row(), $this->maps()];

        $this->save(['artist' => '-1', 'album' => '-1']);
        $this->save(['artist' => '-2', 'album' => '-2']);
        $this->save(['artist' => '0', 'album' => '0']);

        self::assertSame($before, [$this->row(), $this->maps()]);
    }

    public function testAnArtistNameMovesTheSongToTheArtistOfThatNameOrCreatesIt(): void
    {
        $this->signIn(AccessLevelEnum::MANAGER, 1);
        $other = self::insert('artist', ['name' => 'Already There']);

        $this->save(['artist_name' => 'Already There']);
        self::assertSame([$other], $this->songArtists($this->song));

        $this->save(['artist_name' => 'Never Seen']);
        self::assertSame([(int) $this->value("SELECT `id` FROM `artist` WHERE `name` = 'Never Seen'")], $this->songArtists($this->song));
        self::assertSame(1, (int) $this->value("SELECT COUNT(*) FROM `artist` WHERE `name` = 'Already There'"));
    }

    public function testANewAlbumNameCreatesTheAlbumInTheCatalogOfTheSong(): void
    {
        $this->signIn(AccessLevelEnum::MANAGER, 1);

        $this->save(['album_name' => 'Brand New Album']);

        $album = $this->albumAndDisk($this->song)[0];
        self::assertNotSame($this->album, $album);
        self::assertSame(
            ['name' => 'Brand New Album', 'catalog' => 1],
            self::$pdo->query('SELECT `name`, `catalog` FROM `album` WHERE `id` = ' . $album)->fetch(PDO::FETCH_ASSOC)
        );
        self::assertSame($album, $this->diskAlbum($this->albumAndDisk($this->song)[1]));
    }

    public function testASaveThatChangesNothingDoesNotRewriteTheFileTags(): void
    {
        $this->signIn(AccessLevelEnum::MANAGER, 1);

        $this->save(['title' => 'Old Title', 'track' => '1', 'year' => '2001', 'artist' => (string) $this->artist, 'album' => (string) $this->album, 'enabled' => '1']);

        self::assertSame(0, $this->tagWrites);
    }

    public function testAStrangerChangesNothingWhateverReachesTheModel(): void
    {
        $this->signIn(AccessLevelEnum::USER, self::STRANGER);
        $other      = self::insert('artist', ['name' => 'Elsewhere']);
        $otherAlbum = $this->album('Elsewhere', $other);
        $before     = [$this->row(), $this->maps()];

        $this->save([
            'title' => 'Taken',
            'track' => '9',
            'year' => '1980',
            'composer' => 'Taken',
            'comment' => 'Taken',
            'label' => 'Taken',
            'license' => '9',
            'mbid' => '99999999-8888-7777-6666-555555555555',
            'user_upload' => (string) self::STRANGER,
            'enabled' => '0',
            'lyrics' => 'Taken',
            'artist' => (string) $other,
            'album' => (string) $otherAlbum,
        ]);

        self::assertSame($before, [$this->row(), $this->maps()]);
    }

    #[DataProvider('provideFields')]
    public function testTheOwnerSavesTheirOwnFieldsButNotTheMbidOrTheState(string $key, string $posted, mixed $expected, bool $ownerMay): void
    {
        $this->signIn(AccessLevelEnum::USER, self::OWNER);
        $before = $this->stored($key);

        $this->save([$key => $posted]);

        self::assertSame(($ownerMay) ? $expected : $before, $this->stored($key));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousUser = $GLOBALS['user'] ?? null;

        $tagWriter = $this->createStub(SongTagWriterInterface::class);
        $tagWriter->method('write')->willReturnCallback(function (): void {
            $this->tagWrites++;
        });
        $this->provide(SongTagWriterInterface::class, $tagWriter);

        $this->artist = self::insert('artist', ['name' => 'Band']);
        $this->album  = $this->album('Record', $this->artist);
        $this->song   = $this->song($this->artist, $this->album, self::insert('album_disk', ['album_id' => $this->album, 'disk' => 1, 'catalog' => 1]), self::OWNER);
        self::$pdo->exec("UPDATE `song` SET `title` = 'Old Title', `track` = 1, `year` = 2001 WHERE `id` = " . $this->song);
        self::$pdo->exec('DELETE FROM `song_data`');
        self::insert('song_data', ['song_id' => $this->song]);
    }

    protected function tearDown(): void
    {
        $GLOBALS['user'] = $this->previousUser;

        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(): array
    {
        return self::$pdo->query(
            'SELECT `title`, `track`, `year`, `composer`, `license`, `mbid`, `user_upload`, `enabled`, `disk`, `artist`, `album`, `album_disk`, `comment`, `label`, `lyrics`'
            . ' FROM `song` JOIN `song_data` ON `song_data`.`song_id` = `song`.`id` WHERE `song`.`id` = ' . $this->song
        )->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * Saves the dialog the way the edit action does, on a song read fresh from the database
     *
     * @param array<string, string> $posted
     */
    private function save(array $posted): void
    {
        Song::clear_cache();
        $song = new Song($this->song);
        $song->fill_ext_info();
        $song->update($posted);
    }

    private function signIn(AccessLevelEnum $role, int $userId): void
    {
        $user     = $this->createStub(User::class);
        $user->id = $userId;
        $user->method('getId')->willReturn($userId);
        $GLOBALS['user'] = $user;

        $privilegeChecker = $this->createStub(PrivilegeCheckerInterface::class);
        $privilegeChecker->method('check')->willReturnCallback(
            static fn(AccessTypeEnum $type, AccessLevelEnum $level): bool => $role->value >= $level->value
        );
        $this->provide(PrivilegeCheckerInterface::class, $privilegeChecker);
    }

    private function stored(string $key): mixed
    {
        return $this->row()[$key];
    }
}
