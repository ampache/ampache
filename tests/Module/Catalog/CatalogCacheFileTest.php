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

namespace Ampache\Module\Catalog;

use Ampache\MockeryTestCase;

class CatalogCacheFileTest extends MockeryTestCase
{
    private string $dir;

    public function testACachedFileIsFoundAtItsRateOrAtAnyRate(): void
    {
        $file = Catalog::get_cache_path(123, 4, $this->dir, 'mp3', 128);
        touch((string) $file);

        static::assertSame($file, Catalog::get_cached_file(123, 4, $this->dir, 'mp3', 128));
        static::assertSame($file, Catalog::get_cached_file(123, 4, $this->dir, 'mp3'));
        static::assertNull(Catalog::get_cached_file(123, 4, $this->dir, 'mp3', 192));
    }

    public function testACachePathNamesTheRateAndALegacyPathDoesNot(): void
    {
        $rated  = Catalog::get_cache_path(123, 4, $this->dir, 'mp3', 192);
        $legacy = Catalog::get_cache_path(123, 4, $this->dir, 'mp3');

        static::assertSame($this->dir . '/4/3/2/123_192.mp3', $rated);
        static::assertSame($this->dir . '/4/3/2/123.mp3', $legacy);
    }

    public function testAnotherSongWithTheSameEndingIsNotMistakenForTheCache(): void
    {
        touch((string) Catalog::get_cache_path(1123, 4, $this->dir, 'mp3', 128));
        mkdir($this->dir . '/4/3/2', 0775, true);

        static::assertNull(Catalog::get_cached_file(123, 4, $this->dir, 'mp3'));
        static::assertNull(Catalog::get_cached_file(123, 4, $this->dir, 'opus', 128));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/ampache_cache_' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));

        parent::tearDown();
    }
}
