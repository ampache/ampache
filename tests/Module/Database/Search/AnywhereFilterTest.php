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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AnywhereFilterTest extends TestCase
{
    /**
     * @return array<string, array{string, string, bool}> operator, operator inside the match, negated
     */
    public static function operators(): array
    {
        return [
            'contains' => ['LIKE', 'LIKE', false],
            'is' => ['=', '=', false],
            'regexp' => ['REGEXP', 'REGEXP', false],
            'sounds like' => ['SOUNDS LIKE', 'SOUNDS LIKE', false],
            'does not contain' => ['NOT LIKE', 'LIKE', true],
            'is not' => ['!=', '=', true],
            'does not match regexp' => ['NOT REGEXP', 'REGEXP', true],
            'does not sound like' => ['NOT SOUNDS LIKE', 'SOUNDS LIKE', true],
        ];
    }

    #[DataProvider('operators')]
    public function testANegativeOperatorNegatesTheSetAndMatchesPositively(string $operator, string $inner, bool $negate): void
    {
        $sql = AnywhereFilter::condition($operator);

        $this->assertStringStartsWith('(`song`.`id` IN (', $sql);
        $this->assertStringEndsWith(' IS ' . ($negate ? 'NOT ' : '') . 'TRUE', $sql);
        $this->assertStringNotContainsString('NOT LIKE', $sql);
        $this->assertStringNotContainsString('NOT REGEXP', $sql);
        $this->assertStringNotContainsString('{op}', $sql);
        $this->assertSame(AnywhereFilter::PARAMETER_COUNT, substr_count($sql, ' ' . $inner . ' ?'));
    }
}
