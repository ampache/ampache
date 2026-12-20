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

namespace Ampache\Module\Application\Playlist;

use Ampache\Config\AmpConfig;
use Ampache\Gui\Playlist\PlaylistPageView;
use Ampache\Module\Application\ApplicationActionInterface;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Module\Util\ZipHandlerInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class RemoveDuplicatesAction implements ApplicationActionInterface
{
    public const string REQUEST_KEY = 'remove_duplicates';

    public function __construct(
        private RequestParserInterface $requestParser,
        private UiInterface $ui,
        private ModelFactoryInterface $modelFactory,
        private ZipHandlerInterface $zipHandler,
        private BrowseFactoryInterface $browseFactory,
    ) {}

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        if (!check_http_referer()) {
            throw new AccessDeniedException();
        }

        $playlist_id = (int) $this->requestParser->getFromRequest('playlist_id');
        $playlist    = $this->modelFactory->createPlaylist($playlist_id);
        /* Make sure they have permission */
        if (!$playlist->has_access()) {
            throw new AccessDeniedException();
        }

        $this->ui->showHeader();

        $tracks_to_rm = [];
        $map          = [];
        $items        = $playlist->get_items();
        foreach ($items as $item) {
            if (!array_key_exists($item['object_type']->value, $map)) {
                $map[$item['object_type']->value] = [];
            }

            if (!in_array($item['object_id'], $map[$item['object_type']->value])) {
                $map[$item['object_type']->value][] = $item['object_id'];
            } else {
                $tracks_to_rm[] = $item['track_id'];
            }
        }

        foreach ($tracks_to_rm as $track_id) {
            $playlist->delete_track($track_id);
        }

        $object_ids = $playlist->get_items();
        echo new PlaylistPageView(
            $playlist,
            $object_ids,
            $this->zipHandler,
            $this->browseFactory,
            AmpConfig::get_web_path('/client')
        )->render();

        $this->ui->showQueryStats();
        $this->ui->showFooter();

        return null;
    }
}
