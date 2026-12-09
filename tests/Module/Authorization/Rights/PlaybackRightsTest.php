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
use Ampache\Module\Api\Jellyfin\JellyfinUserPolicy;
use Ampache\Module\Api\Jellyfin\Method\Playback\AudioStreamMethod;
use Ampache\Module\Api\Method\Api8\Download8Method;
use Ampache\Module\Api\Method\DemocraticMethod;
use Ampache\Module\Api\Method\LocalplayMethod;
use Ampache\Module\Api\Subsonic\Handler\PlaybackStateHandler;
use Ampache\Module\Api\Subsonic\SubsonicResponseHandlerInterface;
use Ampache\Module\Api\Subsonic_Json_Data;
use Ampache\Module\Api\Subsonic_Xml_Data;
use Ampache\Module\Application\Batch\DefaultAction;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Authorization\Check\NetworkCheckerInterface;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Pow\PowService;
use Ampache\Module\Pow\PowServiceInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\ZipHandler;
use Ampache\Module\Util\ZipHandlerInterface;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserRepositoryInterface;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Override;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;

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
            'playback.localplay@web' => $this->controlLocalplayOnTheWeb(...),
            'playback.localplay@api' => fn(): bool => $this->callApi(new LocalplayMethod($this->config, $this->privilegeChecker), []),
            // no controller is set: an allowed account is told so, anybody else that they may not
            'playback.localplay@subsonic' => fn(): bool => $this->callSubsonic(
                fn(SubsonicResponseHandlerInterface $responseHandler, User $viewer): mixed => new PlaybackStateHandler(
                    $responseHandler,
                    $this->createStub(Subsonic_Json_Data::class),
                    $this->createStub(Subsonic_Xml_Data::class)
                )->jukeboxcontrol([], $viewer)
            ),
            'playback.democratic_vote@web' => $this->voteOnTheWeb(...),
            // an unknown method goes past every step a check could sit in, and is answered with an error
            'playback.democratic_vote@api' => fn(): bool => $this->callApi(new DemocraticMethod($this->createStub(ModelFactoryInterface::class)), ['method' => 'none']),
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

        // the config file spells a level by its name, which the guard reads with AccessLevelEnum::fromTextual()
        $names = ['0' => '0', '5' => 'guest', '25' => 'user', '50' => 'content_manager', '75' => 'manager', '100' => 'admin'];
        AmpConfig::set('webplayer_level', $names[AmpConfig::get('webplayer_level')], true);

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
     * An allowed account goes on to load the album, which the stubbed loader does not find
     */
    private function zipThroughApi(): bool
    {
        $zipHandler = $this->createStub(ZipHandlerInterface::class);
        $zipHandler->method('isZipable')->willReturn(true);

        return $this->callApi(
            new Download8Method(
                $this->createStub(ModelFactoryInterface::class),
                $this->createStub(LibraryItemLoaderInterface::class),
                $zipHandler,
                $this->functionChecker
            ),
            ['id' => '1', 'type' => 'album', 'zip' => '1']
        );
    }
}
