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

use Ampache\Module\System\Dba;
use Ampache\Module\System\Update\Migration\AbstractMigration;

final class Migration600052 extends AbstractMigration
{
    protected array $changelog = ['Add unique constraint `playlist_track_UN` on `playlist_data` table'];

    public function migrate(): void
    {
        // the key is dropped first so a replay can renumber without colliding with it
        Dba::write("ALTER TABLE `playlist_data` DROP KEY `playlist_track_UN`;", [], true);

        // delete missing playlist data
        $this->updateDatabase("DELETE FROM `playlist_data` WHERE NOT EXISTS (SELECT 1 FROM `playlist` WHERE `playlist`.`id` = `playlist_data`.`playlist`);");

        // regenerate tracks for playlists holding a duplicate track number
        $db_results = Dba::read('SELECT DISTINCT `playlist` FROM `playlist_data` GROUP BY `playlist`, `track` HAVING COUNT(`playlist`) > 1;');
        while ($row = Dba::fetch_assoc($db_results)) {
            $track   = 0;
            $entries = Dba::read('SELECT `id` FROM `playlist_data` WHERE `playlist` = ? ORDER BY `track`, `id`;', [$row['playlist']]);
            while ($entry = Dba::fetch_assoc($entries)) {
                $this->updateDatabase('UPDATE `playlist_data` SET `track` = ? WHERE `id` = ?;', [++$track, $entry['id']]);
            }
        }

        $sql = 'ALTER TABLE `playlist_data` ADD CONSTRAINT `playlist_track_UN` UNIQUE KEY (`playlist`,`track`);';
        $this->updateDatabase($sql);
    }
}
