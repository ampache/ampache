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

namespace Ampache\Gui\Playlist;

use Ampache\MockeryTestCase;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Playlist\PlaylistLoaderInterface;
use Ampache\Module\Util\AjaxUriRetrieverInterface;
use Ampache\Repository\CollectionRepositoryInterface;
use Ampache\Repository\Model\Playlist;
use Generator;
use Mockery\MockInterface;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;

class NewPlaylistDialogAdapterTest extends MockeryTestCase
{
    private MockInterface|AjaxUriRetrieverInterface|null $ajaxUriRetriever;
    private MockInterface|CollectionRepositoryInterface|null $collectionRepository;
    private MockInterface|GuiGatekeeperInterface|null $gatekeeper;
    private string $objectIds  = '666';
    private string $objectType = 'some-object-type';
    private MockInterface|PlaylistLoaderInterface|null $playlistLoader;
    private ?NewPlaylistDialogAdapter $subject;

    public static function playlistTypeDataProvider(): Generator
    {
        yield 'folder' => ['folder', true];
        yield 'song' => ['song', true];
        yield 'genre named after its table' => ['tag', true];
        // a collection cannot hold another collection, so the playlist half is the only destination it has
        yield 'collection' => ['collection', true];
        yield 'unknown type' => ['some-object-type', false];
    }

    public function testAjaxUriReturnsUri(): void
    {
        $uri = 'some-uri';

        $this->ajaxUriRetriever->shouldReceive('getAjaxUri')
            ->withNoArgs()
            ->once()
            ->andReturn($uri);

        $this->assertSame(
            $uri,
            $this->subject->getAjaxUri()
        );
    }

    public function testGetNewPlaylistTitleReturnsValue(): void
    {
        $this->assertSame(
            'Playlist Name',
            $this->subject->getNewPlaylistTitle()
        );
    }

    public function testGetObjectIdsReturnsValue(): void
    {
        $this->assertSame(
            $this->objectIds,
            $this->subject->getObjectIds()
        );
    }

    public function testGetObjectTypeReturnsValue(): void
    {
        $this->assertSame(
            $this->objectType,
            $this->subject->getObjectType()
        );
    }

    /**
     * A folder contributes the media below it and a genre contributes its songs, so the playlist half of the
     * dialog is offered for both; a type that expands to nothing is refused.
     */
    #[DataProvider('playlistTypeDataProvider')]
    public function testGetPlaylistsEnabledFollowsTheRequestedType(string $objectType, bool $expected): void
    {
        $subject = new NewPlaylistDialogAdapter(
            $this->playlistLoader,
            $this->ajaxUriRetriever,
            $this->collectionRepository,
            $this->gatekeeper,
            $objectType,
            $this->objectIds
        );

        $this->assertSame($expected, $subject->getPlaylistsEnabled());
    }

    public function testGetPlaylistsReturnsList(): void
    {
        $playlist = $this->mock(Playlist::class);

        $userId = 666;

        $this->gatekeeper->shouldReceive('getUserId')
            ->withNoArgs()
            ->once()
            ->andReturn($userId);

        $this->gatekeeper->shouldReceive('mayAccess')
            ->once()
            ->andReturn(true);

        $this->playlistLoader->shouldReceive('loadByUserId')
            ->with($userId, true)
            ->once()
            ->andReturn([$playlist]);

        $this->assertSame(
            [$playlist],
            $this->subject->getPlaylists()
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $this->playlistLoader       = $this->mock(PlaylistLoaderInterface::class);
        $this->ajaxUriRetriever     = $this->mock(AjaxUriRetrieverInterface::class);
        $this->gatekeeper           = $this->mock(GuiGatekeeperInterface::class);
        $this->collectionRepository = $this->mock(CollectionRepositoryInterface::class);

        $this->subject = new NewPlaylistDialogAdapter(
            $this->playlistLoader,
            $this->ajaxUriRetriever,
            $this->collectionRepository,
            $this->gatekeeper,
            $this->objectType,
            $this->objectIds
        );
    }
}
