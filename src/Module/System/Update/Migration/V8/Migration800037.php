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
 * Index the columns the newest lists are sorted by.
 */
final class Migration800037 extends AbstractMigration
{
    protected array $changelog = [
        'Add an index on `album`.`addition_time` and `artist`.`addition_time` so the newest lists can stop at the rows they show',
    ];

    public function getSchemaMigrations(int $build): Traversable
    {
        if ($build < 800037) {
            return;
        }

        yield 'index album.addition_time' => 'ALTER TABLE `album` ADD KEY `addition_time` (`addition_time`);';
        yield 'index artist.addition_time' => 'ALTER TABLE `artist` ADD KEY `addition_time` (`addition_time`);';
    }

    public function migrate(): void
    {
        $indexes = [
            ['album', 'addition_time'],
            ['artist', 'addition_time'],
        ];

        foreach ($indexes as [$table, $column]) {
            if (!Dba::has_index($table, $column)) {
                $this->updateDatabase(sprintf('ALTER TABLE `%s` ADD KEY `%s` (`%s`);', $table, $column, $column));
            }
        }
    }
}
