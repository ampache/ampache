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
 * Add `folder`.`time` so the folder API can report each folder's summed duration
 *
 * It is rolled up the same way as `total_count`/`total_skip`, and every catalog scan keeps it current afterwards.
 */
final class Migration810010 extends AbstractMigration
{
    protected array $changelog = ['Add `folder`.`time` to hold the summed duration of everything below it'];

    public function getSchemaMigrations(int $build): Traversable
    {
        if ($build < 810010) {
            return;
        }

        yield 'column folder.time' => "ALTER TABLE `folder` ADD COLUMN `time` bigint(20) unsigned NOT NULL DEFAULT '0';";
    }

    public function migrate(): void
    {
        // A partly-applied migration re-runs from the top, so the column is only added when it is absent.
        if (!Dba::has_column('folder', 'time')) {
            $this->updateDatabase("ALTER TABLE `folder` ADD COLUMN `time` bigint(20) unsigned NOT NULL DEFAULT '0';");
        }

        $this->updateDatabase('UPDATE `folder` SET `object_count` = (SELECT COUNT(*) FROM `folder_map` WHERE `folder_map`.`folder_id` = `folder`.`id`);');
        $this->rollUpCounts();
        $this->updateDatabase("UPDATE `folder` SET `playable` = 1 WHERE `playable` = 0 AND `id` IN (SELECT `folder_id` FROM `folder_map` WHERE `object_type` != 'folder');");
        $this->updateDatabase("UPDATE `folder` SET `playable` = 0 WHERE `playable` = 1 AND `id` NOT IN (SELECT `folder_id` FROM `folder_map` WHERE `object_type` != 'folder' AND `folder_id` IS NOT NULL);");
    }

    /**
     * Sums the plays, skips and time of each folder's media into it and every ancestor its path names
     */
    private function rollUpCounts(): void
    {
        $selects = [];
        foreach (['song', 'video', 'podcast_episode'] as $type) {
            $selects[] = "SELECT `folder_map`.`folder_id`, `$type`.`total_count`, `$type`.`total_skip`, `$type`.`time` FROM `folder_map` INNER JOIN `$type` ON `$type`.`id` = `folder_map`.`object_id` WHERE `folder_map`.`object_type` = '$type'";
        }

        $totals     = [];
        $db_results = Dba::read('SELECT `media`.`folder_id`, `folder`.`path`, SUM(`media`.`total_count`) AS `total_count`, SUM(`media`.`total_skip`) AS `total_skip`, SUM(`media`.`time`) AS `time` FROM (' . implode(' UNION ALL ', $selects) . ') AS `media` INNER JOIN `folder` ON `folder`.`id` = `media`.`folder_id` GROUP BY `media`.`folder_id`, `folder`.`path`;');
        while ($row = Dba::fetch_assoc($db_results)) {
            foreach ([$row['folder_id'], ...array_filter(explode(',', (string) $row['path']))] as $folderId) {
                $totals[(int) $folderId] ??= [0, 0, 0];
                $totals[(int) $folderId][0] += (int) $row['total_count'];
                $totals[(int) $folderId][1] += (int) $row['total_skip'];
                $totals[(int) $folderId][2] += (int) $row['time'];
            }
        }

        $this->updateDatabase('UPDATE `folder` SET `total_count` = 0, `total_skip` = 0, `time` = 0;');
        foreach ($totals as $folderId => [$count, $skip, $time]) {
            $this->updateDatabase('UPDATE `folder` SET `total_count` = ?, `total_skip` = ?, `time` = ? WHERE `id` = ?;', [$count, $skip, $time, $folderId]);
        }
    }
}
