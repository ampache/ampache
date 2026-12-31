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

namespace Ampache\Module\Database\Query;

use Ampache\MockeryTestCase;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Override;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class UserQueryTest extends MockeryTestCase
{
    private mixed $dic = null;

    // Dba::escape() returns '' without a database, so the searched value may be missing from the filter
    private static function assertFilter(string $expected, string $filter): void
    {
        $pattern = str_replace('bob', '(?:bob)?', preg_quote($expected, '/'));

        self::assertMatchesRegularExpression('/^' . $pattern . '$/', $filter);
    }

    public function testAnAdminSearchesEveryNameField(): void
    {
        $query = $this->query(true);

        self::assertFilter(
            " (`user`.`fullname` LIKE '%bob%' OR `user`.`username` LIKE '%bob%' OR `user`.`email` LIKE '%bob%') AND ",
            new UserQuery()->get_sql_filter($query, 'like', 'bob')
        );

        self::assertStringStartsWith(" `user`.`email` LIKE '%", new UserQuery()->get_sql_filter($query, 'email', 'bob'));
        self::assertSame('`user`.`email` ASC,', new UserQuery()->get_sql_sort($query, 'email', 'ASC'));
    }

    public function testANonAdminCannotSearchOrSortByEmail(): void
    {
        $query = $this->query(false);

        self::assertFilter(
            " (IF(`user`.`fullname_public` = 1, `user`.`fullname`, NULL) LIKE '%bob%' OR `user`.`username` LIKE '%bob%') AND ",
            new UserQuery()->get_sql_filter($query, 'like', 'bob')
        );
        self::assertFilter(
            " (COALESCE(IF(`user`.`fullname_public` = 1, `user`.`fullname`, NULL), '') NOT LIKE '%bob%'"
            . " AND COALESCE(`user`.`username`, '') NOT LIKE '%bob%') AND ",
            new UserQuery()->get_sql_filter($query, 'not_like', 'bob')
        );
        self::assertSame(' FALSE AND ', new UserQuery()->get_sql_filter($query, 'email', 'bob'));
        self::assertSame('', new UserQuery()->get_sql_sort($query, 'email', 'ASC'));
    }

    public function testANonAdminOnlyMatchesAPublicFullName(): void
    {
        $query = $this->query(false);

        self::assertStringContainsString('`fullname_public` = 1', new UserQuery()->get_sql_filter($query, 'fullname', 'bob'));
        self::assertStringContainsString('`fullname_public` = 1', new UserQuery()->get_sql_filter($query, 'starts_with', 'bob'));
        self::assertStringContainsString('`fullname_public` = 1', new UserQuery()->get_sql_sort($query, 'fullname', 'ASC'));
    }

    // with use_auth off, every visitor is user -1 at the default_auth_level, which a rebuilt user -1 is not
    public function testWithoutALoginTheSessionUserDecides(): void
    {
        $privilegeChecker = $this->mock(PrivilegeCheckerInterface::class);
        $privilegeChecker->shouldReceive('check')
            ->with(AccessTypeEnum::INTERFACE, AccessLevelEnum::ADMIN, null)
            ->once()
            ->andReturnTrue();
        $dic = $this->mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(PrivilegeCheckerInterface::class)->andReturn($privilegeChecker);
        $GLOBALS['dic'] = $dic;

        self::assertTrue(UserQuery::isAdmin(-1));
    }

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->dic = $GLOBALS['dic'] ?? null;
    }

    #[Override]
    protected function tearDown(): void
    {
        $GLOBALS['dic'] = $this->dic;

        parent::tearDown();
    }

    private function query(bool $isAdmin): Query
    {
        $privilegeChecker = $this->mock(PrivilegeCheckerInterface::class);
        $privilegeChecker->shouldReceive('check')
            ->with(AccessTypeEnum::INTERFACE, AccessLevelEnum::ADMIN, 7)
            ->andReturn($isAdmin);

        $dic = $this->mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(PrivilegeCheckerInterface::class)->andReturn($privilegeChecker);
        // escaping without a database connection logs the failed connect
        $dic->shouldReceive('get')->with(LoggerInterface::class)->andReturn($this->mock(LoggerInterface::class)->shouldIgnoreMissing());
        $GLOBALS['dic'] = $dic;

        $query          = new Query(0, false);
        $query->user_id = 7;

        return $query;
    }
}
