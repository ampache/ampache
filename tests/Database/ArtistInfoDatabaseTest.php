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

use Ampache\DatabaseTestCase;
use Ampache\Module\Util\Recommendation;
use Mockery;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/** The artist info asked for an id with no artist behind it, as an API client can, threw on an unset property */
class ArtistInfoDatabaseTest extends DatabaseTestCase
{
    private mixed $previousDic;

    public function testAMissingArtistGetsEmptyInfo(): void
    {
        $info = Recommendation::get_artist_info(987654);

        self::assertSame(987654, $info['id']);
        self::assertNull($info['summary']);
        self::assertNull($info['largephoto']);
    }

    protected function setUp(): void
    {
        $dic = Mockery::mock(ContainerInterface::class);
        $dic->shouldReceive('get')->andReturnUsing(static fn(string $id): object => new NullLogger());

        $this->previousDic = $GLOBALS['dic'] ?? null;
        $GLOBALS['dic']    = $dic;
    }

    protected function tearDown(): void
    {
        $GLOBALS['dic'] = $this->previousDic;
        Mockery::close();
    }
}
