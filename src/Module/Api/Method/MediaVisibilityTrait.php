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

namespace Ampache\Module\Api\Method;

use Ampache\Module\Catalog\Catalog;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;

/**
 * The visibility rule every api version applies before handing out a media url
 */
trait MediaVisibilityTrait
{
    /**
     * A withdrawn or catalog-filtered item is not visible; a missing one passes and gets no url
     */
    private function isMediaVisible(Song|Podcast_Episode $media, User $user): bool
    {
        if ($media->isNew()) {
            return true;
        }

        // only a song can be withdrawn
        if ($media instanceof Song && !$media->isVisible($user)) {
            return false;
        }

        return Catalog::has_access($media->getCatalogId(), $user->getId());
    }
}
