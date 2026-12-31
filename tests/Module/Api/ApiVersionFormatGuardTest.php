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
 * A client that sends a numeric `version` (>= 350001) gets numeric `version` and `api` back, on every path.
 */
class ApiVersionFormatGuardTest extends MockeryTestCase
{
    public function testApi3AndApi4HandshakeAndPingStayNumeric(): void
    {
        $this->assertMatchesRegularExpression('/^\d+$/', Api3::$version);
        $this->assertMatchesRegularExpression('/^\d+$/', Api4::$version);
    }

    public function testGetVersionIsNumericOnlyWhenAskedFor(): void
    {
        foreach ([5, 6] as $api) {
            $this->assertMatchesRegularExpression('/^\d+$/', Api::getVersion($api, true));
            $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', Api::getVersion($api));
        }
    }

    public function testNoApiCodeOverwritesAVersionStatic(): void
    {
        $offenders = [];
        $files     = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../../../src/Module/Api'));
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            if (preg_match('/\bApi[3-8]?::\$version(_numeric)?\s*=[^=]/', (string) file_get_contents($file->getPathname()))) {
                $offenders[] = $file->getFilename();
            }
        }

        $this->assertSame([], $offenders, 'a handshake or ping that rewrites the version static leaks it into later calls');
    }

    public function testServerDetailsAndPingPassTheClientsNumericChoice(): void
    {
        $root = __DIR__ . '/../../../src/Module/Api/';
        $this->assertStringContainsString("'api' => self::getVersion(\$apiVersion, \$numeric),", (string) file_get_contents($root . 'Api.php'));
        $this->assertStringContainsString("'api' => \$numeric ? self::\$version_numeric : self::\$version,", (string) file_get_contents($root . 'Api5.php'));
        foreach (['PingMethod.php', 'AbstractHandshakeMethod.php', 'Api5/Handshake5Method.php'] as $file) {
            $this->assertStringContainsString('(int) $version >= 350001)', (string) file_get_contents($root . 'Method/' . $file), $file);
        }
    }
}
