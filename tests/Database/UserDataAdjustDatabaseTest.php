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

use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Repository\UserRepository;
use Psr\Log\NullLogger;

/**
 * A known change moves the stored per-user totals by that amount, and only for the users who see the catalog.
 */
class UserDataAdjustDatabaseTest extends SearchDatabaseTestCase
{
    public function testAnAdjustmentForEveryoneNeverGoesBelowZero(): void
    {
        $first  = self::insert('user', ['username' => 'adj_first']);
        $second = self::insert('user', ['username' => 'adj_second']);
        self::insert('user_data', ['user' => $first, 'key' => 'share', 'value' => '1']);
        self::insert('user_data', ['user' => $second, 'key' => 'share', 'value' => '0']);

        $this->repository()->adjustUserDataForAll('share', -1);

        self::assertSame(0, $this->stored($first, 'share'));
        self::assertSame(0, $this->stored($second, 'share'));

        $this->repository()->adjustUserDataForAll('share', 3);

        self::assertSame(3, $this->stored($first, 'share'));
    }

    public function testAnAdjustmentReachesOnlyTheUsersWhoseGroupHoldsTheCatalog(): void
    {
        $catalog  = self::insert('catalog', ['name' => 'Adj', 'catalog_type' => 'local', 'rename_pattern' => '', 'sort_pattern' => '', 'enabled' => 1]);
        $other    = self::insert('catalog', ['name' => 'Adj2', 'catalog_type' => 'local', 'rename_pattern' => '', 'sort_pattern' => '', 'enabled' => 1]);
        $seeing   = self::insert('catalog_filter_group', ['name' => 'sees']);
        $blind    = self::insert('catalog_filter_group', ['name' => 'blind']);
        $disabled = self::insert('catalog_filter_group', ['name' => 'off']);
        self::insert('catalog_filter_group_map', ['group_id' => $seeing, 'catalog_id' => $catalog, 'enabled' => 1]);
        self::insert('catalog_filter_group_map', ['group_id' => $blind, 'catalog_id' => $other, 'enabled' => 1]);
        self::insert('catalog_filter_group_map', ['group_id' => $disabled, 'catalog_id' => $catalog, 'enabled' => 0]);

        $users = [];
        foreach (['sees' => $seeing, 'blind' => $blind, 'off' => $disabled] as $name => $group) {
            $users[$name] = self::insert('user', ['username' => 'adj_' . $name, 'catalog_filter_group' => $group]);
            self::insert('user_data', ['user' => $users[$name], 'key' => 'live_stream', 'value' => '2']);
        }

        $this->repository()->adjustUserDataForCatalog('live_stream', -1, $catalog);

        self::assertSame(1, $this->stored($users['sees'], 'live_stream'));
        self::assertSame(2, $this->stored($users['blind'], 'live_stream'));
        self::assertSame(2, $this->stored($users['off'], 'live_stream'), 'a catalog the group has disabled is not theirs');
    }

    private function repository(): UserRepository
    {
        return new UserRepository(new DbaDatabaseConnection(), new NullLogger());
    }

    private function stored(int $user, string $key): int
    {
        return (int) self::$pdo->query(sprintf("SELECT `value` FROM `user_data` WHERE `user` = %d AND `key` = '%s'", $user, $key))->fetchColumn();
    }
}
