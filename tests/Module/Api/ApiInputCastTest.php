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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Every value in a method's `$input` arrives as a string, whatever its docblock says, and the files are strict_types.
 *
 * A raw `$input` value handed to an int-typed constructor or setter throws, the handler turns that into a generic
 * error, and the client sees `Invalid Request` (API3/API4) or `Generic error`. PHPStan cannot see it because the
 * docblock declares the key as `int`, so this reads the source instead.
 */
class ApiInputCastTest extends TestCase
{
    private const string CAST       = '/\(int\)|intval\(|filter_var\(|\(float\)|\(bool\)|abs\(/';
    private const string METHOD_DIR = __DIR__ . '/../../../src/Module/Api/Method';

    private const string MODELS = 'Song|Album|Artist|Video|Playlist|Podcast|Podcast_Episode|Live_Stream|Share|Search|Tag|User|Bookmark|Catalog|Label|Collection|PlaylistFolder|AlbumDisk';

    /**
     * The scan must keep seeing the shapes that were bugs, or a green run means nothing.
     *
     * @return array<string, array{0: string, 1: int}>
     */
    public static function knownBadProvider(): array
    {
        return [
            'raw input to a model' => ["<?php\n\$media = new Song(\$input['oid'] ?? 0);\n", 1],
            'raw input via a variable' => ["<?php\n\$object_id = \$input['filter'];\n\$item = new \$className(\$object_id);\n", 1],
            'int default left uncast' => ["<?php\n\$group = \$input['group'] ?? 0;\n", 1],
            'cast model argument' => ["<?php\n\$media = new Song((int) (\$input['oid'] ?? 0));\n", 0],
            'cast variable' => ["<?php\n\$object_id = (int) \$input['filter'];\n\$item = new \$className(\$object_id);\n", 0],
            'cast int default' => ["<?php\n\$group = (int) (\$input['group'] ?? 0);\n", 0],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function methodFileProvider(): array
    {
        $cases    = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::METHOD_DIR));
        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php') {
                $cases[substr($file->getPathname(), strlen(self::METHOD_DIR) + 1)] = [$file->getPathname()];
            }
        }
        ksort($cases);

        return $cases;
    }

    /**
     * @return list<string>
     */
    private static function assignments(string $source, string $variable): array
    {
        preg_match_all('/\$' . $variable . '\s*=\s*([^;]+);/', $source, $matches);

        return $matches[1];
    }

    /**
     * @return list<string>
     */
    private static function violations(string $source): array
    {
        $found = [];

        if (preg_match_all('/new\s+(\$className|' . self::MODELS . ')\(\s*([^,)]*(?:\([^)]*\))?[^,)]*)/', $source, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $argument = trim($match[2]);
                if (preg_match(self::CAST, $argument) === 1) {
                    continue;
                }
                if (str_contains($argument, '$input[')) {
                    $found[] = 'new ' . $match[1] . '(' . $argument . ')';
                } elseif (preg_match('/^\$(\w+)$/', $argument, $variable) === 1) {
                    foreach (self::assignments($source, $variable[1]) as $right) {
                        if (str_contains($right, '$input[') && preg_match(self::CAST, $right) !== 1) {
                            $found[] = '$' . $variable[1] . ' = ' . $right . ' reaches new ' . $match[1] . '()';
                        }
                    }
                }
            }
        }

        // an integer default says the value is meant to be a number
        if (preg_match_all('/(\$\w+)\s*=\s*(\$input\[[^\]]+\]\s*\?\?\s*-?\d+)\s*;/', $source, $defaults, PREG_SET_ORDER) > 0) {
            foreach ($defaults as $default) {
                $found[] = $default[1] . ' = ' . $default[2];
            }
        }

        return $found;
    }

    #[DataProvider('methodFileProvider')]
    public function testInputIsCastBeforeItReachesATypedParameter(string $file): void
    {
        self::assertSame([], self::violations((string) file_get_contents($file)), basename($file));
    }

    #[DataProvider('knownBadProvider')]
    public function testScanDetectsKnownBadShapes(string $source, int $expected): void
    {
        self::assertCount($expected, self::violations($source));
    }
}
