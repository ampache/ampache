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
use Traversable;

/**
 * Index `playlist_data` by object, so finding the playlists that hold a song no longer reads the whole table
 */
final class Migration860011 extends AbstractMigration
{
    protected array $changelog = ['Add a `playlist_data` index by `object_type` and `object_id`, so the artist page playlists tab loads faster'];

    public function getSchemaMigrations(int $build): Traversable
    {
        if ($build < 860011) {
            return;
        }

        yield 'index playlist_data.object_type_id_IDX' => 'ALTER TABLE `playlist_data` ADD KEY `object_type_id_IDX` (`object_type`, `object_id`);';
    }

    public function migrate(): void
    {
        if (!Dba::has_index('playlist_data', 'object_type_id_IDX')) {
            $this->updateDatabase('ALTER TABLE `playlist_data` ADD KEY `object_type_id_IDX` (`object_type`, `object_id`);');
        }
    }
}
