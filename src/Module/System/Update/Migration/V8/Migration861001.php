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
 * Drop the single column `object_count` keys that every play still had to update, and index
 * `object_count_archive` by user, so the sweep of removed accounts no longer reads the whole archive
 */
final class Migration861001 extends AbstractMigration
{
    protected array $changelog = [
        'Drop the `object_count` keys `userid` and `object_id`, which wider keys already serve, so each play writes less',
        'Add an `object_count_archive` key on `user`, so the garbage collection of removed accounts no longer reads the whole archive',
    ];

    public function getSchemaMigrations(int $build): Traversable
    {
        if ($build < 861001) {
            return;
        }

        yield 'index object_count_archive.object_count_archive_user_IDX' => 'ALTER TABLE `object_count_archive` ADD KEY `object_count_archive_user_IDX` (`user`);';
    }

    public function migrate(): void
    {
        $indexes = [
            // `user` is the first column of the wider key, which serves every lookup by user
            ['userid', 'object_count_user_date_IDX'],
            // every caller filters `object_id` with `object_type`, the first column of the unique key
            ['object_id', 'object_count_UNIQUE_IDX'],
        ];

        foreach ($indexes as [$index, $covering]) {
            if (Dba::has_index('object_count', $index) && Dba::has_index('object_count', $covering)) {
                $this->updateDatabase(sprintf('ALTER TABLE `object_count` DROP KEY `%s`;', $index));
            }
        }

        if (!Dba::has_index('object_count_archive', 'object_count_archive_user_IDX')) {
            $this->updateDatabase('ALTER TABLE `object_count_archive` ADD KEY `object_count_archive_user_IDX` (`user`);');
        }
    }
}
