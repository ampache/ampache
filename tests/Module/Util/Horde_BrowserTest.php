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

namespace Ampache\Module\Util;

use ErrorException;
use PHPUnit\Framework\TestCase;

class Horde_BrowserTest extends TestCase
{
    // current Chrome sends a version without a dot
    public function testAVersionWithoutADotIsRead(): void
    {
        $browser = new Horde_Browser();

        set_error_handler(static function (int $errno, string $errstr): never {
            throw new ErrorException($errstr, 0, $errno);
        });
        try {
            $browser->match('Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/146 Safari/537.36');
        } finally {
            restore_error_handler();
        }

        self::assertTrue($browser->isBrowser('webkit'));
    }

    /**
     * The filename lands inside a quoted `Content-Disposition` value; an unescaped `"` lets it break out and
     * inject additional parameters, so it must be stripped like the linebreak/comma/semicolon characters are
     */
    public function testGetDownloadHeadersStripsQuotesFromTheFilename(): void
    {
        $browser = new Horde_Browser();

        $headers = $browser->getDownloadHeaders('Song "Remix".mp3');

        self::assertSame(
            'attachment; filename="Song Remix.mp3"',
            $headers['Content-Disposition']
        );
    }
}
