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

namespace Ampache\Module\System\Update\Migration\V8;

use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\System\Update\Migration\AbstractMigration;

/**
 * Add rating_browse_filter and rating_browse_minimum_stars as user preferences, plus rating_skip_minimum_stars
 */
final class Migration850005 extends AbstractMigration
{
    protected array $changelog = [
        'Add `rating_browse_filter` and `rating_browse_minimum_stars` as user preferences',
        'Add `rating_skip_minimum_stars` to skip songs rated that many stars or fewer when playing an album',
    ];

    public function migrate(): void
    {
        $this->updatePreferences('rating_browse_filter', 'Hide low rated albums and artists from browse, random picks and stats', '0', AccessLevelEnum::USER->value, 'boolean', 'interface', 'library');
        $this->updatePreferences('rating_browse_minimum_stars', 'Hide albums and artists rated this many stars or fewer', '1', AccessLevelEnum::USER->value, 'integer', 'interface', 'library');
        $this->updatePreferences('rating_skip_minimum_stars', 'Skip songs rated this many stars or fewer when playing an album (0 is off)', '0', AccessLevelEnum::USER->value, 'integer', 'playlist');
    }
}
