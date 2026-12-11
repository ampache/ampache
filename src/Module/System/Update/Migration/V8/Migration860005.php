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

use Ampache\Module\System\Dba;
use Ampache\Module\System\Update\Migration\AbstractMigration;

/**
 * Add `wanted`.`release_type`, the MusicBrainz type of a release such as Album, Single or EP
 */
final class Migration860005 extends AbstractMigration
{
    protected array $changelog = ['Add `wanted`.`release_type`, so the release type of a wanted album is shown in the lists'];

    public function migrate(): void
    {
        if (!Dba::has_column('wanted', 'release_type')) {
            $this->updateDatabase('ALTER TABLE `wanted` ADD COLUMN `release_type` varchar(64) DEFAULT NULL;');
        }
    }
}
