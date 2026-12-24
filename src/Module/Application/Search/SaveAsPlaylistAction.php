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

namespace Ampache\Module\Application\Search;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Application\ApplicationActionInterface;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\System\Core;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Playlist;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class SaveAsPlaylistAction implements ApplicationActionInterface
{
    public const string REQUEST_KEY = 'save_as_playlist';

    public function __construct(
        private RequestParserInterface $requestParser,
        private UiInterface $ui,
        private ConfigContainerInterface $configContainer,
        private ModelFactoryInterface $modelFactory,
        private BrowseFactoryInterface $browseFactory,
    ) {}

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        if (!check_http_referer()) {
            throw new AccessDeniedException();
        }

        if ($gatekeeper->mayAccess(AccessTypeEnum::INTERFACE, AccessLevelEnum::USER) === false) {
            throw new AccessDeniedException();
        }

        $this->ui->showHeader();
        $medias = $this->browseFactory->create((int) $this->requestParser->getFromRequest('browse_id'))->get_medias();

        // keep the same public/private type as the search
        $playlist_type = (isset($_POST['playlist_type']))
            ? $this->requestParser->getFromPost('playlist_type')
            : 'public';

        // a smartlist's page posts its name to refresh its copy; the default name is numbered so it never empties one
        $playlist_name = htmlspecialchars_decode($this->requestParser->getFromPost('playlist_name'));
        if ($playlist_name === '') {
            $base_name     = Core::get_global('user')?->username . ' - ' . get_datetime(time());
            $playlist_name = $base_name;
            $copy          = 1;
            while (Playlist::check($playlist_name, $playlist_type) > 0) {
                ++$copy;
                $playlist_name = sprintf('%s (%d)', $base_name, $copy);
            }
        }

        if ($medias !== []) {
            $playlist_id = (int) Playlist::create($playlist_name, $playlist_type);
            $playlist    = $this->modelFactory->createPlaylist($playlist_id);
            $playlist->delete_all();
            $playlist->add_medias($medias);

            $this->ui->showConfirmation(
                T_('No Problem'),
                /* HINT: playlist name */
                sprintf(
                    T_('Your search has been saved as a Playlist with the name %s'),
                    $playlist_name
                ),
                sprintf(
                    '%1$s/playlist.php?action=show&playlist_id=%2$s',
                    $this->configContainer->getWebPath('/client'),
                    $playlist_id
                )
            );
        } else {
            $this->ui->showConfirmation(
                T_('There Was a Problem'),
                T_("Failed to create playlist"),
                sprintf(
                    '%s/index.php',
                    $this->configContainer->getWebPath('/client')
                )
            );
        }

        $this->ui->showQueryStats();
        $this->ui->showFooter();

        return null;
    }
}
