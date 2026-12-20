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
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * API3-6 clients read `version` and `api` as numbers, so no ping or handshake may hand them the dotted string.
 */
class ApiVersionFormatGuardTest extends MockeryTestCase
{
    public function testNoApiCodeOverwritesAVersionStatic(): void
    {
        $offenders = [];
        $files     = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../../../src/Module/Api'));
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            if (preg_match('/\bApi[3-6]?::\$version(_numeric)?\s*=[^=]/', (string) file_get_contents($file->getPathname()))) {
                $offenders[] = $file->getFilename();
            }
        }

        $this->assertSame([], $offenders);
    }

    public function testPingAndHandshakeReportTheNumericVersion(): void
    {
        foreach (['5', '6'] as $version) {
            foreach (['Ping', 'Handshake'] as $kind) {
                $source = (string) file_get_contents(__DIR__ . "/../../../src/Module/Api/Method/Api$version/$kind{$version}Method.php");
                $this->assertStringContainsString("Api$version::\$version_numeric;", $source);
                $this->assertStringNotContainsString("Api$version::\$version;", $source);
            }
            $api = (string) file_get_contents(__DIR__ . "/../../../src/Module/Api/Api$version.php");
            $this->assertStringContainsString("'api' => self::\$version_numeric,", $api);
        }
    }

    public function testApi3AndApi4VersionsAreNumeric(): void
    {
        $this->assertMatchesRegularExpression('/^\d+$/', Api3::$version);
        $this->assertMatchesRegularExpression('/^\d+$/', Api4::$version);
        $this->assertMatchesRegularExpression('/^\d+$/', Api5::$version_numeric);
        $this->assertMatchesRegularExpression('/^\d+$/', Api6::$version_numeric);
    }
}
