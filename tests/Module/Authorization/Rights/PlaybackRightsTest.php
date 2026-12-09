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

use Ampache\Config\AmpConfig;
use Ampache\Gui\Browse\ListRenderer\PlaylistFolderListRenderer;
use Ampache\Gui\Browse\ListRenderer\PodcastEpisodeListRenderer;
use Ampache\Gui\Browse\ListRenderer\SmartPlaylistListRenderer;
use Ampache\Gui\Browse\ListRenderer\VideoListRenderer;
use Ampache\Gui\Folder\FolderViewAdapter;
use Ampache\Gui\Sidebar\LocalplaySidebarView;
use Ampache\Gui\Sidebar\SidebarViewFactory;
use Ampache\Gui\Sidebar\SidebarViewFactoryInterface;
use Ampache\Module\Api\Ajax\Handler\DemocraticPlaybackAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\LocalPlayAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\SearchAjaxHandler;
use Ampache\Module\Api\Edit\RefreshUpdatedAction;
use Ampache\Module\Api\Jellyfin\JellyfinUserPolicy;
use Ampache\Module\Api\Jellyfin\Method\Playback\AudioStreamMethod;
use Ampache\Module\Api\Method\Api3\Democratic3Method;
use Ampache\Module\Api\Method\Api3\Localplay3Method;
use Ampache\Module\Api\Method\Api4\Democratic4Method;
use Ampache\Module\Api\Method\Api4\Localplay4Method;
use Ampache\Module\Api\Method\Api5\Localplay5Method;
use Ampache\Module\Api\Method\Api8\Download8Method;
use Ampache\Module\Api\Method\DemocraticMethod;
use Ampache\Module\Api\Method\LocalplayMethod;
use Ampache\Module\Api\Method\LocalplaySongsMethod;
use Ampache\Module\Api\Method\MethodInterface;
use Ampache\Module\Api\OpenSubsonic\Handler\PlaybackStateHandler as OpenSubsonicPlaybackStateHandler;
use Ampache\Module\Api\OpenSubsonic\OpenSubsonicResponseHandlerInterface;
use Ampache\Module\Api\OpenSubsonic_Fields;
use Ampache\Module\Api\OpenSubsonic_Json_Data;
use Ampache\Module\Api\OpenSubsonic_Xml_Data;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Api\Subsonic\Handler\PlaybackStateHandler;
use Ampache\Module\Api\Subsonic\SubsonicResponseHandlerInterface;
use Ampache\Module\Api\Subsonic_Api;
use Ampache\Module\Api\Subsonic_Json_Data;
use Ampache\Module\Api\Subsonic_Xml_Data;
use Ampache\Module\Application\Album\ShowAction as AlbumShowAction;
use Ampache\Module\Application\Album\ShowDiskAction;
use Ampache\Module\Application\ApplicationActionInterface;
use Ampache\Module\Application\Artist\ShowAction as ArtistShowAction;
use Ampache\Module\Application\Artist\ShowAllSongsAction;
use Ampache\Module\Application\Artist\ShowSongsAction;
use Ampache\Module\Application\Batch\DefaultAction;
use Ampache\Module\Application\DemocraticPlayback\ShowPlaylistAction as DemocraticShowPlaylistAction;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Application\LocalPlay\ShowPlaylistAction as LocalPlayShowPlaylistAction;
use Ampache\Module\Application\Search\SearchAction;
use Ampache\Module\Application\SmartPlaylist\RefreshPlaylistAction;
use Ampache\Module\Application\SmartPlaylist\ShowAction as SmartPlaylistShowAction;
use Ampache\Module\Application\SmartPlaylist\UpdatePlaylistAction;
use Ampache\Module\Authorization\AccessFunctionEnum;
use Ampache\Module\Authorization\Check\FunctionCheckerInterface;
use Ampache\Module\Authorization\Check\NetworkCheckerInterface;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Database\Query\Search;
use Ampache\Module\Database\Query\Smartlist;
use Ampache\Module\Pow\PowService;
use Ampache\Module\Pow\PowServiceInterface;
use Ampache\Module\Share\ShareUiLinkRenderer;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Module\Util\ZipHandler;
use Ampache\Module\Util\ZipHandlerInterface;
use Ampache\Repository\DemocraticRepositoryInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\AlbumDisk;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\SongRepositoryInterface;
use Ampache\Repository\UserRepositoryInterface;
use Closure;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;
use ReflectionMethod;
use SimpleXMLElement;

