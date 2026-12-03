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
use Ampache\Module\Database\Query\Search;
use Ampache\Repository\CatalogRepositoryInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\PlaylistRepositoryInterface;
use Mockery;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Runs a rule through the real `Search::run()` against the test database.
 */
abstract class SearchDatabaseTestCase extends DatabaseTestCase
{
    /**
     * @return int[]
     */
    protected function search(string $type, string $rule, string $operator, string $input): array
    {
        $user = Mockery::mock(User::class);
        $user->shouldReceive('getId')->andReturn(2);

        $search = new Search(0, $type, $user);

        return Search::run([
            'type' => $type,
            'rule_1' => $rule,
            'rule_1_operator' => $this->operatorIndex($search, $rule, $operator),
            'rule_1_input' => $input,
        ], $user);
    }

    protected function setUp(): void
    {
        AmpConfig::set('album_group', true, true);
        AmpConfig::set('catalog_disable', false, true);
        AmpConfig::set('catalog_filter', false, true);

        $privilegeChecker = Mockery::mock(PrivilegeCheckerInterface::class);
        $privilegeChecker->shouldReceive('check')->andReturnFalse();
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('log')->andReturnNull();
        $dic = Mockery::mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(LoggerInterface::class)->andReturn($logger);
        $dic->shouldReceive('get')->with(PlaylistRepositoryInterface::class)->andReturn(Mockery::mock(PlaylistRepositoryInterface::class)->shouldIgnoreMissing());
        $catalogs = Mockery::mock(CatalogRepositoryInterface::class)->shouldIgnoreMissing();
        $catalogs->shouldReceive('getIds')->andReturn([]);
        $dic->shouldReceive('get')->with(CatalogRepositoryInterface::class)->andReturn($catalogs);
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
