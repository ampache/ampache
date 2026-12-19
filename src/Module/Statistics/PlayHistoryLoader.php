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

namespace Ampache\Module\Statistics;

use Ampache\Config\AmpConfig;
use Ampache\Module\System\Dba;
use Override;

final readonly class PlayHistoryLoader implements PlayHistoryLoaderInterface
{
    #[Override]
    public function load(array $activityIds): array
    {
        if ($activityIds === []) {
            return [];
        }

        $geolocation = AmpConfig::get_bool('geolocation', false);
        $sql         = "SELECT `object_count`.`id` AS `activity_id`, `object_count`.`object_id`, `object_count`.`user`, `object_count`.`object_type`, `object_count`.`date`, `object_count`.`agent`, `object_count`.`geo_latitude`, `object_count`.`geo_longitude`, `object_count`.`geo_name`, `pref_recent`.`value` AS `user_recent`, `pref_time`.`value` AS `user_time` FROM `object_count` LEFT JOIN `user_preference` AS `pref_recent` ON `pref_recent`.`name`='allow_personal_info_recent' AND `pref_recent`.`user` = `object_count`.`user` AND `pref_recent`.`value`='1' LEFT JOIN `user_preference` AS `pref_time` ON `pref_time`.`name`='allow_personal_info_time' AND `pref_time`.`user` = `object_count`.`user` AND `pref_time`.`value`='1' WHERE `object_count`.`id` IN (" . implode(', ', array_map(intval(...), $activityIds)) . ");";

        $byId       = [];
        $db_results = Dba::read($sql);
        while ($row = Dba::fetch_assoc($db_results)) {
            if (
                $geolocation
                && empty($row['geo_name'])
                && (float) $row['geo_latitude'] !== 0.0
                && (float) $row['geo_longitude'] !== 0.0
            ) {
                $row['geo_name'] = Stats::get_cached_place_name((float) $row['geo_latitude'], (float) $row['geo_longitude']);
            }

            $byId[(int) $row['activity_id']] = [
                'object_id' => (int) $row['object_id'],
                'user' => (int) $row['user'],
                'object_type' => (string) $row['object_type'],
                'date' => (int) $row['date'],
                'agent' => (string) $row['agent'],
                'geo_latitude' => $row['geo_latitude'] ?? null,
                'geo_longitude' => $row['geo_longitude'] ?? null,
                'geo_name' => $row['geo_name'] ?? null,
                'user_recent' => (int) $row['user_recent'],
                'user_time' => (int) $row['user_time'],
                'activity_id' => (int) $row['activity_id'],
            ];
        }

        $rows = [];
        foreach ($activityIds as $id) {
            if (isset($byId[$id])) {
                $rows[] = $byId[$id];
            }
        }

        return $rows;
    }
}