/**
 * The playback and download rows of the rights matrix against the guards that decide them
 */
class PlaybackRightsTest extends AbstractRightsProbeTestCase
{
    #[Override]
    protected static function category(): RightCategoryEnum
    {
        return RightCategoryEnum::PLAYBACK;
    }

    #[Override]
    protected static function interfaceUnprobed(): array
    {
        return [
            PodcastEpisodeListRenderer::class . '::renderRow' => self::RENDERS_A_ROW,
            VideoListRenderer::class . '::renderRow' => self::RENDERS_A_ROW,
            PlaylistFolderListRenderer::class . '::renderSearchActions' => self::RENDERS_A_ROW,
            SmartPlaylistListRenderer::class . '::renderRow' => self::RENDERS_A_ROW,
            SidebarViewFactory::class . '::createSidebarView' => 'builds the whole sidebar, reading the session and the repositories of each tab',
        ];
    }

    #[Override]
    protected static function unprobed(): array
    {
        return [
            'playback.stream@web',
            'playback.stream@api',
            'playback.stream@subsonic',
            'playback.download@web',
            'playback.download@api',
            'playback.download@subsonic',
            'playback.stream@daap',
            'playback.stream@upnp',
            'playback.disabled_download@web',
            'playback.disabled_download@api',
            'playback.disabled_download@subsonic',
            'playback.now_playing_others@web',
            'playback.mark_played@web',
        ];
    }

    #[Override]
    protected function interfaceProbes(): array
    {
        return [
            // the sidebar offers localplay only once a controller is chosen, which the row takes for granted
            FolderViewAdapter::class . '::canBatchDownload' => fn(): bool => $this->viewAnswers(FolderViewAdapter::class . '::canBatchDownload', ['object_type' => 'folder']),
            LocalplaySidebarView::class . '::isEnabled' => function (): bool {
                $this->configure('localplay_controller', 'mpd');

                return $this->viewAnswers(LocalplaySidebarView::class . '::isEnabled');
            },
            'playback.stream@jellyfin ' . JellyfinUserPolicy::class . '::build' => fn(): bool => $this->jellyfinPolicySays('EnableMediaPlayback'),
            // the pages that list songs offer to zip them
            AlbumShowAction::class . '::run' => fn(): bool => $this->offersTheZip(fn(FunctionCheckerInterface $functionChecker): mixed => $this->runPage(AlbumShowAction::class, $functionChecker, ['album' => '1'])),
            ShowDiskAction::class . '::run' => fn(): bool => $this->offersTheZip(fn(FunctionCheckerInterface $functionChecker): mixed => $this->runPage(ShowDiskAction::class, $functionChecker, ['album_disk' => '1'])),
            ArtistShowAction::class . '::run' => fn(): bool => $this->offersTheZip(fn(FunctionCheckerInterface $functionChecker): mixed => $this->runPage(ArtistShowAction::class, $functionChecker, ['artist' => '1'])),
            ShowAllSongsAction::class . '::run' => fn(): bool => $this->offersTheZip(fn(FunctionCheckerInterface $functionChecker): mixed => $this->runPage(ShowAllSongsAction::class, $functionChecker, ['artist' => '1'])),
            ShowSongsAction::class . '::run' => fn(): bool => $this->offersTheZip(fn(FunctionCheckerInterface $functionChecker): mixed => $this->runPage(ShowSongsAction::class, $functionChecker, ['artist' => '1'])),
            SearchAction::class . '::run' => fn(): bool => $this->offersTheZip($this->searchFor(...)),
            RefreshPlaylistAction::class . '::run' => fn(): bool => $this->offersTheZip(fn(FunctionCheckerInterface $functionChecker): mixed => $this->runPage(RefreshPlaylistAction::class, $functionChecker, ['playlist_id' => '1'])),
            SmartPlaylistShowAction::class . '::run' => fn(): bool => $this->offersTheZip(fn(FunctionCheckerInterface $functionChecker): mixed => $this->runPage(SmartPlaylistShowAction::class, $functionChecker, ['playlist_id' => '1'])),
            UpdatePlaylistAction::class . '::run' => fn(): bool => $this->offersTheZip(fn(FunctionCheckerInterface $functionChecker): mixed => $this->runPage(UpdatePlaylistAction::class, $functionChecker, ['playlist_id' => '1'])),
            ShareUiLinkRenderer::class . '::render' => $this->shareLinksTheZip(...),
            RefreshUpdatedAction::class . '::handle' => fn(): bool => $this->offersTheZip($this->refreshTheSearchRow(...)),
            // the policy reads `download`, left at its default since the row does not depend on it
            'playback.download@jellyfin ' . JellyfinUserPolicy::class . '::build' => function (): bool {
                $this->configure('download', '1');

                return $this->jellyfinPolicySays('EnableContentDownloading');
            },
        ];
    }

