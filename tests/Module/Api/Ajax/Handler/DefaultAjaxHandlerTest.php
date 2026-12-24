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

namespace Ampache\Module\Api\Ajax\Handler;

use Ampache\Module\Database\Query\Browse;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Playback\Tmp_Playlist;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\Collection;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\playlist_object;
use Ampache\Repository\Model\User;
use Ampache\Repository\SongRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

class DefaultAjaxHandlerTest extends TestCase
{
    private AlbumRepositoryInterface&MockObject $albumRepository;
    private BrowseFactoryInterface&MockObject $browseFactory;
    private LibraryItemLoaderInterface&MockObject $libraryItemLoader;
    private RequestParserInterface&MockObject $requestParser;
    private SongRepositoryInterface&MockObject $songRepository;
    private DefaultAjaxHandler $subject;
    private UiInterface&MockObject $ui;

    // the row swaps its buttons by fragment, so they must come back in the response, not printed before it
    public function testActionButtonsReturnTheirFragment(): void
    {
        $this->requestParser->method('getFromRequest')
            ->willReturnMap([
                ['action', 'action_buttons'],
                ['id', ''],
                ['type', ''],
            ]);

        ob_start();
        $this->subject->handle($this->createStub(User::class));
        $xml = new SimpleXMLElement((string) ob_get_clean());

        self::assertCount(1, $xml->xpath('//content[starts-with(@div, "action_buttons_")]'));
    }

    public function testBasketExpandsAnObjectTypeThatIsOnlyAnAliasOfALoadableType(): void
    {
        $medias = [['object_type' => 'song', 'object_id' => 11]];
        $artist = $this->createMock(Artist::class);
        $artist->method('isShownTo')->willReturn(true);
        $artist->expects(static::once())
            ->method('get_medias')
            ->willReturn($medias);

        $this->requestParser->method('getFromRequest')
            ->willReturnMap([
                ['action', 'basket'],
                ['type', ''],
                ['object_type', 'album_artist'],
                ['id', '42'],
                ['object_id', ''],
            ]);

        $this->libraryItemLoader->expects(static::once())
            ->method('load')
            ->with(LibraryItemEnum::ARTIST, 42)
            ->willReturn($artist);

        $handed = null;
        $queue  = $this->createMock(Tmp_Playlist::class);
        $queue->method('add_medias')
            ->willReturnCallback(static function (array $medias) use (&$handed): void {
                $handed = $medias;
            });

        $user = $this->createMock(User::class);
        $user->method('getPlaylist')
            ->willReturn($queue);

        ob_start();
        $this->subject->handle($user);
        ob_end_clean();

        self::assertSame($medias, $handed);
    }

    public function testBasketExpandsAPrivateListTheViewerCollaboratesOn(): void
    {
        $medias   = [['object_type' => 'song', 'object_id' => 9]];
        $playlist = $this->playlist('private', true);
        $playlist->expects(static::once())
            ->method('get_medias')
            ->willReturn($medias);

        self::assertSame($medias, $this->runBasket($playlist));
    }

    public function testBasketExpandsAPublicList(): void
    {
        $medias   = [['object_type' => 'song', 'object_id' => 7]];
        $playlist = $this->playlist('public', false);
        $playlist->expects(static::once())
            ->method('get_medias')
            ->willReturn($medias);

        self::assertSame($medias, $this->runBasket($playlist));
    }

    // the search results' queue button names a browse; the queue gets whatever that browse unrolls to
    public function testBasketQueuesTheMediasOfABrowse(): void
    {
        $medias = [['object_type' => LibraryItemEnum::SONG, 'object_id' => 3]];
        $browse = $this->createMock(Browse::class);
        $browse->method('get_medias')
            ->willReturn($medias);

        $this->requestParser->method('getFromRequest')
            ->willReturnMap([
                ['action', 'basket'],
                ['type', 'browse_set'],
                ['id', ''],
                ['browse_id', '7'],
            ]);

        $this->browseFactory->expects(static::once())
            ->method('create')
            ->with(7)
            ->willReturn($browse);

        $queue = $this->createMock(Tmp_Playlist::class);
        $queue->expects(static::once())
            ->method('add_medias')
            ->with($medias);

        $user = $this->createMock(User::class);
        $user->method('getPlaylist')
            ->willReturn($queue);

        ob_start();
        $this->subject->handle($user);
        ob_end_clean();
    }

    // a collection is a private list too, so someone else's must not expand into the queue either
    public function testBasketRefusesToExpandAPrivateCollectionTheViewerCannotSee(): void
    {
        $collection = $this->createMock(Collection::class);
        $collection->method('isVisible')
            ->willReturn(false);
        $collection->expects(static::never())
            ->method('get_medias');

        self::assertSame([], $this->runBasket($collection));
    }

    public function testBasketRefusesToExpandAPrivateListTheViewerCannotSee(): void
    {
        $playlist = $this->playlist('private', false);
        // the tell that the guard fired: the members are never even read, let alone queued up anywhere
        $playlist->expects(static::never())
            ->method('get_medias');

        self::assertSame([], $this->runBasket($playlist));
    }

    protected function setUp(): void
    {
        $this->requestParser     = $this->createMock(RequestParserInterface::class);
        $this->albumRepository   = $this->createMock(AlbumRepositoryInterface::class);
        $this->songRepository    = $this->createMock(SongRepositoryInterface::class);
        $this->ui                = $this->createMock(UiInterface::class);
        $this->browseFactory     = $this->createMock(BrowseFactoryInterface::class);
        $this->libraryItemLoader = $this->createMock(LibraryItemLoaderInterface::class);

        $this->subject = new DefaultAjaxHandler(
            $this->requestParser,
            $this->albumRepository,
            $this->songRepository,
            $this->ui,
            $this->browseFactory,
            $this->libraryItemLoader,
        );
    }

    private function playlist(string $type, bool $collaborates): Playlist&MockObject
    {
        $playlist = $this->createMock(Playlist::class);
        $playlist->method('isVisible')
            ->willReturn($type === 'public' || $collaborates);

        return $playlist;
    }

    /**
     * Runs the basket action for one playlist id and returns whatever ended up handed to the queue.
     *
     * @return array<mixed>
     */
    private function runBasket(playlist_object&MockObject $playlist): array
    {
        $this->requestParser->method('getFromRequest')
            ->willReturnMap([
                ['action', 'basket'],
                ['type', ''],
                ['object_type', 'playlist'],
                ['id', '42'],
                ['object_id', ''],
            ]);

        $this->libraryItemLoader->method('load')
            ->willReturn($playlist);

        $handed = null;
        $queue  = $this->createMock(Tmp_Playlist::class);
        $queue->method('add_medias')
            ->willReturnCallback(static function (array $medias) use (&$handed): void {
                $handed = $medias;
            });

        $user = $this->createMock(User::class);
        $user->method('getPlaylist')
            ->willReturn($queue);

        ob_start();
        $this->subject->handle($user);
        ob_end_clean();

        return $handed ?? [];
    }
}
