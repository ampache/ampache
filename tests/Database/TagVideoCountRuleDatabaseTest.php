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

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The genre `video_count` rule compares the number of videos a genre carries.
 */
class TagVideoCountRuleDatabaseTest extends SearchDatabaseTestCase
{
    /** @var array<string, int> */
    private static array $tags = [];

    /**
     * @return array<string, array{string, string, list<string>}> operator, input, expected labels
     */
    public static function cases(): array
    {
        return [
            'gt' => ['gt', '0', ['few', 'many']],
            'gte' => ['gte', '2', ['few', 'many']],
            'lt' => ['lt', '2', ['none']],
            'lte' => ['lte', '2', ['none', 'few']],
            'equal' => ['equal', '9', ['many']],
            'ne' => ['ne', '2', ['none', 'many']],
        ];
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        foreach (['none' => 0, 'few' => 2, 'many' => 9] as $name => $videos) {
            self::$tags[$name] = self::insert('tag', ['name' => $name, 'is_hidden' => 0, 'video' => $videos]);
        }
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('cases')]
    public function testTheRule(string $operator, string $input, array $expected): void
    {
        $got = $this->search('tag', 'video_count', $operator, $input);

        $this->assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$tags[$label], $expected), $got);
    }
}
