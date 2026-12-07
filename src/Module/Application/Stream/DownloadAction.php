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

namespace Ampache\Module\Application\Stream;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Pow\PowServiceInterface;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\Song;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

final class DownloadAction extends AbstractStreamAction
{
    public const string REQUEST_KEY = 'download';

    public function __construct(
        LoggerInterface $logger,
        ConfigContainerInterface $configContainer,
        private readonly PowServiceInterface $powService,
    ) {
        parent::__construct($logger, $configContainer);
    }

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        if ($this->preCheck($gatekeeper) === false) {
            return null;
        }

        // Off unless `download` is named in pow_protected. Worth knowing before turning it on: this
        // guards the link the interface hands out, not the file itself, which play/index.php still
        // serves to anything holding a valid session.
        if (
            !defined('NO_SESSION')
            && $this->powService->isRequired('download', $gatekeeper->getUser())
            && !$this->powService->verifyRequest($request, 'download', $gatekeeper->getUser())
        ) {
            return $this->powService->createChallengeResponse($request, 'download');
        }

        $mediaIds = [];

        if (array_key_exists('song_id', $_REQUEST)) {
            $mediaIds[] = [
                'object_type' => LibraryItemEnum::SONG,
                'object_id' => (int) $_REQUEST['song_id']
            ];
        } elseif (array_key_exists('video_id', $_REQUEST)) {
            $mediaIds[] = [
                'object_type' => LibraryItemEnum::VIDEO,
                'object_id' => (int) $_REQUEST['video_id']
            ];
        } elseif (array_key_exists('podcast_episode_id', $_REQUEST)) {
            $mediaIds[] = [
                'object_type' => LibraryItemEnum::PODCAST_EPISODE,
                'object_id' => (int) $_REQUEST['podcast_episode_id']
            ];
        } else {
            return null;
        }

        // add the missing request parts
        if (array_key_exists('client', $_REQUEST)) {
            $mediaIds[0]['client'] = scrub_in((string) $_REQUEST['client']);
        }

        if (array_key_exists('player', $_REQUEST)) {
            $mediaIds[0]['player'] = scrub_in((string) $_REQUEST['player']);
        }

        if (array_key_exists('cache', $_REQUEST)) {
            $mediaIds[0]['cache'] = scrub_in((string) $_REQUEST['cache']);
        }

        $mediaIds[0]['format'] = array_key_exists('format', $_REQUEST) ? scrub_in((string) $_REQUEST['format']) : 'raw';

        if (array_key_exists('transcode_to', $_REQUEST)) {
            $mediaIds[0]['transcode_to'] = scrub_in((string) $_REQUEST['transcode_to']);
        }

        // the stream playlist skips a disabled song, which left the download on a blank page with no hint why
        $song = null;
        if ($mediaIds[0]['object_type'] === LibraryItemEnum::SONG) {
            $song = new Song($mediaIds[0]['object_id']);
        }
        if ($song instanceof Song && $song->isNew() === false && !$song->isEnabled()) {
            if ($gatekeeper->mayAccess(AccessTypeEnum::INTERFACE, AccessLevelEnum::MANAGER) === false) {
                header('HTTP/1.1 404 File disabled');
                echo T_('This file is disabled');

                return null;
            }
            // a manager, who sees disabled songs, still gets the file to check it before turning it back on or removing it
            $this->authorizeStream($mediaIds, 'download');
            $user = $gatekeeper->getUser();
            header('Location: ' . $song->play_url('&format=raw&action=download&cache=1', '', false, $user?->getId(), $user?->streamtoken));

            return null;
        }

        return $this->stream(
            $mediaIds,
            [],
            'download'
        );
    }
}
