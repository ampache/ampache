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
 * The play queue can list a random pick
 */
final class Migration851008 extends AbstractMigration
{
    protected array $changelog = [
        'Allow `random` in `tmp_playlist_data`.`object_type`',
        'Add `tmp_playlist_data`.`random_type` to say what a random item picks from',
    ];

    public function getSchemaMigrations(int $build): Traversable
    {
        if ($build < 851008) {
            return;
        }

        yield 'column tmp_playlist_data.random_type' => 'ALTER TABLE `tmp_playlist_data` ADD COLUMN `random_type` varchar(32) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci DEFAULT NULL;';
    }

    public function migrate(): void
    {
        $this->updateDatabase("ALTER TABLE `tmp_playlist_data` MODIFY COLUMN `object_type` enum('broadcast','democratic','live_stream','podcast_episode','random','song','song_preview','video') CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci DEFAULT NULL;");

        if (!Dba::has_column('tmp_playlist_data', 'random_type')) {
            $this->updateDatabase('ALTER TABLE `tmp_playlist_data` ADD COLUMN `random_type` varchar(32) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci DEFAULT NULL;');
        }
    }
}
