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

use Ampache\Module\System\Update\Migration\AbstractMigration;

/**
 * Allow smartlists as `collection` and `collection_map` members
 */
final class Migration860010 extends AbstractMigration
{
    protected array $changelog = ['Allow `smartlist` in `collection`.`object_type` and `collection_map`.`object_type`, so a collection can hold a smartlist as itself'];

    public function migrate(): void
    {
        $this->updateDatabase("ALTER TABLE `collection` MODIFY COLUMN `object_type` enum('album','album_disk','artist','folder','genre','label','live_stream','playlist','podcast','podcast_episode','smartlist','song','video') CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci DEFAULT NULL;");
        $this->updateDatabase("ALTER TABLE `collection_map` MODIFY COLUMN `object_type` enum('album','album_disk','artist','folder','genre','label','live_stream','playlist','podcast','podcast_episode','smartlist','song','video') CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL;");
    }
}
