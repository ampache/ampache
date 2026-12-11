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
 * Add `wanted`.`track_min`, `track_max` and `artist_name`, the MusicBrainz details of a release that are asked for once
 */
final class Migration860002 extends AbstractMigration
{
    protected array $changelog = ['Add `wanted`.`track_min`, `wanted`.`track_max` and `wanted`.`artist_name`, so these details of a wanted release are looked up once'];

    public function migrate(): void
    {
        if (!Dba::has_column('wanted', 'track_min')) {
            $this->updateDatabase('ALTER TABLE `wanted` ADD COLUMN `track_min` smallint(5) UNSIGNED DEFAULT NULL;');
        }

        if (!Dba::has_column('wanted', 'track_max')) {
            $this->updateDatabase('ALTER TABLE `wanted` ADD COLUMN `track_max` smallint(5) UNSIGNED DEFAULT NULL;');
        }

        if (!Dba::has_column('wanted', 'artist_name')) {
            $this->updateDatabase('ALTER TABLE `wanted` ADD COLUMN `artist_name` varchar(255) DEFAULT NULL;');
        }

        $this->updateDatabase("UPDATE `wanted` INNER JOIN `artist` ON `artist`.`id` = `wanted`.`artist` SET `wanted`.`artist_name` = `artist`.`name` WHERE `wanted`.`artist_name` IS NULL;");
        $this->updateDatabase("UPDATE `wanted` INNER JOIN `artist` ON `artist`.`mbid` = `wanted`.`artist_mbid` SET `wanted`.`artist_name` = `artist`.`name` WHERE `wanted`.`artist_name` IS NULL;");
        $this->updateDatabase("UPDATE `wanted` INNER JOIN `wanted_download` ON `wanted_download`.`wanted` = `wanted`.`id` SET `wanted`.`artist_name` = `wanted_download`.`artist_name` WHERE `wanted`.`artist_name` IS NULL AND `wanted_download`.`artist_name` != '';");
    }
}
