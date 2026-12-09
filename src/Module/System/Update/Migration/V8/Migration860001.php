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

use Ampache\Config\AmpConfig;
use Ampache\Module\System\Update\Migration\AbstractMigration;
use Generator;

/**
 * Create the `wanted_download` table, so a download started for a wanted release can be followed to its end
 */
final class Migration860001 extends AbstractMigration
{
    protected array $changelog = ['Create `wanted_download` table, so a download for a wanted release is tracked until it finishes'];

    public function getTableMigrations(
        string $collation,
        string $charset,
        string $engine,
        int $build,
    ): Generator {
        yield from parent::getTableMigrations($collation, $charset, $engine, $build);

        if ($build >= 860001) {
            yield 'wanted_download' => $this->tableSql($engine, $charset, $collation);
        }
    }

    public function migrate(): void
    {
        $collation = (AmpConfig::get('database_collation', 'utf8mb4_unicode_ci'));
        $charset   = (AmpConfig::get('database_charset', 'utf8mb4'));
        $engine    = (AmpConfig::get('database_engine', 'InnoDB'));

        $this->updateDatabase($this->tableSql($engine, $charset, $collation));
    }

    private function tableSql(string $engine, string $charset, string $collation): string
    {
        // `mbid` shares the charset of `wanted`.`mbid`, so the two compare without a conversion
        return "CREATE TABLE IF NOT EXISTS `wanted_download` (`id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT, `user` int(11) NOT NULL, `wanted` int(11) UNSIGNED DEFAULT NULL, `artist` int(11) DEFAULT NULL, `artist_name` varchar(255) DEFAULT NULL, `mbid` varchar(36) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci DEFAULT NULL, `name` varchar(255) DEFAULT NULL, `state` varchar(16) NOT NULL DEFAULT 'pending', `peer` varchar(255) DEFAULT NULL, `directory` text DEFAULT NULL, `files` mediumtext DEFAULT NULL, `expected` int(11) UNSIGNED NOT NULL DEFAULT 0, `format` varchar(16) DEFAULT NULL, `detail` varchar(255) DEFAULT NULL, `created` int(11) UNSIGNED NOT NULL DEFAULT 0, `updated` int(11) UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (`id`), KEY `wanted_download_state_IDX` (`state`), KEY `wanted_download_mbid_IDX` (`mbid`,`user`)) ENGINE=$engine DEFAULT CHARSET=$charset COLLATE=$collation;";
    }
}
