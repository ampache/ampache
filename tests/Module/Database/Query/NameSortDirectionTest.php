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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NameSortDirectionTest extends TestCase
{
    /**
     * @return array<string, array{QueryInterface, string}>
     */
    public static function queryProvider(): array
    {
        return [
            'playlist' => [new PlaylistQuery(), 'playlist'],
            'playlist search' => [new PlaylistSearchQuery(), 'playlist'],
            'smartlist' => [new SmartplaylistQuery(), 'search'],
            'collection' => [new CollectionQuery(), 'collection'],
        ];
    }

    #[DataProvider(methodName: 'queryProvider')]
    public function testNameSortCarriesItsDirectionOnTheName(QueryInterface $queryType, string $table): void
    {
        $query = new Query(0, false);

        self::assertSame(
            sprintf('`%1$s`.`name` DESC, `%1$s`.`id` DESC,', $table),
            $queryType->get_sql_sort($query, 'name', 'DESC')
        );
    }
}
