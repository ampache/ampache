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

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A negative filter on the admin user list keeps only the accounts where no name field matches, NULL included.
 */
class UserNegativeFilterDatabaseTest extends BrowseDatabaseTestCase
{
    /** @var array<string, int> */
    private static array $users = [];

    /**
     * @return array<string, array{0: string, 1: string, 2: list<string>}>
     */
    public static function filters(): array
    {
        return [
            'not_like' => ['not_like', 'ma', ['bob']],
            'not_starts_with' => ['not_starts_with', 'ma', ['bob', 'carol']],
            'regex_not_match' => ['regex_not_match', 'stone$', ['alice', 'carol']],
        ];
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$users = [
            'alice' => self::insert('user', ['username' => 'alice', 'fullname' => 'Alice Martin', 'email' => 'martin@gmail.com', 'access' => 25]),
            'bob' => self::insert('user', ['username' => 'bob', 'fullname' => 'Bob Stone', 'email' => null, 'access' => 25]),
            'carol' => self::insert('user', ['username' => 'carol', 'fullname' => null, 'email' => 'carol@mail.org', 'access' => 25]),
        ];
    }

    // an email filter a non-admin may not apply finds no account instead of listing every account
    public function testANonAdminEmailFilterFindsNoAccount(): void
    {
        $ids = $this->browse('user', ['email' => 'gmail']);

        self::assertSame([], array_values(array_intersect(self::$users, $ids)));
    }

    // a private full name is not read for a non-admin, so it cannot drop the account from a negative filter
    public function testANonAdminNegativeFilterKeepsAPrivateFullNameMatch(): void
    {
        $ids = $this->browse('user', ['not_like' => 'stone']);

        self::assertContains(self::$users['bob'], $ids);
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('filters')]
    public function testOnlyAccountsWithNoMatchingFieldAreKept(string $filter, string $value, array $expected): void
    {
        // email and private full names are only searched for an admin, which the admin user list is
        $this->admin = true;

        $ids  = $this->browse('user', [$filter => $value]);
        $kept = array_keys(array_filter(self::$users, static fn(int $id): bool => in_array($id, $ids, true)));

        self::assertSame($expected, $kept);
    }
}
