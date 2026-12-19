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
 */

namespace Ampache\Repository\Model;

use Ampache\Config\AmpConfig;
use Ampache\Repository\AlbumRepositoryInterface;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

class CollectionTest extends TestCase
{
    private mixed $previousDic = null;

    public static function validTypeDataProvider(): Generator
    {
        yield 'folder' => ['folder', true];
        yield 'genre in the spelling a collection stores' => ['genre', true];
        // `tag` is the table name; anything arriving from a template has to be denormalized before it is checked
        yield 'genre named after its table' => ['tag', false];
        yield 'smartlist' => ['smartlist', true];
        // `search` is the table name, so a template has to denormalize it to `smartlist` first
        yield 'search' => ['search', false];
        yield 'collection' => ['collection', false];
    }

    /**
     * A pinned collection takes only its own type, whatever the caller sends
     */
    public function testAcceptsTypeRefusesAnythingButThePinnedType(): void
    {
        $subject = new Collection();

        $subject->object_type = 'folder';

        self::assertTrue($subject->acceptsType('folder'));
        self::assertFalse($subject->acceptsType('song'));
    }

    public function testAcceptsTypeTakesAnythingValidWhenMixed(): void
    {
        $subject = new Collection();

        self::assertTrue($subject->acceptsType('folder'));
        self::assertTrue($subject->acceptsType('song'));
        self::assertTrue($subject->acceptsType('smartlist'));
        self::assertFalse($subject->acceptsType('search'));
    }

    public function testAPlaylistPinnedCollectionTakesSmartlistsButASmartlistOneRefusesPlaylists(): void
    {
        $subject = new Collection();

        $subject->object_type = 'playlist';
        self::assertTrue($subject->acceptsType('smartlist'));
        self::assertTrue($subject->acceptsType('playlist'));
        self::assertFalse($subject->acceptsType('song'));

        $subject->object_type = 'smartlist';
        self::assertTrue($subject->acceptsType('smartlist'));
        self::assertFalse($subject->acceptsType('playlist'));
    }

    public function testExpandContentsGivesAFolderItsChildFoldersAndDirectMedia(): void
    {
        $folder = $this->createMock(Folder::class);
        $folder->method('isNew')->willReturn(false);
        $folder->method('get_objects')->willReturn([
            ['object_type' => LibraryItemEnum::FOLDER, 'object_id' => 8],
            ['object_type' => LibraryItemEnum::SONG, 'object_id' => 21],
        ]);
        $folder->expects(self::never())->method('get_medias');

        $loader = $this->createMock(LibraryItemLoaderInterface::class);
        $loader->method('load')->willReturn($folder);
        $dic = $this->createMock(ContainerInterface::class);
        $dic->method('get')->willReturn($loader);
        $this->previousDic = $GLOBALS['dic'] ?? null;
        $GLOBALS['dic']    = $dic;

        self::assertSame(
            [['object_id' => 8, 'object_type' => 'folder'], ['object_id' => 21, 'object_type' => 'song']],
            (new Collection())->expandContents('folder', 4, $this->createMock(User::class))
        );
    }

    public function testExpandContentsGivesAnArtistItsAlbumsAndALabelItsArtists(): void
    {
        $artist = $this->createMock(Artist::class);
        $artist->method('isNew')->willReturn(false);
        $label = $this->createMock(Label::class);
        $label->method('isNew')->willReturn(false);
        $label->method('get_artists')->willReturn([4, 5]);

        $loader = $this->createMock(LibraryItemLoaderInterface::class);
        $loader->method('load')->willReturnCallback(
            static fn(LibraryItemEnum $type, int $id): ?library_item => ($type === LibraryItemEnum::LABEL) ? $label : $artist
        );
        $albums = $this->createMock(AlbumRepositoryInterface::class);
        $albums->method('getByArtist')->with(7)->willReturn([11, 12]);
        $dic = $this->createMock(ContainerInterface::class);
        $dic->method('get')->willReturnCallback(
            static fn(string $id): object => ($id === AlbumRepositoryInterface::class) ? $albums : $loader
        );
        $this->previousDic = $GLOBALS['dic'] ?? null;
        $GLOBALS['dic']    = $dic;

        $subject = new Collection();
        $user    = $this->createMock(User::class);

        $previous = AmpConfig::get('album_group');
        AmpConfig::set('album_group', 0, true);
        self::assertSame(
            [['object_id' => 11, 'object_type' => 'album_disk'], ['object_id' => 12, 'object_type' => 'album_disk']],
            $subject->expandContents('artist', 7, $user)
        );
        AmpConfig::set('album_group', 1, true);
        self::assertSame(
            [['object_id' => 11, 'object_type' => 'album'], ['object_id' => 12, 'object_type' => 'album']],
            $subject->expandContents('artist', 7, $user)
        );
        AmpConfig::set('album_group', $previous, true);
        self::assertSame(
            [['object_id' => 4, 'object_type' => 'artist'], ['object_id' => 5, 'object_type' => 'artist']],
            $subject->expandContents('label', 3, $user)
        );
    }

