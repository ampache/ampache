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

use Ampache\Module\Api\Ajax;
use Ampache\Module\Authorization\Access;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\User;

final readonly class ArtistAjaxHandler implements AjaxHandlerInterface
{
    public function __construct(
        private RequestParserInterface $requestParser,
    ) {}

    public function handle(User $user): void
    {
        $results = [];

        if ($this->requestParser->getFromRequest('action') === 'flip_state' && Access::check(AccessTypeEnum::INTERFACE, AccessLevelEnum::MANAGER)) {
            $artist = new Artist((int) $this->requestParser->getFromRequest('artist_id'));
            if (!$artist->isNew()) {
                $newEnabled = !$artist->enabled;
                Artist::update_enabled($newEnabled, $artist->getId());

                $marker = sprintf('<span hidden data-row-enabled="%d" data-row-label="%s"></span>', ($newEnabled) ? 1 : 0, scrub_out(T_('Disabled')));

                $results['button_flip_state_artist_' . $artist->getId()] = $marker . Ajax::button(
                    '?page=artist&action=flip_state&artist_id=' . $artist->getId(),
                    ($newEnabled) ? 'unpublished' : 'check_circle',
                    ($newEnabled) ? T_('Disable') : T_('Enable'),
                    'flip_artist_' . $artist->getId()
                );
            }
        }

        echo xoutput_from_array($results);
    }
}
