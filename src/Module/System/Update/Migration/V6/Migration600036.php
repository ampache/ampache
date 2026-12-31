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
 */

namespace Ampache\Module\System\Update\Migration\V6;

use Ampache\Module\System\Update\Migration\AbstractMigration;

/**
 * Update user `play_size` and catalog `size` fields to megabytes (Stop large catalogs overflowing 32bit ints)
 */
final class Migration600036 extends AbstractMigration
{
    protected array $changelog = ['Update user `play_size` and catalog `size` fields to megabytes (Stop large catalogs overflowing 32bit ints)'];

    public function migrate(): void
    {
        $sizes = [];
        foreach (['song', 'video', 'podcast_episode'] as $type) {
            $sizes[] = "(SELECT FLOOR(IFNULL(SUM(`$type`.`size`), 0)/1024/1024) FROM `object_count` INNER JOIN `$type` ON `$type`.`id` = `object_count`.`object_id` WHERE `object_count`.`user` = `user`.`id` AND `object_count`.`object_type` = '$type' AND `object_count`.`count_type` = 'stream')";
        }

        // After the change recalculate their total Bandwidth Usage
        $this->updateDatabase("REPLACE INTO `user_data` (`user`, `key`, `value`) SELECT `user`.`id`, 'play_size', " . implode(' + ', $sizes) . " FROM `user`;");
    }
}
