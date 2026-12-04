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
 * The folder path, parent, `playable` and favorite rules: a negative operator also lists the folders with no parent
 * or no path, and a parent rule finds the children of the folder it names.
 */
class FolderRuleDatabaseTest extends SearchDatabaseTestCase
{
    /** @var array<string, int> */
    private static array $folders = [];

    /**
     * @return array<string, array{string, string, string, list<string>}> rule, operator, input, expected labels
     */
    public static function cases(): array
    {
        return [
            'path contain' => ['path', 'contain', 'music/a', ['a', 'c']],
            'path not contain' => ['path', 'notcontain', 'music/a', ['root', 'b', 'nopath']],
            'path equal' => ['path', 'equal', '/music', ['root']],
            'path not equal' => ['path', 'not equal', '/music', ['a', 'b', 'c', 'nopath']],
            'parent_name equal' => ['parent_name', 'equal', 'root', ['a', 'b']],
            'parent_name not equal' => ['parent_name', 'not equal', 'root', ['root', 'c', 'nopath']],
            'parent_path equal' => ['parent_path', 'equal', '/music/a', ['c']],
            'parent_path not contain' => ['parent_path', 'notcontain', 'music/a', ['root', 'a', 'b', 'nopath']],
            'parent_id equal' => ['parent_id', 'equal', 'ROOT', ['a', 'b']],
            'parent_id not equal' => ['parent_id', 'ne', 'ROOT', ['root', 'c', 'nopath']],
            'playable true' => ['playable', 'true', '1', ['a', 'b']],
            'playable false' => ['playable', 'false', '0', ['root', 'c', 'nopath']],
            'my_flagged_folder true' => ['my_flagged_folder', 'true', '1', ['a']],
            'my_flagged_folder false' => ['my_flagged_folder', 'false', '0', ['root', 'b', 'c', 'nopath']],
        ];
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $catalog = self::insert('catalog', ['name' => 'test', 'catalog_type' => 'local', 'enabled' => 1]);
        // label => parent label, name, path_name, playable, favorite
        $folders = [
            'root' => [null, 'root', '/music', 0, false],
            'a' => ['root', 'a', '/music/a', 1, true],
            'b' => ['root', 'b', '/music/b', 1, false],
            'c' => ['a', 'c', '/music/a/c', 0, false],
            'nopath' => [null, null, null, 0, false],
        ];
        foreach ($folders as $label => [$parent, $name, $path, $playable, $favorite]) {
            self::$folders[$label] = self::insert('folder', ['name' => $name, 'catalog' => $catalog, 'parent' => ($parent === null) ? null : self::$folders[$parent], 'path' => $path, 'path_name' => $path, 'playable' => $playable]);
            if ($favorite) {
                self::insert('user_flag', ['user' => 2, 'object_id' => self::$folders[$label], 'object_type' => 'folder', 'date' => time()]);
            }
        }

        self::insert('user_flag', ['user' => 99, 'object_id' => self::$folders['b'], 'object_type' => 'folder', 'date' => time()]);
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('cases')]
    public function testTheRule(string $rule, string $operator, string $input, array $expected): void
    {
        $input = ($input === 'ROOT') ? (string) self::$folders['root'] : $input;
        $got   = $this->search('folder', $rule, $operator, $input);

        self::assertSame(count($got), count(array_unique($got)), 'a folder is listed once');
        $this->assertEqualsCanonicalizing(array_map(static fn(string $label): int => self::$folders[$label], $expected), $got);
    }
}
