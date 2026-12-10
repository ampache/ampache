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
 * Index `rating`, `user_flag` and `total_count` so the highest rated, latest flagged and most played lists read from an index
 */
final class Migration860006 extends AbstractMigration
{
    protected array $changelog = ['Add `rating`, `user_flag` and `total_count` indexes, so the highest rated, flagged and most played lists load faster'];

    public function migrate(): void
    {
        if (!Dba::has_index('rating', 'rating_object_type_id_IDX')) {
            $this->updateDatabase('ALTER TABLE `rating` ADD KEY `rating_object_type_id_IDX` (`object_type`, `object_id`, `rating`, `date`, `user`);');
        }

        if (!Dba::has_index('user_flag', 'user_flag_object_type_id_IDX')) {
            $this->updateDatabase('ALTER TABLE `user_flag` ADD KEY `user_flag_object_type_id_IDX` (`object_type`, `object_id`, `date`);');
        }

        foreach (['song', 'album', 'artist'] as $table) {
            if (!Dba::has_index($table, $table . '_total_count_IDX')) {
                $this->updateDatabase(sprintf('ALTER TABLE `%1$s` ADD KEY `%1$s_total_count_IDX` (`total_count`);', $table));
            }
        }
    }
}
