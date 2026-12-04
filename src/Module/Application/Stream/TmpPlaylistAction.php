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
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\ModelFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

final class TmpPlaylistAction extends AbstractStreamAction
{
    public const string REQUEST_KEY = 'tmp_playlist';

    private readonly ConfigContainerInterface $configContainer;

    public function __construct(
        private readonly ModelFactoryInterface $modelFactory,
        LoggerInterface $logger,
        ConfigContainerInterface $configContainer,
    ) {
        parent::__construct($logger, $configContainer);
        $this->configContainer = $configContainer;
    }

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        if ($this->preCheck($gatekeeper) === false) {
            return null;
        }

        $tmp_playlist = $this->modelFactory->createTmpPlaylist((int) $_REQUEST['tmpplaylist_id']);
        // a play queue belongs to the session that built it, not to anyone who guesses its id
        if ($tmp_playlist->session !== null && $tmp_playlist->session !== session_id()) {
            return null;
        }

        $streamType = $this->configContainer->get(ConfigurationKeyEnum::PLAY_TYPE);
        $rows       = $tmp_playlist->get_rows();
        if (array_all($rows, static fn(array $row): bool => $row['random_type'] === null && $row['object_type'] !== 'democratic')) {
            return $this->stream($tmp_playlist->get_items(), [], $streamType);
        }

        // a random or democratic item is a url, so the queue is built in order rather than as media followed by urls
        $media = [];
        foreach ($rows as $row) {
            $type = LibraryItemEnum::tryFrom($row['object_type']);
            if ($row['random_type'] === null && $type !== null && $type !== LibraryItemEnum::DEMOCRATIC) {
                $media[] = ['object_type' => $type, 'object_id' => $row['object_id']];
            }
        }
        $this->authorizeStream($media, $streamType);

        $playlist = new Stream_Playlist();
        foreach ($rows as $row) {
            $type = LibraryItemEnum::tryFrom($row['object_type']);
            if ($row['random_type'] !== null) {
                $playlist->add_urls([Random::get_play_url($row['random_type'], $row['object_id'])]);
            } elseif ($type === LibraryItemEnum::DEMOCRATIC) {
                $playlist->add_urls([$this->modelFactory->createDemocratic($row['object_id'])->play_url()]);
            } elseif ($type !== null) {
                $playlist->add([['object_type' => $type, 'object_id' => $row['object_id']]]);
            }
        }

        $this->streamPlaylist($playlist, $streamType, null, true);

        return null;
    }
}
