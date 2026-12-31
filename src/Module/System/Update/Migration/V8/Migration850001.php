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
 * Record where each song's lyrics came from, so a rescan stops replacing lyrics a user set or a plugin found
 */
final class Migration850001 extends AbstractMigration
{
    protected array $changelog = [
        'Add `song_data`.`lyrics_source` (`file`, `plugin` or `user`); existing lyrics are marked as read from the file',
    ];

    public function getSchemaMigrations(int $build): Traversable
    {
        if ($build < 850001) {
            return;
        }

        yield 'column song_data.lyrics_source' => "ALTER TABLE `song_data` ADD COLUMN `lyrics_source` enum('file','plugin','user') DEFAULT NULL AFTER `lyrics`;";
    }

    public function migrate(): void
    {
        if (!Dba::has_column('song_data', 'lyrics_source')) {
            $this->updateDatabase("ALTER TABLE `song_data` ADD COLUMN `lyrics_source` enum('file','plugin','user') DEFAULT NULL AFTER `lyrics`;");
        }

        $this->updateDatabase("UPDATE `song_data` SET `lyrics_source` = 'file' WHERE `lyrics` IS NOT NULL AND `lyrics_source` IS NULL;");
    }
}
