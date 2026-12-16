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
 * The user browse lists who follows a user and who a user follows, and sorts by the follow.
 */
class UserFollowDatabaseTest extends BrowseDatabaseTestCase
{
    private static int $first;
    private static int $second;
    private static int $third;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$first  = self::insert('user', ['username' => 'follow_a', 'disabled' => 0]);
        self::$second = self::insert('user', ['username' => 'follow_b', 'disabled' => 0]);
        self::$third  = self::insert('user', ['username' => 'follow_c', 'disabled' => 0]);

        // a follows b and c, and c follows a
        self::insert('user_follower', ['user' => self::$first, 'follow_user' => self::$second, 'follow_date' => 100]);
        self::insert('user_follower', ['user' => self::$first, 'follow_user' => self::$third, 'follow_date' => 200]);
        self::insert('user_follower', ['user' => self::$third, 'follow_user' => self::$first, 'follow_date' => 300]);
    }

    public function testFollowDateSortsTheFollowsAndUserFiltersStillApply(): void
    {
        $query = new Query(0, false);
        $query->set_type('user');
        $query->set_filter('followed_by', self::$first);
        $query->set_sort('follow_date', 'DESC');
        self::assertSame([self::$third, self::$second], array_map('intval', $query->get_objects()));

        $query->set_filter('username', 'follow_b');
        self::assertSame([self::$second], array_map('intval', $query->get_objects()));
    }

    public function testFollowedByListsTheAccountsAUserFollows(): void
    {
        self::assertEqualsCanonicalizing([self::$second, self::$third], $this->browse('user', ['followed_by' => self::$first]));
    }

    public function testFollowerOfListsTheAccountsFollowingAUser(): void
    {
        self::assertSame([self::$third], $this->browse('user', ['follower_of' => self::$first]));
        self::assertSame([self::$first], $this->browse('user', ['follower_of' => self::$second]));
    }

    public function testTheOldFollowerFiltersAreAliases(): void
    {
        self::assertSame([self::$third], $this->browse('user', ['follow_user' => self::$first]));
        self::assertEqualsCanonicalizing([self::$second, self::$third], $this->browse('user', ['user' => self::$first]));
    }
}
