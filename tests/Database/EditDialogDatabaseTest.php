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

use Ampache\Gui\Edit\EditFormContext;
use Ampache\Gui\Edit\EditFormRendererInterface;
use Ampache\Gui\Edit\Renderer\AlbumEditFormRenderer;
use Ampache\Gui\Edit\Renderer\ArtistEditFormRenderer;
use Ampache\Gui\Edit\Renderer\SongEditFormRenderer;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\Metadata\MetadataManagerInterface;
use Ampache\Module\Util\ZipHandlerInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\library_item;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What the song, album and artist dialogs put in front of each role: an uploader picks among their own artists and
 * albums and is shown, not offered, the owner, the album artist and the MusicBrainz ids.
 */
class EditDialogDatabaseTest extends SongLibraryDatabaseTestCase
{
    private const int OTHER    = 3;
    private const int UPLOADER = 2;

    /** @var array<string, int> */
    private array $ids = [];

    private mixed $previousUser;

    /**
     * @return iterable<string, array{AccessLevelEnum, bool, bool, bool}>
     */
    public static function provideRoles(): iterable
    {
        // role, every artist and album listed, owner menu on a song, state menu
        yield 'the uploader' => [AccessLevelEnum::USER, false, false, false];
        yield 'a content manager' => [AccessLevelEnum::CONTENT_MANAGER, true, false, false];
        yield 'a manager' => [AccessLevelEnum::MANAGER, true, true, true];
    }

    #[DataProvider('provideRoles')]
    public function testTheAlbumDialogOffersTheAlbumArtistToManagersOnly(AccessLevelEnum $role, bool $manages, bool $ownerMenu, bool $stateMenu): void
    {
        $this->signIn($role);

        $html = $this->render(new AlbumEditFormRenderer(), 'album_row', new Album($this->ids['myAlbum']));

        if ($manages) {
            self::assertSame(
                ['-2', (string) $this->ids['mine'], (string) $this->ids['shared'], (string) $this->ids['theirs'], '-1'],
                $this->options($html, 'album_artist')
            );
        } else {
            self::assertSame([], $this->options($html, 'album_artist'));
            self::assertStringContainsString('<input type="hidden" name="album_artist" value="' . $this->ids['mine'] . '" />Mine', $html);
        }
        self::assertSame($stateMenu, $this->options($html, 'enabled') !== []);
        self::assertStringContainsString('<input type="hidden" name="type" value="album_row" />', $html);
        // the save keeps an uploader's mbids, so they are shown and not offered
        self::assertSame($manages, str_contains($html, '<input type="text" name="mbid"'));
        self::assertSame($manages, str_contains($html, '<input type="text" name="mbid_group"'));
    }

    #[DataProvider('provideRoles')]
    public function testTheArtistDialogOffersTheOwnerToManagersOnly(AccessLevelEnum $role, bool $manages, bool $ownerMenu, bool $stateMenu): void
    {
        $this->signIn($role);

        $html = $this->render(new ArtistEditFormRenderer(), 'artist_row', new Artist($this->ids['mine']));

        if ($manages) {
            self::assertSame(['0', (string) self::UPLOADER, (string) self::OTHER], $this->options($html, 'user'));
        } else {
            self::assertSame([], $this->options($html, 'user'));
            self::assertStringContainsString('<input type="hidden" name="user" value="' . self::UPLOADER . '" />', $html);
        }
        self::assertSame($stateMenu, $this->options($html, 'enabled') !== []);
        self::assertSame($manages, str_contains($html, '<input type="text" name="mbid"'));
    }

    #[DataProvider('provideRoles')]
    public function testTheSongDialogListsOnlyTheirOwnArtistsAndAlbumsToAnUploader(AccessLevelEnum $role, bool $manages, bool $ownerMenu, bool $stateMenu): void
    {
        $this->signIn($role);

        $html = $this->render(new SongEditFormRenderer(), 'song_row', new Song($this->ids['song']));

        // an uploader gets a blank first choice, which stands for the artist or album the song has and they do not own
        $expectedArtists = ($manages)
            ? [(string) $this->ids['mine'], (string) $this->ids['shared'], (string) $this->ids['theirs'], '-1']
            : ['-2', (string) $this->ids['mine'], '-1'];
        $expectedAlbums = ($manages)
            ? [(string) $this->ids['looseAlbum'], (string) $this->ids['myAlbum'], (string) $this->ids['theirAlbum'], '-1']
            : ['-2', (string) $this->ids['myAlbum'], '-1'];

        self::assertSame($expectedArtists, $this->options($html, 'artist'));
        self::assertSame($expectedAlbums, $this->options($html, 'album'));
        self::assertSame(($ownerMenu) ? ['0', (string) self::UPLOADER, (string) self::OTHER] : [], $this->options($html, 'user_upload'));
        self::assertSame($stateMenu, $this->options($html, 'enabled') !== []);
        self::assertSame($manages, str_contains($html, '<input type="text" name="mbid"'));
        self::assertSame(!$manages, str_contains($html, '<input type="hidden" name="mbid"'));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousUser = $GLOBALS['user'] ?? null;

        $mine       = self::insert('artist', ['name' => 'Mine', 'user' => self::UPLOADER]);
        $theirs     = self::insert('artist', ['name' => 'Theirs', 'user' => self::OTHER]);
        $shared     = self::insert('artist', ['name' => 'Shared']);
        $looseAlbum = $this->album('Loose', $shared);

        $this->ids = [
            'mine' => $mine,
            'theirs' => $theirs,
            'shared' => $shared,
            'myAlbum' => $this->album('My Album', $mine),
            'theirAlbum' => $this->album('Their Album', $theirs),
            'looseAlbum' => $looseAlbum,
            'song' => $this->song($shared, $looseAlbum, self::insert('album_disk', ['album_id' => $looseAlbum, 'disk' => 1, 'catalog' => 1]), self::UPLOADER),
        ];
    }

    protected function tearDown(): void
    {
        $GLOBALS['user'] = $this->previousUser;

        parent::tearDown();
    }

    /**
     * The values a menu of the dialog offers, in the order shown; empty when the dialog has no such menu
     *
     * @return list<string>
     */
    private function options(string $html, string $name): array
    {
        if (preg_match('/<select name="' . $name . '"[^>]*>(.*?)<\/select>/s', $html, $select) !== 1) {
            return [];
        }
        preg_match_all('/<option value="(-?\d+)"/', $select[1], $options);

        return $options[1];
    }

    private function render(EditFormRendererInterface $renderer, string $type, library_item $item): string
    {
        return $renderer->renderForm(new EditFormContext(
            $type,
            $item,
            [self::UPLOADER => 'alice', self::OTHER => 'bob', -1 => 'System'],
            $this->createStub(MetadataManagerInterface::class),
            $this->createStub(ZipHandlerInterface::class)
        ));
    }

    private function signIn(AccessLevelEnum $role): void
    {
        $user     = $this->createStub(User::class);
        $user->id = self::UPLOADER;
        $user->method('getId')->willReturn(self::UPLOADER);
        $GLOBALS['user'] = $user;

        $privilegeChecker = $this->createStub(PrivilegeCheckerInterface::class);
        $privilegeChecker->method('check')->willReturnCallback(
            static fn(AccessTypeEnum $type, AccessLevelEnum $level): bool => $role->value >= $level->value
        );
        $this->provide(PrivilegeCheckerInterface::class, $privilegeChecker);
    }
}
