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

use Ampache\Config\AmpConfig;
use Ampache\DatabaseTestCase;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\Database\DatabaseConnectionInterface;
use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Module\Database\Query\Search;
use Ampache\Module\Database\RandomIdSampler;
use Ampache\Module\Database\RandomIdSamplerInterface;
use Ampache\Repository\CatalogRepositoryInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\PlaylistRepositoryInterface;
use Ampache\Repository\TmpBrowseRepositoryInterface;
use Ampache\Repository\UserRepositoryInterface;
use Mockery;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Runs a rule through the real `Search::run()` against the test database.
 */
abstract class SearchDatabaseTestCase extends DatabaseTestCase
{
    // whether the searching user passes the admin check
    protected bool $admin = false;

    /**
     * @return int[]
     */
    protected function search(string $type, string $rule, string $operator, string $input): array
    {
        return $this->searchRules($type, [[$rule, $operator, $input]]);
    }

    /**
     * @param list<array{0: string, 1: string, 2: string, 3?: int, 4?: string}> $rules rule, operator name, input, an optional group id and an optional subtype
     * @param array<int, string> $groupOperators 'and' or 'or' by group id
     * @return int[]
     */
    protected function searchRules(string $type, array $rules, string $logic = 'and', array $groupOperators = []): array
    {
        $user = Mockery::mock(User::class);
        $user->shouldReceive('getId')->andReturn(2);

        $search = new Search(0, $type, $user);
        $data   = ['type' => $type, 'operator' => $logic];
        foreach ($rules as $index => $rule) {
            $number = $index + 1;

            $data['rule_' . $number]               = $rule[0];
            $data['rule_' . $number . '_operator'] = $this->operatorIndex($search, $rule[0], $rule[1]);
            $data['rule_' . $number . '_input']    = $rule[2];
            if (isset($rule[3])) {
                $data['rule_' . $number . '_group'] = $rule[3];
            }

            if (isset($rule[4])) {
                $data['rule_' . $number . '_subtype'] = $rule[4];
            }
        }

        foreach ($groupOperators as $group => $operator) {
            $data['group_' . $group . '_operator'] = $operator;
        }

        return Search::run($data, $user);
    }

    protected function setUp(): void
    {
        AmpConfig::set('album_group', true, true);
        AmpConfig::set('catalog_disable', false, true);
        AmpConfig::set('catalog_filter', false, true);

        $privilegeChecker = Mockery::mock(PrivilegeCheckerInterface::class);
        $privilegeChecker->shouldReceive('check')->andReturnUsing(fn(): bool => $this->admin);
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('log')->andReturnNull();
        $dic = Mockery::mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(LoggerInterface::class)->andReturn($logger);
        $dic->shouldReceive('get')->with(PlaylistRepositoryInterface::class)->andReturn(Mockery::mock(PlaylistRepositoryInterface::class)->shouldIgnoreMissing());
        $catalogs = Mockery::mock(CatalogRepositoryInterface::class)->shouldIgnoreMissing();
        $catalogs->shouldReceive('getIds')->andReturn([]);
        $dic->shouldReceive('get')->with(CatalogRepositoryInterface::class)->andReturn($catalogs);
        $dic->shouldReceive('get')->with(TmpBrowseRepositoryInterface::class)->andReturn(Mockery::mock(TmpBrowseRepositoryInterface::class)->shouldIgnoreMissing());
        $users = Mockery::mock(UserRepositoryInterface::class)->shouldIgnoreMissing();
        $users->shouldReceive('getValidArray')->andReturn([]);
        $dic->shouldReceive('get')->with(UserRepositoryInterface::class)->andReturn($users);
        $dic->shouldReceive('get')->with(DatabaseConnectionInterface::class)->andReturn(new DbaDatabaseConnection());
        $dic->shouldReceive('get')->with(RandomIdSamplerInterface::class)->andReturn(new RandomIdSampler(new DbaDatabaseConnection()));
        $dic->shouldReceive('get')->andReturn($privilegeChecker);
        $GLOBALS['dic'] = $dic;
    }

    private function operatorIndex(Search $search, string $rule, string $name): int
    {
        $type = $search->get_rule_type_by_name($rule);
        foreach ($search->get_basetypes()[$type] as $index => $operator) {
            if ($operator['name'] === $name) {
                return $index;
            }
        }

        $this->fail(sprintf('no "%s" operator on the %s rule', $name, $rule));
    }
}
