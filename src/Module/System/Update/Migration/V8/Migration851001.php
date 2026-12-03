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
 * Look up the items of a tag by tag id, which the object-first unique key cannot do
 */
final class Migration851001 extends AbstractMigration
{
    protected array $changelog = ['Add an index on `tag_map` to find the items of a genre or mood without scanning the table'];

    public function getSchemaMigrations(int $build): Traversable
    {
        if ($build < 851001) {
            return;
        }

        yield 'index tag_map.tag_object_IDX' => 'ALTER TABLE `tag_map` ADD KEY `tag_object_IDX` (`tag_id`, `object_type`, `object_id`);';
    }

    public function migrate(): void
    {
        if (!Dba::has_index('tag_map', 'tag_object_IDX')) {
            $this->updateDatabase('ALTER TABLE `tag_map` ADD KEY `tag_object_IDX` (`tag_id`, `object_type`, `object_id`);');
        }
    }
}
