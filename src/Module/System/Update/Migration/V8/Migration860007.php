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
 * Give every saved play queue a numeric id, so a queue can be addressed by REST without its client name in the path
 */
final class Migration860007 extends AbstractMigration
{
    protected array $changelog = ['Add the `user_playlist_queue` table, so every play queue has a numeric id'];

    public function getTableMigrations(
        string $collation,
        string $charset,
        string $engine,
        int $build,
    ): Generator {
        yield from parent::getTableMigrations($collation, $charset, $engine, $build);

        if ($build >= 860007) {
            yield 'user_playlist_queue' => $this->tableSql($engine, $charset, $collation);
        }
    }

    public function migrate(): void
    {
        $collation = (AmpConfig::get('database_collation', 'utf8mb4_unicode_ci'));
        $charset   = (AmpConfig::get('database_charset', 'utf8mb4'));
        $engine    = (AmpConfig::get('database_engine', 'InnoDB'));

        $this->updateDatabase($this->tableSql($engine, $charset, $collation));
        $this->updateDatabase('INSERT IGNORE INTO `user_playlist_queue` (`user`, `client`) SELECT DISTINCT `user`, `playqueue_client` FROM `user_playlist`;');
    }

    private function tableSql(string $engine, string $charset, string $collation): string
    {
        return "CREATE TABLE IF NOT EXISTS `user_playlist_queue` (`id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT, `user` int(11) NOT NULL, `client` varchar(255) NOT NULL, PRIMARY KEY (`id`), UNIQUE KEY `user_playlist_queue_user_client_IDX` (`user`, `client`)) ENGINE=$engine DEFAULT CHARSET=$charset COLLATE=$collation;";
    }
}
