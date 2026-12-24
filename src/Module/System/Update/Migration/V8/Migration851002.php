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
 * Index the start of a song's file path so a search can order by it without sorting the whole library.
 * A server without generated columns skips it, and `admin:updateDatabase` adds the column once the server supports it.
 *
 * @todo Ampache9 must require a server with generated columns (MySQL 5.7.6, MariaDB 10.2.1) and drop the `file` fallback in `Search`
 */
final class Migration851002 extends AbstractMigration
{
    protected array $changelog = ['Add an indexed `song.file_sort` column so song searches sort by file without a filesort'];

    public function getSchemaMigrations(int $build): Traversable
    {
        if ($build < 851002 || !Dba::supports_generated_columns()) {
            return;
        }

        yield 'column song.file_sort' => 'ALTER TABLE `song` ADD COLUMN `file_sort` VARCHAR(255) GENERATED ALWAYS AS (LEFT(`file`, 255)) STORED;';
        yield 'index song.file_sort_IDX' => 'ALTER TABLE `song` ADD KEY `file_sort_IDX` (`file_sort`, `time`);';
    }

    public function migrate(): void
    {
        if (!Dba::supports_generated_columns()) {
            debug_event(self::class, 'This server has no generated columns, so song searches keep ordering by `file`', 3);

            return;
        }

        if (!Dba::has_column('song', 'file_sort')) {
            $this->updateDatabase('ALTER TABLE `song` ADD COLUMN `file_sort` VARCHAR(255) GENERATED ALWAYS AS (LEFT(`file`, 255)) STORED;');
        }

        if (!Dba::has_index('song', 'file_sort_IDX')) {
            $this->updateDatabase('ALTER TABLE `song` ADD KEY `file_sort_IDX` (`file_sort`, `time`);');
        }
    }
}
