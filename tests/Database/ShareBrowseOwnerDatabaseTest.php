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

use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\Database\Query\Query;
use Mockery;
use Psr\Container\ContainerInterface;

/**
 * A share browse lists the caller's own shares, and only a manager sees the shares of others.
 */
class ShareBrowseOwnerDatabaseTest extends BrowseDatabaseTestCase
{
    private int $mine;
    private int $theirs;

    public function testAManagerBrowsesEveryShare(): void
    {
        $this->managerIs(true);

        self::assertSame([$this->mine, $this->theirs], $this->shares(2));
    }

    public function testAUserBrowsesOnlyTheirOwnShares(): void
    {
        self::assertSame([$this->mine], $this->shares(2));
    }

    protected function setUp(): void
    {
        parent::setUp();

        self::$pdo->exec('DELETE FROM `share`');
        $this->mine   = self::insert('share', ['user' => 2, 'object_type' => 'song', 'object_id' => 1, 'secret' => 'a']);
        $this->theirs = self::insert('share', ['user' => 3, 'object_type' => 'song', 'object_id' => 1, 'secret' => 'b']);
    }

    private function managerIs(bool $manager): void
    {
        $privileges = Mockery::mock(PrivilegeCheckerInterface::class);
        $privileges->shouldReceive('check')->andReturn($manager);
        $previous = $GLOBALS['dic'];
        $dic      = Mockery::mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(PrivilegeCheckerInterface::class)->andReturn($privileges);
        $dic->shouldReceive('get')->andReturnUsing(static fn(string $id): mixed => $previous->get($id));
        $GLOBALS['dic'] = $dic;
    }

    /**
     * @return int[]
     */
    private function shares(int $userId): array
    {
        $query = new Query(0, false);
        $query->set_type('share');
        $query->user_id = $userId;
        $query->set_sort('id', 'ASC');

        return array_map('intval', $query->get_objects());
    }
}
