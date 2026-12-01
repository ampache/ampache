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
use Ampache\Module\Playback\LowRatedSongFilterInterface;
use Ampache\Module\Statistics\Stats;
use Ampache\Module\System\Core;
use Ampache\Repository\Model\container_item;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\playlist_object;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

final class StreamItemAction extends AbstractStreamAction
{
    public const string REQUEST_KEY = 'stream_item';

    public function __construct(
        LoggerInterface $logger,
        private readonly ConfigContainerInterface $configContainer,
        private readonly LibraryItemLoaderInterface $libraryItemLoader,
        private readonly Stats $stats,
        private readonly LowRatedSongFilterInterface $lowRatedSongFilter,
    ) {
        parent::__construct($logger, $configContainer);
    }

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        if ($this->preCheck($gatekeeper) === false) {
            return null;
        }

        $fileName   = $request->getQueryParams()['name'] ?? null;
        $objectType = LibraryItemEnum::tryFrom($request->getQueryParams()['object_type'] ?? '');
        if ($objectType === null) {
            return null;
        }

        $objectIds = explode(',', Core::get_get('object_id'));
        $mediaIds  = [];
        $user      = $gatekeeper->getUser();

        foreach ($objectIds as $object_id) {
            $item = $this->libraryItemLoader->load(
                $objectType,
                (int) $object_id,
            );

            if ($item instanceof container_item) {
                // a private playlist or smartlist belongs to its owner and must not expand for anyone else
                if ($item instanceof playlist_object && !$item->isVisible($user)) {
                    continue;
                }

                $mediaIds = array_merge($mediaIds, $item->get_medias());

                if (array_key_exists('custom_play_action', $_REQUEST)) {
                    foreach ($mediaIds as $mediaId) {
                        $mediaId['custom_play_action'] = $_REQUEST['custom_play_action'];
                    }
                }

                // record this as a 'play' to help show usage and history for playlists and streams
                if (
                    $user instanceof User
                    && $mediaIds !== []
                    && in_array($objectType, [LibraryItemEnum::PLAYLIST, LibraryItemEnum::LIVE_STREAM])
                ) {
                    $client = $_REQUEST['client'] ?? substr(Core::get_server('HTTP_USER_AGENT'), 0, 254);
                    $this->stats->insert($objectType->value, (int) $object_id, $user->getId(), $client, [], 'stream', time());
                }
            }
        }

        $skipBelow = $this->lowRatedSongFilter->thresholdFrom($this->configContainer->get(ConfigurationKeyEnum::RATING_SKIP_MINIMUM_STARS));
        if (
            $user instanceof User
            && $skipBelow !== null
            && in_array($objectType, [LibraryItemEnum::ALBUM, LibraryItemEnum::ALBUM_DISK], true)
        ) {
            $mediaIds = $this->lowRatedSongFilter->filter($mediaIds, $user->getId(), $skipBelow);
        }

        return $this->stream(
            $mediaIds,
            [],
            'stream',
            $fileName
        );
    }
}
