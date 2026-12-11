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
 * Runs a browse through the real `Query::get_objects()` against the test database.
 */
abstract class BrowseDatabaseTestCase extends SearchDatabaseTestCase
{
    /**
     * @param array<string, mixed> $filters
     * @return int[] each id once, or as often as the browse returns it when $unique is false
     */
    protected function browse(string $type, array $filters, bool $unique = true, int $catalog = 0): array
    {
        $query = new Query(0, false);
        $query->set_type($type);
        if ($catalog !== 0) {
            $query->set_catalog($catalog);
        }

        foreach ($filters as $key => $value) {
            $query->set_filter($key, $value);
        }

        $ids = array_map('intval', $query->get_objects());

        return $unique ? array_values(array_unique($ids)) : $ids;
    }
}
