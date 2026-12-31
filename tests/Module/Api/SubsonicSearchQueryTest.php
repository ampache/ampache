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

namespace Ampache\Module\Api;

use Ampache\MockeryTestCase;

class SubsonicSearchQueryTest extends MockeryTestCase
{
    public function testEmptyQueryHasNoTokens(): void
    {
        $this->assertSame([], SubsonicApiApplication::parseSearchQuery('  '));
    }

    public function testQuotedAndPlusGroupsKeepTheirOperators(): void
    {
        $this->assertSame(
            [['value' => 'mad max', 'operator' => 4], ['value' => 'fury', 'operator' => 2]],
            SubsonicApiApplication::parseSearchQuery('"mad max" fury')
        );
        $this->assertSame(
            [['value' => 'mad max', 'operator' => 0]],
            SubsonicApiApplication::parseSearchQuery('mad+max*')
        );
    }

    public function testSeveralPlainWordsEachMatchAnywhereInTheTitle(): void
    {
        $this->assertSame(
            [
                ['value' => 'mad', 'operator' => 0],
                ['value' => 'max', 'operator' => 0],
                ['value' => 'fury', 'operator' => 0],
            ],
            SubsonicApiApplication::parseSearchQuery('mad max fury')
        );
    }

    public function testSinglePlainWordStaysAPrefixMatch(): void
    {
        $this->assertSame(
            [['value' => 'mad', 'operator' => 2]],
            SubsonicApiApplication::parseSearchQuery('mad')
        );
    }
}
