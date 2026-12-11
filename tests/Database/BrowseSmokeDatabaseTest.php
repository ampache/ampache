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

use Ampache\Module\Database\Query\Browse;
use Ampache\Module\Database\Query\Query;
use Ampache\Module\System\Dba;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionProperty;

/**
 * Runs every filter and every sort of every browse type, so one the schema rejects fails here.
 * It proves the statement is valid, not that the right rows come back; the other browse tests assert the results.
 */
class BrowseSmokeDatabaseTest extends BrowseDatabaseTestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function typeProvider(): array
    {
        $types = [];
        foreach ((new ReflectionClass(Browse::class))->getReflectionConstant('BROWSE_TYPES')?->getValue() ?? [] as $type) {
            $types[$type] = [$type];
        }

        return $types;
    }

    #[DataProvider('typeProvider')]
    public function testEveryFilterAndSortRuns(string $type): void
    {
        $failed = [];
        $ran    = 0;

        foreach (array_merge([''], Query::get_allowed_filters($type)) as $filter) {
            $query = new Query(0, false);
            $query->set_type($type);
            if ($filter !== '' && !$query->set_filter($filter, ($filter === 'id' && $type !== 'folder') ? ['1'] : '1')) {
                continue;
            }

            ++$ran;
            $this->execute('filter ' . $filter, $query, $failed);
        }

        foreach ($this->sortsOf($type) as $sort) {
            foreach (['ASC', 'DESC'] as $order) {
                $query = new Query(0, false);
                $query->set_type($type);
                $query->set_sort($sort, $order, false);
                ++$ran;
                $this->execute(sprintf('sort %s %s', $sort, $order), $query, $failed);
            }
        }

        self::assertGreaterThan(0, $ran);
        self::assertSame([], $failed);
    }

    /**
     * @param list<string> $failed
     */
    private function execute(string $label, Query $query, array &$failed): void
    {
        (new ReflectionProperty(Dba::class, '_error'))->setValue(null, '');
        try {
            $query->get_objects();
        } catch (\Throwable $error) {
            $failed[] = $label . ': ' . $error->getMessage();

            return;
        }

        if (Dba::error() !== '') {
            $failed[] = $label . ': ' . Dba::error();
        }
    }

    /**
     * @return list<string>
     */
    private function sortsOf(string $type): array
    {
        $query = new Query(0, false);
        $query->set_type($type);
        $property = new ReflectionProperty(Query::class, 'queryType');

        return $property->getValue($query)?->get_sorts() ?? [];
    }
}
