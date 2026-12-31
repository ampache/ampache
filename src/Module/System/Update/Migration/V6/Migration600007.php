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
 * Fill album_disk table update count tables
 */
final class Migration600007 extends AbstractMigration
{
    protected array $changelog = ['Fill album_disk table update count tables'];

    public function migrate(): void
    {
        $this->updateDatabase("UPDATE `album`, (SELECT COUNT(DISTINCT `album_disk`.`disk`) AS `disk_count`, `album_id` FROM `album_disk` GROUP BY `album_disk`.`album_id`) AS `album_disk` SET `album`.`disk_count` = `album_disk`.`disk_count` WHERE `album`.`disk_count` != `album_disk`.`disk_count` AND `album`.`id` = `album_disk`.`album_id`;");
        $this->updateDatabase("UPDATE `album_disk`, (SELECT COUNT(DISTINCT `album_disk`.`disk`) AS `disk_count`, `album_id` FROM `album_disk` GROUP BY `album_disk`.`album_id`) AS `disk_count` SET `album_disk`.`disk_count` = `disk_count`.`disk_count` WHERE `album_disk`.`disk_count` != `disk_count`.`disk_count` AND `album_disk`.`album_id` = `disk_count`.`album_id`;");
        $this->updateDatabase("UPDATE `album_disk`, (SELECT SUM(`time`) AS `time`, `album`, `disk` FROM `song` GROUP BY `album`, `disk`) AS `song` SET `album_disk`.`time` = `song`.`time` WHERE (`album_disk`.`time` != `song`.`time` OR `album_disk`.`time` IS NULL) AND `album_disk`.`album_id` = `song`.`album` AND `album_disk`.`disk` = `song`.`disk`;");
        $this->updateDatabase("UPDATE `album_disk`, (SELECT COUNT(DISTINCT `id`) AS `song_count`, `album`, `disk` FROM `song` GROUP BY `album`, `disk`) AS `song` SET `album_disk`.`song_count` = `song`.`song_count` WHERE `album_disk`.`song_count` != `song`.`song_count` AND `album_disk`.`album_id` = `song`.`album` AND `album_disk`.`disk` = `song`.`disk`;");
        $this->updateDatabase("UPDATE `album_disk`, (SELECT SUM(`song`.`total_count`) AS `total_count`, `album_disk`.`id` AS `object_id` FROM `song` LEFT JOIN `album_disk` ON `album_disk`.`album_id` = `song`.`album` AND `album_disk`.`disk` = `song`.`disk` GROUP BY `album_disk`.`id`) AS `object_count` SET `album_disk`.`total_count` = `object_count`.`total_count` WHERE `album_disk`.`total_count` != `object_count`.`total_count` AND `album_disk`.`id` = `object_count`.`object_id`;");

        // now that the data is in it can update counts, with literal SQL as later columns and tables must not be named
        $this->updateDatabase("UPDATE `album`, (SELECT SUM(`time`) AS `time`, `album` FROM `song` GROUP BY `album`) AS `song` SET `album`.`time` = `song`.`time` WHERE `album`.`id` = `song`.`album`;");
        $this->updateDatabase("UPDATE `album`, (SELECT MIN(`addition_time`) AS `addition_time`, `album` FROM `song` GROUP BY `album`) AS `song` SET `album`.`addition_time` = `song`.`addition_time` WHERE `album`.`id` = `song`.`album`;");
        $this->updateDatabase("UPDATE `album` SET `total_count` = (SELECT COUNT(*) FROM `object_count` WHERE `object_count`.`object_type` = 'album' AND `object_count`.`count_type` = 'stream' AND `object_count`.`object_id` = `album`.`id`);");
        $this->updateDatabase("UPDATE `album` SET `song_count` = (SELECT COUNT(*) FROM `song` INNER JOIN `catalog` ON `catalog`.`id` = `song`.`catalog` WHERE `catalog`.`enabled` = '1' AND `song`.`enabled` = 1 AND `song`.`album` = `album`.`id`);");
        $this->updateDatabase("UPDATE `album` SET `artist_count` = (SELECT COUNT(DISTINCT `object_id`) FROM `album_map` WHERE `album_map`.`object_type` = 'album' AND `album_map`.`album_id` = `album`.`id`);");
        $this->updateDatabase("UPDATE `album` SET `song_artist_count` = (SELECT COUNT(DISTINCT `object_id`) FROM `album_map` WHERE `album_map`.`object_type` = 'song' AND `album_map`.`album_id` = `album`.`id`);");
        $this->updateDatabase("UPDATE `artist`, (SELECT SUM(`song`.`time`) AS `time`, `artist_map`.`artist_id` FROM `song` INNER JOIN `artist_map` ON `song`.`id` = `artist_map`.`object_id` AND `artist_map`.`object_type` = 'song' GROUP BY `artist_map`.`artist_id`) AS `song` SET `artist`.`time` = `song`.`time` WHERE `artist`.`id` = `song`.`artist_id`;");
        $this->updateDatabase("UPDATE `artist` SET `total_count` = (SELECT COUNT(*) FROM `object_count` WHERE `object_count`.`object_type` = 'artist' AND `object_count`.`count_type` = 'stream' AND `object_count`.`object_id` = `artist`.`id`);");
        $this->updateDatabase("UPDATE `artist` SET `album_count` = (SELECT COUNT(DISTINCT `album`.`id`) FROM `artist_map` INNER JOIN `album` ON `album`.`id` = `artist_map`.`object_id` INNER JOIN `catalog` ON `catalog`.`id` = `album`.`catalog` WHERE `catalog`.`enabled` = '1' AND `artist_map`.`object_type` = 'album' AND `artist_map`.`artist_id` = `artist`.`id`);");
        $this->updateDatabase("UPDATE `artist` SET `album_group_count` = (SELECT COUNT(DISTINCT `album_disk`.`id`) FROM `artist_map` INNER JOIN `album_disk` ON `album_disk`.`album_id` = `artist_map`.`object_id` INNER JOIN `album` ON `album`.`id` = `album_disk`.`album_id` INNER JOIN `catalog` ON `catalog`.`id` = `album`.`catalog` WHERE `catalog`.`enabled` = '1' AND `artist_map`.`object_type` = 'album' AND `artist_map`.`artist_id` = `artist`.`id`);");
        $this->updateDatabase("UPDATE `artist` SET `song_count` = (SELECT COUNT(DISTINCT `song`.`id`) FROM `artist_map` INNER JOIN `song` ON `song`.`id` = `artist_map`.`object_id` INNER JOIN `catalog` ON `catalog`.`id` = `song`.`catalog` WHERE `catalog`.`enabled` = '1' AND `song`.`enabled` = 1 AND `artist_map`.`object_type` = 'song' AND `artist_map`.`artist_id` = `artist`.`id`);");
    }
}
