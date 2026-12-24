<?php

declare(strict_types=1);

/**
 * vim:set softtabstop=4 shiftwidth=4 expandtab:
 *
 * LICENSE: GNU Affero General Public License, version 3 (AGPL-3.0-or-later)
 * Copyright Ampache.org, 2001-2024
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

namespace Ampache\Module\System;

use Ampache\Config\AmpConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SessionRememberTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $cookies;

    /**
     * @return array<string, array{string}>
     */
    public static function malformedCookies(): array
    {
        return [
            'one part' => ['admin'],
            'two parts' => ['admin:token'],
            'empty' => [''],
        ];
    }

    // a remember cookie left by another instance on the same host sends to the login page, not to test.php
    #[DataProvider('malformedCookies')]
    public function testAMalformedRememberCookieIsRefused(string $cookie): void
    {
        $_COOKIE['ampache_remember'] = $cookie;

        self::assertFalse(Session::auth_remember());
    }

    protected function setUp(): void
    {
        $this->cookies = $_COOKIE;
        AmpConfig::set('session_name', 'ampache', true);
        AmpConfig::set('secret_key', 'abcdef', true);
    }

    protected function tearDown(): void
    {
        $_COOKIE = $this->cookies;
    }
}
