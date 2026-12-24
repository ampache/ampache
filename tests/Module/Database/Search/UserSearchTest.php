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

namespace Ampache\Module\Database\Search;

use Ampache\MockeryTestCase;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\Database\Query\Search;
use Ampache\Repository\Model\User;
use Override;
use Psr\Container\ContainerInterface;

class UserSearchTest extends MockeryTestCase
{
    private mixed $dic = null;

    // an email rule finds no account for a non-admin, rather than leaving the other rules to keep them all
    public function testANonAdminCannotSearchByEmailOrPrivateFullName(): void
    {
        $result = $this->ruleSql([
            ['name', 'contain', 'bob'],
            ['email', 'contain', 'example.com'],
            ['fullname', 'contain', 'Jane'],
        ], 'and', false);

        $this->assertSame(
            "(COALESCE(IF(`user`.`fullname_public` = 1, `user`.`fullname`, NULL), '') LIKE ? OR COALESCE(`user`.`username`, '') LIKE ?)"
            . " AND FALSE AND COALESCE(IF(`user`.`fullname_public` = 1, `user`.`fullname`, NULL), '') LIKE ?",
            $result['where_sql']
        );
        $this->assertSame(['%bob%', '%bob%', '%Jane%'], $result['parameters']);
    }

    /**
     * `?` placeholder order must match parameter order across two groups, not rule-definition order
     */
    public function testParameterOrderMatchesAcrossGroups(): void
    {
        $result = $this->ruleSql([
            [
                'group_operator' => 'or',
                'rules' => [
                    ['username', 'contain', 'admin'],
                    ['email', 'contain', 'example.com'],
                ],
            ],
            ['fullname', 'equal', 'Jane Doe'],
        ]);

        $this->assertSame(['%admin%', '%example.com%', 'Jane Doe'], $result['parameters']);
    }

    // a rule that does nothing for a non-admin is not offered to one either
    public function testTheEmailRuleIsOfferedOnlyToAnAdmin(): void
    {
        self::assertContains('email', array_column($this->searchAs(true)->get_rule_types(), 'name'));
        self::assertNotContains('email', array_column($this->searchAs(false)->get_rule_types(), 'name'));
    }

    /**
     * an OR'd group combined with an ungrouped rule parenthesizes only the group, and joins the two
     * with the search's own top-level operator
     */
    public function testTwoGroupsCombineWithParensAndOuterOperator(): void
    {
        $result = $this->ruleSql([
            [
                'group_operator' => 'or',
                'rules' => [
                    ['username', 'contain', 'admin'],
                    ['email', 'contain', 'example.com'],
                ],
            ],
            ['fullname', 'equal', 'Jane Doe'],
        ]);

        $this->assertSame(
            "(`user`.`username` LIKE ? OR COALESCE(`user`.`email`, '') LIKE ?) AND COALESCE(`user`.`fullname`, '') = ?",
            $result['where_sql']
        );
    }

    /**
     * a rule list with no group wrapper at all must still produce today's single flat implode,
     * with no parentheses added anywhere
     */
    public function testUngroupedRulesProduceAFlatImplode(): void
    {
        $result = $this->ruleSql([
            ['username', 'contain', 'admin'],
            ['fullname', 'equal', 'Jane Doe'],
        ]);

        $this->assertSame(
            "`user`.`username` LIKE ? AND COALESCE(`user`.`fullname`, '') = ?",
            $result['where_sql']
        );
        $this->assertSame(['%admin%', 'Jane Doe'], $result['parameters']);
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

    /**
     * @param list<array<int, mixed>|array{group_operator: string, rules: list<array<int, mixed>>}> $rules
     * @return array{where_sql: string, parameters: array<int, mixed>}
     */
    private function ruleSql(array $rules, string $logicOperator = 'and', bool $isAdmin = true): array
    {
        $search                 = $this->searchAs($isAdmin);
        $search->logic_operator = $logicOperator;
        $search->rules          = $rules;

        $result = new UserSearch()->getSql($search);

        return [
            'where_sql' => $result['where_sql'],
            'parameters' => $result['parameters'],
        ];
    }

    private function searchAs(bool $isAdmin): Search
    {
        $user = $this->mock(User::class);
        $user->shouldReceive('getId')->andReturn(2);

        $privilegeChecker = $this->mock(PrivilegeCheckerInterface::class);
        $privilegeChecker->shouldReceive('check')
            ->with(AccessTypeEnum::INTERFACE, AccessLevelEnum::ADMIN, 2)
            ->andReturn($isAdmin);

        $dic = $this->mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(PrivilegeCheckerInterface::class)->andReturn($privilegeChecker);
        $GLOBALS['dic'] = $dic;

        return new Search(0, 'user', $user);
    }
}