    public function testExpandContentsGivesNothingForAPrivateListOrAPlainObject(): void
    {
        $hidden = $this->createMock(Playlist::class);
        $hidden->method('isNew')->willReturn(false);
        $hidden->method('isVisible')->willReturn(false);
        $hidden->expects(self::never())->method('get_medias');

        $subject = $this->collectionHolding([1 => $hidden]);
        $user    = $this->createMock(User::class);

        self::assertSame([], $subject->expandContents('playlist', 1, $user));
        self::assertSame([], $subject->expandContents('song', 1, $user));
    }

    public function testExpandContentsGivesTheMediaOfAVisibleContainer(): void
    {
        $shared = $this->createMock(Playlist::class);
        $shared->method('isNew')->willReturn(false);
        $shared->method('isVisible')->willReturn(true);
        $shared->method('get_medias')->willReturn([
            ['object_type' => LibraryItemEnum::SONG, 'object_id' => 5, 'track' => 1, 'track_id' => 9],
        ]);

        $members = $this->collectionHolding([2 => $shared])->expandContents('playlist', 2, $this->createMock(User::class));

        self::assertSame([['object_id' => 5, 'object_type' => 'song']], $members);
    }

    // anyone can add a playlist id to their own collection, so a private member must not expand through it
    public function testGetMediasSkipsAPrivateMemberTheOwnerCannotSee(): void
    {
        $hidden = $this->createMock(Playlist::class);
        $hidden->method('isPrivate')->willReturn(true);
        $hidden->method('isVisible')->willReturn(false);
        $hidden->expects(self::never())->method('get_medias');

        $shared = $this->createMock(Playlist::class);
        $shared->method('isPrivate')->willReturn(true);
        $shared->method('isVisible')->willReturn(true);
        $shared->method('get_medias')->willReturn([
            ['object_type' => LibraryItemEnum::SONG, 'object_id' => 5, 'track' => 1, 'track_id' => 9],
        ]);

        $medias = $this->collectionHolding([1 => $hidden, 2 => $shared])->get_medias();

        self::assertSame([5], array_column($medias, 'object_id'));
    }

    #[DataProvider('validTypeDataProvider')]
    public function testIsValidTypeAnswersForTheType(string $objectType, bool $expected): void
    {
        self::assertSame($expected, Collection::isValidType($objectType));
    }

    public function testSmartlistSpellingsRoundTripThroughTheTableName(): void
    {
        self::assertSame('search', Collection::normalizeType('smartlist'));
        self::assertSame('smartlist', Collection::denormalizeType('search'));
        self::assertSame('genre', Collection::denormalizeType('tag'));
    }

    protected function tearDown(): void
    {
        $GLOBALS['dic'] = $this->previousDic;
    }

    /**
     * @param array<int, Playlist> $playlists
     */
    private function collectionHolding(array $playlists): Collection
    {
        $loader = $this->createMock(LibraryItemLoaderInterface::class);
        $loader->method('load')->willReturnCallback(
            static fn(LibraryItemEnum $type, int $id): ?Playlist => $playlists[$id] ?? null
        );
        $dic = $this->createMock(ContainerInterface::class);
        $dic->method('get')->willReturn($loader);
        $this->previousDic = $GLOBALS['dic'] ?? null;
        $GLOBALS['dic']    = $dic;

        $collection = $this->createPartialMock(Collection::class, ['get_items']);
        $collection->method('get_items')->willReturn(array_map(
            static fn(int $id): array => ['object_type' => LibraryItemEnum::PLAYLIST, 'object_id' => $id, 'track' => $id, 'track_id' => $id],
            array_keys($playlists)
        ));

        return $collection;
    }
}
