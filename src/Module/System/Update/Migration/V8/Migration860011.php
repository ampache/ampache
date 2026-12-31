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
 * Index `playlist_data` by object and by position, so finding the playlists of a song or reading one in order no
 * longer goes through the whole table
 */
final class Migration860011 extends AbstractMigration
{
    protected array $changelog = ['Add `playlist_data` indexes by `object_type` and `object_id` and by `playlist` and `track`, so the artist page playlists tab, playlists and their generated art load faster'];

    public function getSchemaMigrations(int $build): Traversable
    {
        if ($build < 860011) {
            return;
        }

        yield 'index playlist_data.object_type_id_IDX' => 'ALTER TABLE `playlist_data` ADD KEY `object_type_id_IDX` (`object_type`, `object_id`);';
        yield 'index playlist_data.playlist_track_IDX' => 'ALTER TABLE `playlist_data` ADD KEY `playlist_track_IDX` (`playlist`, `track`);';
    }

    public function migrate(): void
    {
        if (!Dba::has_index('playlist_data', 'object_type_id_IDX')) {
            $this->updateDatabase('ALTER TABLE `playlist_data` ADD KEY `object_type_id_IDX` (`object_type`, `object_id`);');
        }

        if (!Dba::has_index('playlist_data', 'playlist_track_IDX')) {
            $this->updateDatabase('ALTER TABLE `playlist_data` ADD KEY `playlist_track_IDX` (`playlist`, `track`);');
        }
    }
}
