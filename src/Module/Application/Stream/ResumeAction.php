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
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\Query\Random;
use Ampache\Module\Playback\Stream_Playlist;
use Ampache\Module\System\Core;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserPlaylistRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

/**
 * Plays the user's latest saved queue from its saved item and position, restarting random and democratic items.
 */
final class ResumeAction extends AbstractStreamAction
{
    public const string REQUEST_KEY = 'resume';

    public function __construct(
        LoggerInterface $logger,
        private readonly ConfigContainerInterface $configContainer,
        private readonly UserPlaylistRepositoryInterface $userPlaylistRepository,
        private readonly ModelFactoryInterface $modelFactory,
    ) {
        parent::__construct($logger, $configContainer);
    }

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        if ($this->preCheck($gatekeeper) === false) {
            return null;
        }

        $user = Core::get_global('user');
        unset($_SESSION['resume_queue']);
        if (!$user instanceof User || $user->getId() < 1) {
            return null;
        }

        $client = (string) ($request->getQueryParams()['client'] ?? '');
        if ($client === '') {
            $client = $this->userPlaylistRepository->getLatestClient($user->getId(), true);
        }

        $rows   = ($client === '') ? [] : $this->userPlaylistRepository->getQueueItems($user->getId(), $client);

        $entries = [];
        $media   = [];
        foreach ($rows as $row) {
            $type = (string) $row['object_type'];
            $id   = (int) $row['object_id'];
            if ($type === 'random') {
                $entries[] = ['url' => Random::get_play_url((string) $row['random_type'], $id), 'row' => $row];
            } elseif ($type === 'democratic') {
                $entries[] = ['url' => $this->modelFactory->createDemocratic($id)->play_url(), 'row' => $row];
            } elseif (($enum = LibraryItemEnum::tryFrom($type)) !== null) {
                $item      = ['object_type' => $enum, 'object_id' => $id];
                $media[]   = $item;
                $entries[] = ['media' => $item, 'row' => $row];
            }
        }

        if ($entries === []) {
            return null;
        }

        $streamType = $this->configContainer->get(ConfigurationKeyEnum::PLAY_TYPE);
        $this->authorizeStream($media, $streamType);

        // an item that cannot be played adds no url, so the position is read from what was actually added
        $playlist = new Stream_Playlist();
        foreach ($entries as $entry) {
            if ((int) $entry['row']['current_track'] === 1) {
                $isMedia          = isset($entry['media']);
                $playlist->resume = count($playlist->urls) . ':' . ($isMedia ? (int) $entry['row']['current_time'] : 0);
            }

            if (isset($entry['media'])) {
                $playlist->add([$entry['media']]);
            } else {
                $playlist->add_urls([$entry['url']]);
            }
        }

        // the queue moves into the player like a basket play does under the clear setting
        if ($this->configContainer->get(ConfigurationKeyEnum::PLAYLIST_METHOD) === 'clear') {
            $user->getPlaylist()->clear();
        }

        $this->streamPlaylist($playlist, $streamType, null, true);

        return null;
    }
}
