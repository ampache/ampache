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
use Ampache\Module\Api\Ajax\Handler\BrowseAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\PlaylistAjaxHandler;
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Jellyfin\JellyfinUserPolicy;
use Ampache\Module\Api\Method\Api4\PlaylistEdit4Method;
use Ampache\Module\Api\Method\Api5\PlaylistEdit5Method;
use Ampache\Module\Api\Method\Api8\PlaylistAdd8Method;
use Ampache\Module\Api\Method\Api8\PlaylistFolderCreate8Method;
use Ampache\Module\Api\Method\Api8\PlaylistFolderEdit8Method;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\Method\PlaylistDeleteMethod;
use Ampache\Module\Api\Method\PlaylistEditMethod;
use Ampache\Module\Api\Method\PlaylistMethod;
use Ampache\Module\Api\Method\SmartlistDeleteMethod;
use Ampache\Module\Api\Method\SmartlistMethod;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Application\Browse\PlaylistFolderAction;
use Ampache\Module\Application\Folder\ShowAction as FolderShowAction;
use Ampache\Module\Application\Index\ShowAction as IndexShowAction;
use Ampache\Module\Application\Mashup\ShowAction as MashupShowAction;
use Ampache\Module\Application\Playlist\AddSongAction;
use Ampache\Module\Application\Playlist\CreateAction;
use Ampache\Module\Application\Playlist\DeletePlaylistAction;
use Ampache\Module\Application\Playlist\ImportPlaylistAction;
use Ampache\Module\Application\Playlist\ShowCreateAction as PlaylistShowCreateAction;
use Ampache\Module\Application\PlaylistFolder\CreateAction as PlaylistFolderCreateAction;
use Ampache\Module\Application\PlaylistFolder\EditAction as PlaylistFolderEditAction;
use Ampache\Module\Application\PlaylistFolder\SetSortOrderAction;
use Ampache\Module\Application\PlaylistFolder\ShowCreateAction as PlaylistFolderShowCreateAction;
use Ampache\Module\Application\PlaylistFolder\ShowEditAction as PlaylistFolderShowEditAction;
use Ampache\Module\Application\Radio\ShowAction as RadioShowAction;
use Ampache\Module\Application\Search\SaveAsPlaylistAction;
use Ampache\Module\Application\Search\SaveAsSmartPlaylistAction;
use Ampache\Module\Application\Search\SearchAction;
use Ampache\Module\Application\Search\ShowAction as SearchShowAction;
use Ampache\Module\Application\SmartPlaylist\DeletePlaylistAction as SmartPlaylistDeleteAction;
use Ampache\Module\Application\WebPlayer\ShowEmbeddedAction;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\database_object;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Database\Query\Smartlist;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\Live_Stream;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\PlaylistFolder;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\PlaylistFolderRepositoryInterface;
use Ampache\Repository\PlaylistRepositoryInterface;
use LogicException;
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
    /** Whether the probe got as far as deleting the smartlist */
    private bool $deleted = false;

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
            // the search pages offer to save the results as a playlist
            SearchShowAction::class . '::run' => fn(): bool => $this->offersIt(
                fn(GuiGatekeeperInterface $gatekeeper): ?ResponseInterface => $this->build(SearchShowAction::class)
                    ->run($this->createStub(ServerRequestInterface::class), $gatekeeper)
            ),
            SearchAction::class . '::run' => fn(): bool => $this->offersIt(
                fn(GuiGatekeeperInterface $gatekeeper): ?ResponseInterface => $this->build(SearchAction::class, ['requestParser' => $this->searchFromTheHeaderBar()])
                    ->run($this->createStub(ServerRequestInterface::class), $gatekeeper)
            ),
            FolderShowAction::class . '::run' => $this->folderPageOffers(...),
            RadioShowAction::class . '::run' => $this->stationPageOffers(...),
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
                ),
                fn(): bool => $this->opensThePage(SaveAsSmartPlaylistAction::class),
                fn(): bool => $this->opensThePage(PlaylistShowCreateAction::class),
                $this->createFromAList(...),
            ),
            'playlist.rename@web' => fn(): bool => $this->agreeing(
                $this->renameOnTheWeb(...),
                fn(): bool => $this->createPlaylist()->has_access(),
            ),
            'playlist.rename@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->callApi(new PlaylistEditMethod($this->createModelFactory(), $this->privilegeChecker), ['filter' => '1', 'name' => 'renamed']),
                fn(): bool => $this->callApi(new PlaylistEdit5Method($this->createModelFactory(), $this->privilegeChecker, new Psr17Factory()), ['filter' => '1', 'name' => 'renamed']),
                $this->renameThroughApi4(...),
            ),
            'playlist.add@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->isLetThrough(
                    fn(): ?ResponseInterface => new AddSongAction($this->createStub(RequestParserInterface::class), $this->createStub(UiInterface::class), $this->createModelFactory())
                        ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
                ),
                $this->addFromAList(...),
            ),
            'playlist.add@api' => $this->addThroughApi(...),
            'playlist.delete@web' => fn(): bool => $this->agreeing(
                $this->deleteOnTheWeb(...),
                $this->deleteASmartlistOnTheWeb(...),
                $this->deleteFromTheList(...),
            ),
            'playlist.delete@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->callApi(new PlaylistDeleteMethod($this->createModelFactory()), ['filter' => '1']),
                fn(): bool => $this->callApi(new SmartlistDeleteMethod($this->createSmartlistFactory()), ['filter' => '1']),
            ),
            'playlist.open@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->openThroughApi(new PlaylistMethod($this->createModelFactory())),
                fn(): bool => $this->openThroughApi(new SmartlistMethod($this->createSmartlistFactory())),
            ),
            'playlist.folder@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->opensThePage(PlaylistFolderAction::class),
                fn(): bool => $this->opensThePage(PlaylistFolderShowCreateAction::class),
                fn(): bool => $this->reachesTheFormToken(
                    fn(RequestParserInterface $requestParser): ?ResponseInterface => $this->build(PlaylistFolderCreateAction::class, ['requestParser' => $requestParser])
                        ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
                ),
                $this->showTheFolderEdit(...),
                fn(): bool => $this->reachesTheFormToken(
                    fn(RequestParserInterface $requestParser): ?ResponseInterface => $this->build(PlaylistFolderEditAction::class, ['requestParser' => $requestParser])
                        ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
                ),
                fn(): bool => $this->opensThePage(SetSortOrderAction::class),
            ),
            'playlist.folder@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->createFolderThroughApi('private'),
                fn(): bool => $this->editFolderThroughApi(['name' => 'renamed']),
            ),
            'playlist.folder_public@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->createFolderThroughApi('public'),
                fn(): bool => $this->editFolderThroughApi(['type' => 'public']),
            ),
        ];
    }

    /**
     * Items are only added to a playlist of the item owner of the role from a list past the check
     */
    private function addFromAList(): bool
    {
        if (!$this->viewer instanceof User) {
            return false;
        }

        $added    = false;
        $playlist = $this->createPlaylist();
        $playlist->method('add_medias')->willReturnCallback(static function () use (&$added): bool {
            $added = true;

            return false;
        });

        $album = $this->createStub(Album::class);
        $album->method('get_medias')->willReturn([['object_type' => LibraryItemEnum::SONG, 'object_id' => 1]]);

        $loader = $this->createStub(LibraryItemLoaderInterface::class);
        $loader->method('load')->willReturnCallback(
            static fn(LibraryItemEnum $type): object => match ($type) {
                LibraryItemEnum::PLAYLIST => $playlist,
                default => $album,
            }
        );

        $this->fromAList('append_item', ['playlist_id' => '1', 'item_type' => 'album', 'item_id' => '1'], $loader);

        return $added;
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
     * A new playlist is only stored from a list past the check
     */
    private function createFromAList(): bool
    {
        if (!$this->viewer instanceof User) {
            return false;
        }

        $created    = false;
        $repository = $this->createStub(PlaylistRepositoryInterface::class);
        $repository->method('insert')->willReturnCallback(static function () use (&$created): ?int {
            $created = true;

            return null;
        });
        $this->provide([PlaylistRepositoryInterface::class => $repository]);

        $this->fromAList('append_item', [], $this->createStub(LibraryItemLoaderInterface::class));

        return $created;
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

    /**
     * A factory handing out a private smartlist of the item owner of the current role, whose deletion is stubbed
     */
    private function createSmartlistFactory(): ModelFactoryInterface
    {
        $smartlist       = $this->createPartialMock(Smartlist::class, ['delete']);
        $smartlist->id   = 1;
        $smartlist->user = $this->ownerId();
        $smartlist->type = 'private';
        $smartlist->method('delete')->willReturnCallback(function (): bool {
            $this->deleted = true;

            return true;
        });

        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method('createSmartlist')->willReturn($smartlist);

        return $modelFactory;
    }

    /**
     * A smartlist is only deleted from its page past the check
     */
    private function deleteASmartlistOnTheWeb(): bool
    {
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['playlist_id' => '1']);

        $this->deleted = false;

        return $this->fromThisServer(fn(): bool => $this->isLetThrough(
            fn(): ResponseInterface => new SmartPlaylistDeleteAction(new Psr17Factory(), $this->config, $this->createSmartlistFactory())->run($request, $this->gatekeeper())
        )) && $this->deleted;
    }

    /**
     * A smartlist is only deleted from the row of its list past the check
     */
    private function deleteFromTheList(): bool
    {
        if (!$this->viewer instanceof User) {
            return false;
        }

        if (!defined('AJAX_INCLUDE')) {
            define('AJAX_INCLUDE', 1);
        }

        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('getFromRequest')->willReturn('delete_object');

        $this->deleted = false;
        $request       = $_REQUEST;
        $_REQUEST      = ['type' => 'smartplaylist', 'id' => '1'];
        ob_start();
        try {
            $this->fromThisServer(fn() => $this->build(BrowseAjaxHandler::class, ['requestParser' => $requestParser, 'modelFactory' => $this->createSmartlistFactory()])->handle($this->viewer));
        } finally {
            ob_end_clean();
            $_REQUEST = $request;
        }

        return $this->deleted;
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
     * A folder of the account is only changed through the API past the check
     *
     * @param array<string, string> $input
     */
    private function editFolderThroughApi(array $input): bool
    {
        $folder = $this->ownFolder();

        $updated    = false;
        $repository = $this->createStub(PlaylistFolderRepositoryInterface::class);
        $repository->method('findById')->willReturn($folder);
        $repository->method('isReadableBy')->willReturn(true);
        $repository->method('update')->willReturnCallback(static function () use (&$updated): bool {
            $updated = true;

            return true;
        });

        return $this->callApi(new PlaylistFolderEdit8Method($repository), ['filter' => '1', ...$input]) && $updated;
    }

    /**
     * Whether the page of the home folder offers its songs to queue or to add to a playlist, stopped once it asked
     */
    private function folderPageOffers(): bool
    {
        $this->configure('show_folder', '1');

        // the page asks for a content manager or a user: the first is answered no, so that the second is asked too
        $real       = $this->gatekeeper();
        $answers    = [];
        $gatekeeper = $this->createStub(GuiGatekeeperInterface::class);
        $gatekeeper->method('getUser')->willReturn($real->getUser());
        $gatekeeper->method('mayAccess')->willReturnCallback(static function (AccessTypeEnum $type, AccessLevelEnum $level) use ($real, &$answers): bool {
            $answers[] = $real->mayAccess($type, $level);
            if (count($answers) < 2) {
                return false;
            }

            throw new LogicException('stopped at the check');
        });

        ob_start();
        try {
            $this->build(FolderShowAction::class)->run($this->createStub(ServerRequestInterface::class), $gatekeeper);
        } catch (LogicException) {
            // the page asked both
        } finally {
            ob_end_clean();
        }

        if (count($answers) < 2) {
            self::markTestIncomplete('the folder page stopped before its check');
        }

        return in_array(true, $answers, true);
    }

    /**
     * Runs the playlist handler of the ajax calls the lists make, with that action and request
     *
     * @param array<string, string> $request
     */
    private function fromAList(string $action, array $request, LibraryItemLoaderInterface $loader): void
    {
        if (!$this->viewer instanceof User) {
            return;
        }

        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('getFromRequest')->willReturn($action);

        $saved    = $_REQUEST;
        $_REQUEST = $request;
        ob_start();
        try {
            new PlaylistAjaxHandler($requestParser, $this->createStub(BrowseFactoryInterface::class), $loader)->handle($this->viewer);
        } finally {
            ob_end_clean();
            $_REQUEST = $saved;
        }
    }

    /**
     * A refused account gets an error answer instead of the playlist
     */
    private function openThroughApi(MethodInterface $method): bool
    {
        $refused = false;
        $output  = $this->createStub(ApiOutputInterface::class);
        $output->method('error')->willReturnCallback(static function () use (&$refused): string {
            $refused = true;

            return '';
        });

        return $this->callApi($method, ['filter' => '1', 'auth' => ''], $output) && !$refused;
    }

    /**
     * A folder of the account signed in
     */
    private function ownFolder(): PlaylistFolder
    {
        $folder     = new PlaylistFolder();
        $folder->id = 1;
        if ($this->viewer instanceof User) {
            $folder->user = $this->viewer->getId();
        }

        return $folder;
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

    /**
     * Renames through API 4, which loads the playlist with `new`; the name is only stored past the check
     */
    private function renameThroughApi4(): bool
    {
        $stored     = false;
        $repository = $this->createStub(PlaylistRepositoryInterface::class);
        $repository->method('persist')->willReturnCallback(static function () use (&$stored): void {
            $stored = true;
        });
        $this->provide([PlaylistRepositoryInterface::class => $repository]);

        $this->printed(fn(): bool => $this->withRow('playlist', ['user' => $this->ownerId(), 'type' => 'private', 'name' => 'list'], fn(): bool => $this->callApi(
            new PlaylistEdit4Method(),
            ['filter' => '1', 'name' => 'renamed', 'api_format' => 'json']
        )));

        return $stored;
    }

    /**
     * A search sent empty from the header bar, which shows the blank search form
     */
    private function searchFromTheHeaderBar(): RequestParserInterface
    {
        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('getFromRequest')->willReturnCallback(
            static fn(string $name): string => match ($name) {
                'type' => 'song',
                'object_type' => 'song',
                default => '',
            }
        );

        return $requestParser;
    }

    /**
     * Opens the edit form of a folder of the account
     */
    private function showTheFolderEdit(): bool
    {
        $repository = $this->createStub(PlaylistFolderRepositoryInterface::class);
        $repository->method('findById')->willReturn($this->ownFolder());

        return $this->opensThePage(PlaylistFolderShowEditAction::class, ['playlistFolderRepository' => $repository]);
    }

    /**
     * Whether the page of a radio station offers to add it to a playlist, stopped where it asks
     */
    private function stationPageOffers(): bool
    {
        $this->configure('live_stream', '1');

        $station          = $this->createStub(Live_Stream::class);
        $station->catalog = 1;

        // nobody signed in stands for user -1, and the station is in a catalog of the account
        $nobody     = new User();
        $nobody->id = -1;
        $userId     = -1;
        if ($this->viewer instanceof User) {
            $userId = $this->viewer->getId();
        }

        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method('createLiveStream')->willReturn($station);
        $modelFactory->method('createUser')->willReturn($nobody);

        // the page asks through Access::check(), which reaches the privilege checker through the container
        $offered          = null;
        $privilegeChecker = $this->createStub(PrivilegeCheckerInterface::class);
        $privilegeChecker->method('check')->willReturnCallback(function (AccessTypeEnum $type, AccessLevelEnum $level, ?int $userId = null) use (&$offered): never {
            $offered = $this->privilegeChecker->check($type, $level, $userId);

            throw new LogicException('stopped at the check');
        });
        $this->provide([PrivilegeCheckerInterface::class => $privilegeChecker]);

        database_object::add_to_cache('user_catalog', $userId, [1]);
        ob_start();
        try {
            $this->build(RadioShowAction::class, ['modelFactory' => $modelFactory])->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper());
        } catch (LogicException) {
            // the page asked
        } finally {
            ob_end_clean();
            database_object::remove_from_cache('user_catalog', $userId);
        }

        if ($offered === null) {
            self::markTestIncomplete('the station page stopped before its check');
        }

        return $offered;
    }
}
