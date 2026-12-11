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

namespace Ampache\Module\Api\Ajax\Handler;

use Ampache\Gui\User\PlayQueuesView;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserPlaylistRepositoryInterface;

/**
 * Edits the signed-in user's own saved play queues and answers with the refreshed list.
 */
final readonly class PlayQueueAjaxHandler implements AjaxHandlerInterface
{
    public function __construct(
        private RequestParserInterface $requestParser,
        private UserPlaylistRepositoryInterface $userPlaylistRepository,
        private LibraryItemLoaderInterface $libraryItemLoader,
    ) {}

    public function handle(User $user): void
    {
        $results = [];
        $userId  = $user->getId();
        $client  = $this->requestParser->getFromRequest('client');

        if ($userId > 0 && check_http_referer() && $client !== '') {
            switch ($this->requestParser->getFromRequest('action')) {
                case 'rename':
                    $this->userPlaylistRepository->setName($userId, $client, trim(scrub_in($this->requestParser->getFromRequest('name'))));
                    break;
                case 'delete':
                    $this->userPlaylistRepository->clear($userId, $client);
                    break;
                case 'remove_item':
                    $this->userPlaylistRepository->removeItem($userId, $client, (int) $this->requestParser->getFromRequest('track'));
                    break;
                default:
                    echo xoutput_from_array($results);

                    return;
            }

            $results['play_queues_content'] = new PlayQueuesView($this->userPlaylistRepository, $this->libraryItemLoader, $userId)->render();
        }

        echo xoutput_from_array($results);
    }
}
