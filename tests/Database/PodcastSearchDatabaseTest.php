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
 * A negative podcast episode operator must not return a podcast because one of its episodes does not match.
 */
class PodcastSearchDatabaseTest extends SearchDatabaseTestCase
{
    /** @var array<int, string> podcast labels by id */
    private static array $ids = [];

    /**
     * @return array<string, array{string, string, string, string[]}> rule, operator, input, expected labels
     */
    public static function rules(): array
    {
        return [
            'episode title contains' => ['podcast_episode', 'contain', 'Alpha', ['mixed', 'alpha']],
            'episode title not contains' => ['podcast_episode', 'notcontain', 'Alpha', ['beta', 'empty']],
            'episode title not equal' => ['podcast_episode', 'not equal', 'Alpha One', ['alpha', 'beta', 'empty']],
            'episode title not regexp' => ['podcast_episode', 'notregexp', 'Alpha', ['beta', 'empty']],
            'episode title not sounds' => ['podcast_episode', 'notsounds', 'Alpha One', ['alpha', 'beta', 'empty']],
            'episode file not contains' => ['file', 'notcontain', 'a', ['beta', 'empty']],
        ];
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        $layout  = [
            'mixed' => [['Alpha One', 'a1'], ['Beta One', 'b1']],
            'alpha' => [['Alpha Two', 'a2']],
            'beta' => [['Beta Two', 'b2']],
            'empty' => [],
        ];

        foreach ($layout as $label => $episodes) {
            $podcast             = self::insert('podcast', ['title' => $label, 'feed' => 'http://example.com/' . $label, 'catalog' => $catalog]);
            self::$ids[$podcast] = $label;
            foreach ($episodes as [$title, $file]) {
                self::insert('podcast_episode', ['title' => $title, 'file' => '/' . $file, 'podcast' => $podcast, 'catalog' => $catalog, 'guid' => $title . $label, 'state' => 'completed']);
            }
        }
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('rules')]
    public function testNegativeEpisodeRules(string $rule, string $operator, string $input, array $expected): void
    {
        $found = array_values(array_unique(array_map(static fn(int $id): string => self::$ids[$id], $this->search('podcast', $rule, $operator, $input))));

        $this->assertEqualsCanonicalizing($expected, $found);
    }
}
