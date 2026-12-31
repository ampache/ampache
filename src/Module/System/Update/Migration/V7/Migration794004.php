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

namespace Ampache\Module\System\Update\Migration\V7;

use Ampache\Module\System\Dba;
use Ampache\Module\System\Update\Migration\AbstractMigration;

/**
 * Fix up Orphan Album Disk objects to be unique and update from tags
 */
final class Migration794004 extends AbstractMigration
{
    protected array $changelog = ['Fix up Orphan Album Disk objects to be unique and update from tags'];
    protected bool $warning    = true;

    public function migrate(): void
    {
        // set the original disk id to be the unique album_disk (if one already doesn't exist)
        // the check reads a derived table, MySQL stops on a direct subquery of `album_disk` (error 1093)
        // IGNORE: the same disk can sit in several catalogs, only the first can take `catalog` = 0 and the rest are merged into it and deleted below
        $this->updateDatabase("UPDATE IGNORE `album_disk` SET `catalog` = 0 WHERE `album_id` IN (SELECT `id` FROM `album` WHERE (`name` = 'Unknown (Orphaned)' OR `name` = ?) AND `catalog` = 0) AND NOT EXISTS (SELECT 1 FROM (SELECT `album_id` FROM `album_disk` WHERE `catalog` = 0) AS `check` WHERE `check`.`album_id` = `album_disk`.`album_id`);", [T_('Unknown (Orphaned)')]);

        // Find duplicate orphans and remove them
        $tables = [
            'object_count',
            'rating',
            'share',
            'tag_map',
            'user_activity',
            'user_flag'
        ];
        $db_results = Dba::read("SELECT `album_disk`.`id`, `album_disk`.`catalog` FROM `album_disk` LEFT JOIN `album` ON `album_disk`.`album_id` = `album`.`id` WHERE (`album`.`name` = 'Unknown (Orphaned)' OR `album`.`name` = ?);", [T_('Unknown (Orphaned)')]);
        $orphan_id  = null;
        $results    = [];
        while ($row = Dba::fetch_assoc($db_results)) {
            if ($row['catalog'] == 0) {
                $orphan_id = (int) $row['id'];
            } else {
                $results[] = (int) $row['id'];
            }
        }

        if (is_int($orphan_id) && $orphan_id > 0) {
            foreach ($results as $album_disk_id) {
                foreach ($tables as $table) {
                    $this->updateDatabase("UPDATE IGNORE `" . $table . "` SET `object_id` = ? WHERE `object_id` = ? AND `object_type` = 'album_disk'", [$orphan_id, $album_disk_id]);
                }
                Dba::write("DELETE FROM `album_disk` WHERE `id` = ?;", [$album_disk_id]);
            }
            if ($results !== []) {
                // drop the albums left without songs, along with their maps
                $this->updateDatabase('DELETE FROM `album_map` WHERE NOT EXISTS (SELECT 1 FROM `song` WHERE `song`.`album` = `album_map`.`album_id`);');
                $this->updateDatabase("DELETE FROM `artist_map` WHERE `object_type` = 'album' AND NOT EXISTS (SELECT 1 FROM `song` WHERE `song`.`album` = `artist_map`.`object_id`);");
                $this->updateDatabase("DELETE FROM `catalog_map` WHERE `object_type` = 'album' AND NOT EXISTS (SELECT 1 FROM `song` WHERE `song`.`album` = `catalog_map`.`object_id`);");
                $this->updateDatabase('DELETE FROM `album` WHERE NOT EXISTS (SELECT 1 FROM `song` WHERE `song`.`album` = `album`.`id`);');
                $this->updateDatabase("REPLACE INTO `update_info` (`key`, `value`) SELECT 'album', COUNT(*) FROM `album`;");
                $this->updateDatabase("REPLACE INTO `update_info` (`key`, `value`) SELECT 'album_disk', COUNT(*) FROM `album_disk`;");
            }
        }
    }
}