    #[Override]
    protected function probes(): array
    {
        return [
            'playback.stream@jellyfin' => $this->streamThroughJellyfin(...),
            'playback.download@jellyfin' => $this->streamThroughJellyfin(...),
            'playback.zip@web' => $this->batchDownload(...),
            'playback.zip@api' => $this->zipThroughApi(...),
            'playback.disabled_zip@web' => $this->zipsADisabledSong(...),
            'playback.disabled_zip@api' => $this->zipsADisabledSong(...),
            'playback.localplay@web' => fn(): bool => $this->agreeing(
                $this->controlLocalplayOnTheWeb(...),
                fn(): bool => $this->opensTheLocalplayPage(),
            ),
            'playback.localplay@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->controlLocalplayThroughApi(new LocalplayMethod($this->config, $this->privilegeChecker), 'No localplay controller is configured'),
                fn(): bool => $this->controlLocalplayThroughApi(new LocalplaySongsMethod($this->config, $this->privilegeChecker), 'Unable to connect to localplay controller'),
                fn(): bool => $this->controlLocalplayThroughApi(new Localplay5Method($this->config, $this->privilegeChecker, new Psr17Factory()), 'Unable to connect to localplay controller'),
                fn(): bool => str_contains($this->printed(fn(): bool => $this->callApi(new Localplay4Method(), ['command' => 'next', 'api_format' => 'json', 'auth' => ''])), 'Unable to connect to localplay controller'),
                fn(): bool => str_contains($this->printed(fn(): bool => $this->callApi(new Localplay3Method(), ['command' => 'next', 'api_format' => 'json', 'auth' => ''])), 'Invalid Request'),
            ),
            'playback.localplay@subsonic' => fn(): bool => $this->agreeing(
                $this->controlLocalplayThroughSubsonic(...),
                $this->controlLocalplayThroughOpenSubsonic(...),
                fn(): bool => $this->hasTheJukeboxRole(fn(User $user): bool => $this->build(Subsonic_Json_Data::class, ['openSubsonicFields' => $this->build(OpenSubsonic_Fields::class)])->addUser(['subsonic-response' => []], $user)['subsonic-response']['user']['jukeboxRole']),
                fn(): bool => $this->hasTheJukeboxRole(fn(User $user): bool => $this->build(OpenSubsonic_Json_Data::class, ['openSubsonicFields' => $this->build(OpenSubsonic_Fields::class)])->addUser(['subsonic-response' => []], $user)['subsonic-response']['user']['jukeboxRole']),
                fn(): bool => $this->hasTheJukeboxRole(fn(User $user): bool => (string) $this->build(Subsonic_Xml_Data::class, ['openSubsonicFields' => $this->build(OpenSubsonic_Fields::class)])->addUser(new SimpleXMLElement('<subsonic-response/>'), $user)->user['jukeboxRole'] === 'true'),
                fn(): bool => $this->hasTheJukeboxRole(fn(User $user): bool => (string) $this->build(OpenSubsonic_Xml_Data::class, ['openSubsonicFields' => $this->build(OpenSubsonic_Fields::class)])->addUser(new SimpleXMLElement('<subsonic-response/>'), $user)->user['jukeboxRole'] === 'true'),
            ),
            'playback.democratic_vote@web' => fn(): bool => $this->agreeing(
                $this->voteOnTheWeb(...),
                function (): bool {
                    $this->spellTheWebplayerLevel();

                    return $this->opensThePage(DemocraticShowPlaylistAction::class);
                },
            ),
            'playback.democratic_vote@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->voteThroughApi(fn(ModelFactoryInterface $modelFactory): bool => $this->callApi(new DemocraticMethod($modelFactory), ['method' => 'vote', 'oid' => 1])),
                fn(): bool => $this->voteThroughApi(fn(): bool => $this->callApi(new Democratic4Method(new Psr17Factory()), ['method' => 'vote', 'oid' => 1, 'api_format' => 'json'])),
                fn(): bool => $this->voteThroughApi(fn(): bool => $this->callApi(new Democratic3Method(new Psr17Factory()), ['method' => 'vote', 'oid' => 1])),
            ),
            'playback.random_search@web' => $this->playSearchAtRandom(...),
            // a scope the proof of work guards by default, in the mode that can spare a level
            'playback.pow_exempt@web' => function (): bool {
                $this->configure('pow_mode', 'all');

                return !$this->build(PowService::class)->isRequired('batch', $this->viewer);
            },
        ];
    }

    /**
     * An allowed account goes on to ask whether the object type may be zipped
     */
    private function batchDownload(): bool
    {
        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('getFromRequest')->willReturnCallback(
            static fn(string $name): string => match ($name) {
                'action' => 'album',
                'id' => '1',
                default => '',
            }
        );

        $viewer         = $this->viewer;
        $userRepository = $this->createStub(UserRepositoryInterface::class);
        $userRepository->method('findById')->willReturnCallback(
            static fn(int $userId): ?User => ($userId === self::VIEWER) ? $viewer : null
        );

        $reached    = false;
        $zipHandler = $this->createStub(ZipHandlerInterface::class);
        $zipHandler->method('isZipable')->willReturnCallback(static function () use (&$reached): bool {
            $reached = true;

            return false;
        });

        try {
            new DefaultAction(
                $requestParser,
                $this->createStub(BrowseFactoryInterface::class),
                new NullLogger(),
                $zipHandler,
                $this->functionChecker,
                new Psr17Factory(),
                $this->createStub(LibraryItemLoaderInterface::class),
                $this->createStub(PowServiceInterface::class),
                $userRepository
            )->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper());
        } catch (AccessDeniedException) {
            return $reached;
        }

        return $reached;
    }

    /**
     * A refused command returns before anything is printed; an allowed one, here empty, prints the ajax answer
     */
    private function controlLocalplayOnTheWeb(): bool
    {
        if (!$this->viewer instanceof User) {
            return false;
        }

        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('getFromRequest')->willReturn('command');

        ob_start();
        new LocalPlayAjaxHandler($requestParser, $this->createStub(BrowseFactoryInterface::class), $this->createStub(SidebarViewFactoryInterface::class))
            ->handle($this->viewer);

        return (string) ob_get_clean() !== '';
    }

    /**
     * The controller is built with `new` from a constant map and reads its instance straight from the database,
     * so the probe stops at the first answer only an account past the check gets: that no controller is set
     */
    private function controlLocalplayThroughApi(MethodInterface $method, string $noController): bool
    {
        $unset  = false;
        $output = $this->createStub(ApiOutputInterface::class);
        $output->method('error')->willReturnCallback(static function (int $version, int $code, string $message) use (&$unset, $noController): string {
            $unset = $message === $noController;

            return '';
        });

        return $this->callApi($method, ['command' => 'next'], $output) && $unset;
    }

    /**
     * Past the check, the OpenSubsonic handler finds no controller set, built from the database, and says so
     */
    private function controlLocalplayThroughOpenSubsonic(): bool
    {
        return $this->callSubsonic(
            fn(OpenSubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => new OpenSubsonicPlaybackStateHandler($responseHandler, $this->createStub(OpenSubsonic_Json_Data::class), $this->createStub(OpenSubsonic_Xml_Data::class))
                ->jukeboxcontrol(['action' => 'status'], $viewer),
            ['action' => 'status'],
            pastTheCheck: [Subsonic_Api::SSERROR_DATA_NOTFOUND],
            responseHandlerInterface: OpenSubsonicResponseHandlerInterface::class
        );
    }

    /**
     * Past the check, the handler finds no controller set, built from the database like the API one, and says so
     */
    private function controlLocalplayThroughSubsonic(): bool
    {
        return $this->callSubsonic(
            fn(SubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => new PlaybackStateHandler($responseHandler, $this->createStub(Subsonic_Json_Data::class), $this->createStub(Subsonic_Xml_Data::class))
                ->jukeboxcontrol(['action' => 'status'], $viewer),
            ['action' => 'status'],
            pastTheCheck: [Subsonic_Api::SSERROR_DATA_NOTFOUND]
        );
    }

    /**
     * What the user details a Subsonic client gets say of the jukebox, a controller being chosen as the row takes
     * for granted
     *
     * @param Closure(User): bool $role reads the role from the details of the user given
     */
    private function hasTheJukeboxRole(Closure $role): bool
    {
        if (!$this->viewer instanceof User) {
            return false;
        }

        $this->configure('localplay_controller', 'mpd');

        return $role($this->viewer);
    }

    /**
     * The page items of the show pages, all of them there and shown to the viewer
     */
    private function itemsOfThePage(): ModelFactoryInterface
    {
        $album = $this->createStub(Album::class);
        $album->method('isNew')->willReturn(false);
        $album->method('isShownTo')->willReturn(true);

        $albumDisk = $this->createStub(AlbumDisk::class);
        $albumDisk->method('isNew')->willReturn(false);
        $albumDisk->method('isShownTo')->willReturn(true);
        $albumDisk->year = 0;

        $artist = $this->createStub(Artist::class);
        $artist->method('isNew')->willReturn(false);
        $artist->method('isVisible')->willReturn(true);

        $smartlist = $this->createStub(Smartlist::class);
        $smartlist->method('isNew')->willReturn(false);
        $smartlist->method('has_collaborate')->willReturn(true);
        $smartlist->method('has_access')->willReturn(true);

        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method('createAlbum')->willReturn($album);
        $modelFactory->method('createAlbumDisk')->willReturn($albumDisk);
        $modelFactory->method('createArtist')->willReturn($artist);
        $modelFactory->method('createSmartlist')->willReturn($smartlist);

        return $modelFactory;
    }

    /**
     * What a page offers of the batch download, stopped where it asks the function checker
     *
     * @param Closure(FunctionCheckerInterface): mixed $run runs the page with the function checker given
     */
    private function offersTheZip(Closure $run): bool
    {
        $asked           = false;
        $offered         = false;
        $functionChecker = $this->createStub(FunctionCheckerInterface::class);
        $functionChecker->method('check')->willReturnCallback(function (AccessFunctionEnum $function, ?User $user = null) use (&$asked, &$offered): bool {
            $answer = $this->functionChecker->check($function, $user);
            if ($function !== AccessFunctionEnum::FUNCTION_BATCH_DOWNLOAD) {
                return $answer;
            }

            $asked   = true;
            $offered = $answer;

            throw new LogicException('stopped at the batch download');
        });
        // a page asking through Access::check_function() reaches it through the container
        $this->provide([FunctionCheckerInterface::class => $functionChecker]);

        ob_start();
        try {
            $run($functionChecker);
        } catch (LogicException) {
            // the page asked, or a stub stopped it before that, which the check below tells apart
        } finally {
            ob_end_clean();
        }

        if (!$asked) {
            self::markTestIncomplete('the page stopped before it asked for the batch download');
        }

        return $offered;
    }

    /**
     * Whether the Localplay page got as far as its header, past the checks of the action and of its parent
     */
    private function opensTheLocalplayPage(): bool
    {
        // no controller is chosen, so connect() loads no player and fails quietly, and the page is stopped at its header
        $this->configure('localplay_controller', '');

        return $this->reachesTheHeader(
            fn(UiInterface $ui): ?ResponseInterface => $this->build(LocalPlayShowPlaylistAction::class, ['ui' => $ui])
                ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
        );
    }

    /**
     * Whether the smart playlist was handed to the player, which the handler does through the session
     */
    private function playSearchAtRandom(): bool
    {
        if (!$this->viewer instanceof User) {
            return false;
        }

        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('getFromRequest')->willReturn('search_random');

        unset($_SESSION['iframe']);
        ob_start();
        try {
            $this->build(SearchAjaxHandler::class, ['requestParser' => $requestParser])->handle($this->viewer);
        } finally {
            ob_end_clean();
        }

        return isset($_SESSION['iframe']['target']);
    }

    /**
     * The row of a smart playlist drawn again after its edit, where it offers the zip of the playlist
     */
    private function refreshTheSearchRow(): mixed
    {
        $smartlist = $this->createStub(Search::class);
        $smartlist->method('isNew')->willReturn(false);

        // the rights of the edit dialog are checked before, by run(): the row itself is all that is probed here
        return new ReflectionMethod(RefreshUpdatedAction::class, 'handle')->invoke(
            $this->build(RefreshUpdatedAction::class),
            $this->createStub(ServerRequestInterface::class),
            $this->gatekeeper(),
            'search_row',
            $smartlist,
            1,
            null
        );
    }

    /**
     * Runs a show page of the library on the items of itemsOfThePage()
     *
     * @param class-string<ApplicationActionInterface> $action
     * @param array<string, string> $query
     */
    private function runPage(string $action, FunctionCheckerInterface $functionChecker, array $query): ?ResponseInterface
    {
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn($query);
        $request->method('getParsedBody')->willReturn(['rule_1' => 'title']);

        return $this->build($action, ['modelFactory' => $this->itemsOfThePage(), 'functionChecker' => $functionChecker])
            ->run($request, $this->gatekeeper());
    }

    /**
     * Searches the songs, whose page offers to zip what it found
     */
    private function searchFor(FunctionCheckerInterface $functionChecker): ?ResponseInterface
    {
        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('getFromRequest')->willReturnCallback(
            static fn(string $name): string => match ($name) {
                'type' => 'song',
                'rule_1' => 'title',
                default => '',
            }
        );

        return $this->build(SearchAction::class, ['requestParser' => $requestParser, 'functionChecker' => $functionChecker])
            ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper());
    }

    /**
     * Whether the share menu of an album offers its zip, stopped where it asks whether albums may be zipped
     */
    private function shareLinksTheZip(): bool
    {
        $reached    = false;
        $zipHandler = $this->createStub(ZipHandlerInterface::class);
        $zipHandler->method('isZipable')->willReturnCallback(static function () use (&$reached): never {
            $reached = true;

            throw new LogicException('stopped at the zip');
        });

        try {
            $this->build(ShareUiLinkRenderer::class, ['zipHandler' => $zipHandler])->render(LibraryItemEnum::ALBUM, 1);
        } catch (LogicException) {
            return $reached;
        }

        return $reached;
    }

    /**
     * Spells the web player level by its name, as the config file does and AccessLevelEnum::fromTextual() reads
     */
    private function spellTheWebplayerLevel(): void
    {
        $names = ['0' => '0', '5' => 'guest', '25' => 'user', '50' => 'content_manager', '75' => 'manager', '100' => 'admin'];
        $level = (string) AmpConfig::get('webplayer_level');
        AmpConfig::set('webplayer_level', $names[$level] ?? $level, true);
    }

    /**
     * An allowed account goes on to look the item up, and the empty id is no song: a 404 rather than a 401 or 403
     */
    private function streamThroughJellyfin(): bool
    {
        http_response_code(200);
        new AudioStreamMethod($this->createStub(NetworkCheckerInterface::class))
            ->handle($this->createStub(ServerRequestInterface::class), $this->viewer);

        return http_response_code() === 404;
    }

    /**
     * An allowed account gets its vote removed and the playlist shown again, stopped as the list is built
     */
    private function voteOnTheWeb(): bool
    {
        if (!$this->viewer instanceof User) {
            return false;
        }

        $this->spellTheWebplayerLevel();

        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('getFromRequest')->willReturn('delete_vote');

        $reached       = false;
        $browseFactory = $this->createStub(BrowseFactoryInterface::class);
        $browseFactory->method('create')->willReturnCallback(static function () use (&$reached): never {
            $reached = true;

            throw new LogicException('stopped at the playlist');
        });

        // the handler buffers the list it builds, which the stop leaves open
        $level = ob_get_level();
        try {
            new DemocraticPlaybackAjaxHandler($requestParser, $browseFactory, $this->config)->handle($this->viewer);
        } catch (LogicException) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        return $reached;
    }

    /**
     * Whether the vote for an existing song reached the repository
     *
     * @param Closure(ModelFactoryInterface): bool $call calls the method, built with the model factory given if it takes one
     */
    private function voteThroughApi(Closure $call): bool
    {
        $voted                = false;
        $democraticRepository = $this->createStub(DemocraticRepositoryInterface::class);
        $democraticRepository->method('getTmpPlaylistRow')->willReturn(['id' => 1]);
        $democraticRepository->method('findRowId')->willReturn(1);
        $democraticRepository->method('addVote')->willReturnCallback(static function () use (&$voted): void {
            $voted = true;
        });

        // Democratic reads its repository from the container
        $this->provide([DemocraticRepositoryInterface::class => $democraticRepository]);

        $song = $this->createStub(Song::class);
        $song->method('isNew')->willReturn(false);
        $song->method('getId')->willReturn(1);

        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method('createSong')->willReturn($song);

        // the older versions load the song with `new`, which reads it from the song repository
        $songRepository = $this->createStub(SongRepositoryInterface::class);
        $songRepository->method('getRow')->willReturn(['id' => 1, 'file' => '/music/song.mp3']);
        $this->provide([SongRepositoryInterface::class => $songRepository]);

        // they answer by echoing
        ob_start();
        try {
            return $call($modelFactory) && $voted;
        } finally {
            ob_end_clean();
        }
    }

    /**
     * A disabled song stays in the files of a zip only for whoever sees withdrawn items
     */
    private function zipsADisabledSong(): bool
    {
        $song          = $this->createStub(Song::class);
        $song->enabled = false;
        $song->file    = '/music/disabled.mp3';
        $song->size    = 1;
        $song->method('isNew')->willReturn(false);
        $song->method('getCatalogId')->willReturn(1);

        $loader = $this->createStub(LibraryItemLoaderInterface::class);
        $loader->method('load')->willReturn($song);

        $files = new ZipHandler($this->config, new Psr17Factory(), new NullLogger(), $loader)
            ->getMediaFiles([['object_type' => 'song', 'object_id' => 1]], $this->viewer?->getId() ?? 0);

        return $files['files'] !== [];
    }

    /**
     * Whether an allowed account got the files of the album zipped
     */
    private function zipThroughApi(): bool
    {
        // the stream control looks for plugins, of which none is built
        $this->provide([]);

        $loader = $this->createStub(LibraryItemLoaderInterface::class);
        $loader->method('load')->willReturn($this->createStub(Album::class));

        $zipped     = false;
        $zipHandler = $this->createStub(ZipHandlerInterface::class);
        $zipHandler->method('isZipable')->willReturn(true);
        $zipHandler->method('getMediaFiles')->willReturn(['files' => ['album' => ['/music/song.mp3']], 'total_size' => 1]);
        $zipHandler->method('zip')->willReturnCallback(static function (ResponseInterface $response) use (&$zipped): ResponseInterface {
            $zipped = true;

            return $response;
        });

        return $this->callApi(
            new Download8Method($this->createStub(ModelFactoryInterface::class), $loader, $zipHandler, $this->functionChecker),
            ['id' => '1', 'type' => 'album', 'zip' => '1']
        ) && $zipped;
    }
}
