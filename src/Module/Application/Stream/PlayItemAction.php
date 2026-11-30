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
use Ampache\Module\Database\Query\BrowseFactoryInterface;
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

final class PlayItemAction extends AbstractStreamAction
{
    public const string REQUEST_KEY = 'play_item';

    public function __construct(
        LoggerInterface $logger,
        private readonly ConfigContainerInterface $configContainer,
        private readonly LibraryItemLoaderInterface $libraryItemLoader,
        private readonly Stats $stats,
        private readonly BrowseFactoryInterface $browseFactory,
        private readonly LowRatedSongFilterInterface $lowRatedSongFilter,
    ) {
        parent::__construct($logger, $configContainer);
    }

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        if ($this->preCheck($gatekeeper) === false) {
            return null;
        }

        $object_type = $_REQUEST['object_type'] ?? '';
        if ($object_type === 'browse') {
            $browse     = $this->browseFactory->create((int) Core::get_get('object_id'));
            $objectIds  = [];
            $objectType = null;
            $saved      = $browse->get_saved();
            if ($saved !== [] && is_array($saved[0])) {
                // search data is stored in arrays
                foreach ($saved as $item) {
                    if (isset($item['object_id'])) {
                        $objectIds[] = $item['object_id'];
                    }

                    if (
                        !$objectType
                        && isset($item['object_type']) && (
                            ($item['object_type'] instanceof LibraryItemEnum && in_array($item['object_type']->value, ['album', 'artist', 'song']))
                            || (is_string($item['object_type']) && in_array($item['object_type'], ['album', 'artist', 'song'], true))
                        )
                    ) {
                        $objectType = ($item['object_type'] instanceof LibraryItemEnum)
                            ? $item['object_type']
                            : LibraryItemEnum::tryFrom($item['object_type']);
                    }
                }
            } else {
                // other browse types store int lists
                $objectIds  = $saved;
                $objectType = LibraryItemEnum::tryFrom($browse->get_type());
            }
        } else {
            $objectType = LibraryItemEnum::tryFrom($_REQUEST['object_type'] ?? '');
            $objectIds  = explode(',', Core::get_get('object_id'));
        }

        if ($objectType === null) {
            return null;
        }

        $user     = $gatekeeper->getUser();
        $mediaIds = [];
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
                    && in_array($objectType, [LibraryItemEnum::PLAYLIST, LibraryItemEnum::LIVE_STREAM, LibraryItemEnum::COLLECTION])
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
            $this->configContainer->get(ConfigurationKeyEnum::PLAY_TYPE)
        );
    }
}
