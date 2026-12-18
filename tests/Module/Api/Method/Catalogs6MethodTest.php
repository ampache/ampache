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

namespace Ampache\Module\Api\Method\Api6;

use Ampache\Module\Api\Api6;
use Ampache\Repository\Model\Browse;
use Ampache\Repository\Model\User;
use PHPUnit\Framework\TestCase;

class Catalogs6MethodTest extends TestCase
{
    private ?Browse $previousBrowse;

    protected function setUp(): void
    {
        $this->previousBrowse = Api6::$browse;
    }

    protected function tearDown(): void
    {
        Api6::$browse = $this->previousBrowse;
    }

    public function testCatalogsAppliesTheRequestedSort(): void
    {
        $user = $this->createMock(User::class);

        $browse = $this->createMock(Browse::class);
        $browse->expects(static::once())
            ->method('set_sort_order')
            ->with('catalog_type,DESC', ['name', 'ASC']);
        $browse->expects(static::once())
            ->method('get_objects')
            ->willReturn([]);
        Api6::$browse = $browse;

        ob_start();
        Catalogs6Method::catalogs(['sort' => 'catalog_type,DESC', 'api_format' => 'json', 'auth' => 'some-auth'], $user);
        ob_end_clean();
    }

    public function testCatalogsKeepsTheDefaultOrderWithoutASort(): void
    {
        $user = $this->createMock(User::class);

        $browse = $this->createMock(Browse::class);
        $browse->expects(static::never())->method('set_sort_order');
        $browse->expects(static::once())->method('get_objects')->willReturn([]);
        Api6::$browse = $browse;

        ob_start();
        Catalogs6Method::catalogs(['api_format' => 'json', 'auth' => 'some-auth'], $user);
        ob_end_clean();
    }
}
