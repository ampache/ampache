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

namespace Ampache\Module\Application\Artist;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Application\ApplicationActionInterface;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\System\Core;
use Ampache\Module\System\Plugin\Plugin;
use Ampache\Module\Util\UiInterface;
use Ampache\Plugin\AmpacheMusicBrainz;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class UpdateFromMusicBrainzAction implements ApplicationActionInterface
{
    public const string REQUEST_KEY = 'update_from_musicbrainz';

    public function __construct(
        private ConfigContainerInterface $configContainer,
        private UiInterface $ui,
    ) {}

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        if (!check_http_referer()) {
            throw new AccessDeniedException();
        }

        if (!$gatekeeper->mayAccess(AccessTypeEnum::INTERFACE, AccessLevelEnum::CONTENT_MANAGER)) {
            throw new AccessDeniedException();
        }

        $artistId = (int) ($request->getQueryParams()['artist'] ?? 0);
        $user     = (Core::get_global('user') instanceof User)
            ? Core::get_global('user')
            : new User(-1);

        $this->ui->showHeader();

        // load up musicbrainz or cause an error
        $plugin = new Plugin('musicbrainz');
        if ($plugin->_plugin instanceof AmpacheMusicBrainz) {
            if (!$plugin->load($user)) {
                throw new AccessDeniedException('Unable to load musicbrainz plugin');
            }

            if (!$plugin->_plugin->overwrite_name) {
                throw new AccessDeniedException(T_('Enable') . ': ' . T_('Overwrite Artist names that match an mbid'));
            }

            $artist = new Artist($artistId);
            $plugin->_plugin->get_external_metadata($artist, 'artist');

            $this->ui->showContinue(
                T_('No Problem'),
                T_('Artist information updated using MusicBrainz'),
                $this->configContainer->getWebPath('/client') . "/artists.php?action=show&artist=" . $artistId
            );
        }

        $this->ui->showQueryStats();
        $this->ui->showFooter();

        return null;
    }
}
