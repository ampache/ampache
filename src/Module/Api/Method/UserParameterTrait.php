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

namespace Ampache\Module\Api\Method;

/**
 * Reading the user a method is asked about, from `filter` or from its `username` alias.
 */
trait UserParameterTrait
{
    /**
     * API8 reads `filter` first, so the id in a REST path wins, and `username` is always a name even when it is all digits.
     *
     * @param array<string, mixed> $input
     * @return null|array{value: string, byName: bool}
     */
    private function userParameter(array $input, int $apiVersion, bool $aliasFirst = false): ?array
    {
        if ($apiVersion === 8) {
            if (isset($input['filter'])) {
                return ['value' => (string) $input['filter'], 'byName' => false];
            }

            return isset($input['username'])
                ? ['value' => (string) $input['username'], 'byName' => true]
                : null;
        }

        $value = ($aliasFirst)
            ? ($input['username'] ?? $input['filter'] ?? null)
            : ($input['filter'] ?? $input['username'] ?? null);

        return ($value === null)
            ? null
            : ['value' => (string) $value, 'byName' => false];
    }
}
