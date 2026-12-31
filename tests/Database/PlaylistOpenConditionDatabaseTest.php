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

namespace Ampache\Database;

use Ampache\Module\Database\Query\Query;

/**
 * An api condition cannot swap the viewer a playlist list is opened as.
 */
class PlaylistOpenConditionDatabaseTest extends BrowseDatabaseTestCase
{
    private int $mine;
    private int $public;
    private int $theirsPrivate;

    public function testAConditionCannotOpenTheListsOfAnotherUser(): void
    {
        self::assertSame([$this->public, $this->mine], $this->browseAs(2, 'playlist_open,3'));
    }

    public function testAConditionStillNarrowsByOwner(): void
    {
        self::assertSame([$this->mine], $this->browseAs(2, 'playlist_user,2'));
    }

    protected function setUp(): void
    {
        parent::setUp();

        self::$pdo->exec('DELETE FROM `playlist`');
        $this->public        = self::insert('playlist', ['name' => 'Public', 'user' => 3, 'type' => 'public']);
        $this->mine          = self::insert('playlist', ['name' => 'Mine', 'user' => 2, 'type' => 'private']);
        $this->theirsPrivate = self::insert('playlist', ['name' => 'Theirs', 'user' => 3, 'type' => 'private']);
    }

    /**
     * @return int[]
     */
    private function browseAs(int $userId, string $conditions): array
    {
        $query = new Query(0, false);
        $query->set_type('playlist');
        $query->user_id = $userId;
        $query->set_filter('playlist_open', $userId);
        $query->set_conditions($conditions);
        $query->set_sort('id', 'ASC');

        return array_map('intval', $query->get_objects());
    }
}
