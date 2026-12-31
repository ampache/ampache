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

namespace Ampache\Module\System\Update;

use PHPUnit\Framework\TestCase;

class MigrationSchemaIndependenceTest extends TestCase
{
    /**
     * A migration runs against the schema of its own day, so it must not call code written for the current one
     */
    public function testMigrationsDoNotCallModelsOrRepositories(): void
    {
        $pattern = '/\b(?:(?:Album|AlbumDisk|Artist|Song|Video|User|Podcast|Podcast_Episode|Catalog|Playlist|Search|Stats|Rating|Userflag|Useractivity|Tag|Mood|Preference)::(?!clear_cache\b)\w+(?=\()|new (?:Album|AlbumDisk|Artist|Song|Video|User|Podcast|Playlist|Search)(?=\()|\w+Repository(?:Interface)?\b)/';
        $found   = [];

        foreach (glob(__DIR__ . '/../../../../src/Module/System/Update/Migration/*/Migration*.php') ?: [] as $file) {
            $code = '';
            foreach (token_get_all((string) file_get_contents($file)) as $token) {
                if (!is_array($token)) {
                    $code .= $token;
                } elseif (!in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING], true)) {
                    $code .= $token[1];
                }
            }

            preg_match_all($pattern, $code, $matches);
            $calls = array_values(array_unique($matches[0]));
            if ($calls !== []) {
                $found[basename($file)] = $calls;
            }
        }

        static::assertSame([], $found);
    }
}
