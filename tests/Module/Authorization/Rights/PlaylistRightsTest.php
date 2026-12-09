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

namespace Ampache\Module\Authorization\Rights;

use Ampache\Gui\Browse\ListRenderer\AlbumListRenderer;
use Ampache\Gui\Browse\ListRenderer\ArtistListRenderer;
use Ampache\Gui\Browse\ListRenderer\GenreListRenderer;
use Ampache\Gui\Browse\ListRenderer\LabelListRenderer;
use Ampache\Gui\Browse\ListRenderer\PlaylistFolderListRenderer;
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Jellyfin\JellyfinUserPolicy;
use Ampache\Module\Api\Method\Api8\PlaylistAdd8Method;
use Ampache\Module\Api\Method\Api8\PlaylistFolderCreate8Method;
use Ampache\Module\Api\Method\PlaylistDeleteMethod;
use Ampache\Module\Api\Method\PlaylistEditMethod;
use Ampache\Module\Api\Method\PlaylistMethod;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Application\Browse\PlaylistFolderAction;
use Ampache\Module\Application\Index\ShowAction as IndexShowAction;
use Ampache\Module\Application\Mashup\ShowAction as MashupShowAction;
use Ampache\Module\Application\Playlist\AddSongAction;
use Ampache\Module\Application\Playlist\CreateAction;
use Ampache\Module\Application\Playlist\DeletePlaylistAction;
use Ampache\Module\Application\Playlist\ImportPlaylistAction;
use Ampache\Module\Application\Search\SaveAsPlaylistAction;
use Ampache\Module\Application\WebPlayer\ShowEmbeddedAction;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\Song;
use Nyholm\Psr7\Factory\Psr17Factory;
use Override;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The playlist rows of the rights matrix against the guards that decide them
 */
class PlaylistRightsTest extends AbstractRightsProbeTestCase
{
    #[Override]
    protected static function category(): RightCategoryEnum
    {
        return RightCategoryEnum::PLAYLIST;
    }

    #[Override]
    protected static function interfaceUnprobed(): array
    {
        return [
            AlbumListRenderer::class . '::renderRow' => self::RENDERS_A_ROW,
            ArtistListRenderer::class . '::renderRow' => self::RENDERS_A_ROW,
            GenreListRenderer::class . '::renderRow' => self::RENDERS_A_ROW,
            LabelListRenderer::class . '::renderRow' => self::RENDERS_A_ROW,
            IndexShowAction::class . '::run' => 'renders the whole home page, whose lists take the flag',
            MashupShowAction::class . '::run' => 'renders the whole mashup page, whose lists take the flag',
            ShowEmbeddedAction::class . '::run' => 'renders the whole web player',
            PlaylistFolderListRenderer::class . '::mayCreate' => 'reads the folder of the list it renders, which only renderList() hands it',
        ];
    }

    #[Override]
    protected static function unprobed(): array
    {
        return [
            'playlist.create@api',
            'playlist.create@subsonic',
            'playlist.create@jellyfin',
            'playlist.rename@subsonic',
            'playlist.rename@jellyfin',
            'playlist.add@subsonic',
            'playlist.add@jellyfin',
            'playlist.delete@subsonic',
            'playlist.delete@jellyfin',
            'playlist.folder_public@web',
            'playlist.open@web',
            'playlist.open@subsonic',
            'playlist.open@jellyfin',
        ];
    }

    #[Override]
    protected function interfaceProbes(): array
    {
        return [
            JellyfinUserPolicy::class . '::build' => fn(): bool => $this->jellyfinPolicySays('EnableContentDeletion'),
        ];
    }

