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
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Pow\PowServiceInterface;
use Ampache\Repository\Model\LibraryItemEnum;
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

        // a raw format ignores transcode_to, and without a format the url could swap it for the default target
        $mediaIds[0]['format'] = 'raw';
        if (array_key_exists('format', $_REQUEST)) {
            $mediaIds[0]['format'] = scrub_in((string) $_REQUEST['format']);
        } elseif (array_key_exists('transcode_to', $_REQUEST)) {
            $mediaIds[0]['format'] = scrub_in((string) $_REQUEST['transcode_to']);
        }

        if (array_key_exists('transcode_to', $_REQUEST)) {
            $mediaIds[0]['transcode_to'] = scrub_in((string) $_REQUEST['transcode_to']);
        }

        // a disabled song still goes on to its play url, which alone judges whether this user may download it
        return $this->stream($mediaIds, [], 'download', withWithdrawn: true);
    }
}
