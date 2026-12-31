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

use Ampache\Config\AmpConfig;
use Ampache\Module\System\Update\Migration\AbstractMigration;

/**
 * Update user server and user counts now that the scaling has changed
 */
final class Migration600037 extends AbstractMigration
{
    protected array $changelog = ['Update user server and user counts now that the scaling has changed'];

    public function migrate(): void
    {
        // update server total counts
        $enabled = (AmpConfig::get_bool('catalog_disable')) ? " WHERE `enabled` = '1'" : '';
        $media   = [];
        foreach (['song', 'video', 'podcast_episode'] as $table) {
            $this->updateDatabase("REPLACE INTO `update_info` (`key`, `value`) SELECT '$table', COUNT(`id`) FROM `$table`$enabled;");
            $media[] = "SELECT `time`, `size` FROM `$table`$enabled";
        }

        $union = implode(' UNION ALL ', $media);
        $this->updateDatabase("REPLACE INTO `update_info` (`key`, `value`) SELECT 'items', COUNT(*) FROM ($union) AS `media`;");
        $this->updateDatabase("REPLACE INTO `update_info` (`key`, `value`) SELECT 'time', IFNULL(SUM(`time`), 0) FROM ($union) AS `media`;");
        $this->updateDatabase("REPLACE INTO `update_info` (`key`, `value`) SELECT 'size', FLOOR(IFNULL(SUM(`size`), 0)/1024/1024) FROM ($union) AS `media`;");
        $this->updateDatabase("REPLACE INTO `user_data` (`user`, `key`, `value`) SELECT `user`.`id`, `update_info`.`key`, `update_info`.`value` FROM `user`, `update_info` WHERE `update_info`.`key` IN ('song', 'video', 'podcast_episode', 'items', 'time', 'size');");
    }
}