    #[Override]
    protected function probes(): array
    {
        return [
            'playlist.create@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->reachesTheFormToken(
                    fn(RequestParserInterface $requestParser): ?ResponseInterface => new CreateAction($this->config, $requestParser, $this->createStub(UiInterface::class))
                        ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
                ),
                fn(): bool => $this->reachesTheHeader(
                    fn(UiInterface $ui): ?ResponseInterface => new SaveAsPlaylistAction(
                        $this->createStub(RequestParserInterface::class),
                        $ui,
                        $this->config,
                        $this->createStub(ModelFactoryInterface::class),
                        $this->createStub(BrowseFactoryInterface::class)
                    )->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
                ),
                fn(): bool => $this->reachesTheFormToken(
                    fn(RequestParserInterface $requestParser): ?ResponseInterface => new ImportPlaylistAction($this->createStub(UiInterface::class), $this->config, $requestParser)
                        ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
                )
            ),
            'playlist.rename@web' => $this->renameOnTheWeb(...),
            'playlist.rename@api' => fn(): bool => $this->callApi(new PlaylistEditMethod($this->createModelFactory(), $this->privilegeChecker), ['filter' => '1', 'name' => 'renamed']),
            'playlist.add@web' => fn(): bool => $this->isLetThrough(
                fn(): ?ResponseInterface => new AddSongAction($this->createStub(RequestParserInterface::class), $this->createStub(UiInterface::class), $this->createModelFactory())
                    ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
            ),
            'playlist.add@api' => $this->addThroughApi(...),
            'playlist.delete@web' => $this->deleteOnTheWeb(...),
            'playlist.delete@api' => fn(): bool => $this->callApi(new PlaylistDeleteMethod($this->createModelFactory()), ['filter' => '1']),
            'playlist.open@api' => $this->openThroughApi(...),
            'playlist.folder@web' => fn(): bool => $this->opensThePage(PlaylistFolderAction::class),
            'playlist.folder@api' => fn(): bool => $this->createFolderThroughApi('private'),
            'playlist.folder_public@api' => fn(): bool => $this->createFolderThroughApi('public'),
        ];
    }

    /**
     * A song is only added to the playlist past the check
     */
    private function addThroughApi(): bool
    {
        $added    = false;
        $playlist = $this->createPlaylist();
        $playlist->method('add_songs')->willReturnCallback(static function () use (&$added): bool {
            $added = true;

            return true;
        });

        $song = $this->createStub(Song::class);
        $song->method('isNew')->willReturn(false);
        $song->method('getId')->willReturn(1);

        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method('createPlaylist')->willReturn($playlist);
        $modelFactory->method('createSong')->willReturn($song);

        return $this->callApi(new PlaylistAdd8Method($modelFactory), ['filter' => '1', 'id' => '1', 'type' => 'song']) && $added;
    }

    /**
     * Whether a folder of that type got past the check; a public one asked for too low is answered access denied
     */
    private function createFolderThroughApi(string $type): bool
    {
        $refused = false;
        $output  = $this->createStub(ApiOutputInterface::class);
        $output->method('error')->willReturnCallback(static function (int $version, int $code) use (&$refused): string {
            $refused = $refused || $code === ErrorCodeEnum::ACCESS_DENIED;

            return '';
        });

        return $this->callApi($this->build(PlaylistFolderCreate8Method::class), ['name' => 'folder', 'type' => $type], $output) && !$refused;
    }

    /**
     * A factory handing out a private playlist of the item owner of the current role, that nobody collaborates on
     */
    private function createModelFactory(): ModelFactoryInterface
    {
        $playlist = $this->createPlaylist();
        $playlist->method('add_medias')->willReturn(true);
        $playlist->method('delete')->willReturn(true);
        $playlist->method('update')->willReturn(1);

        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method('createPlaylist')->willReturn($playlist);

        return $modelFactory;
    }

    /**
     * A private playlist of the item owner of the current role, that nobody collaborates on, whose writes are stubbed
     */
    private function createPlaylist(): Playlist&MockObject
    {
        $playlist       = $this->createPartialMock(Playlist::class, ['add_medias', 'add_songs', 'delete', 'update']);
        $playlist->id   = 1;
        $playlist->user = $this->ownerId();
        $playlist->type = 'private';

        return $playlist;
    }

    private function deleteOnTheWeb(): bool
    {
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['playlist_id' => '1']);

        return $this->fromThisServer(fn(): bool => $this->isLetThrough(
            fn(): ?ResponseInterface => new DeletePlaylistAction($this->createModelFactory(), new Psr17Factory(), $this->config)->run($request, $this->gatekeeper())
        ));
    }

    /**
     * A refused account gets an error answer instead of the playlist
     */
    private function openThroughApi(): bool
    {
        $refused = false;
        $output  = $this->createStub(ApiOutputInterface::class);
        $output->method('error')->willReturnCallback(static function () use (&$refused): string {
            $refused = true;

            return '';
        });

        return $this->callApi(new PlaylistMethod($this->createModelFactory()), ['filter' => '1', 'auth' => ''], $output) && !$refused;
    }

    /**
     * Saves a new name the way the edit dialog does; the name only changes past the check
     */
    private function renameOnTheWeb(): bool
    {
        $playlist       = new Playlist();
        $playlist->id   = 1;
        $playlist->user = $this->ownerId();
        $playlist->type = 'private';
        $playlist->update(['name' => 'renamed']);

        return $playlist->name === 'renamed';
    }
}
