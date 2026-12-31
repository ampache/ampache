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

namespace Ampache\Module\Art;

use Ampache\Config\AmpConfig;
use Ampache\Repository\ImageRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

class ArtStoreMosaicTest extends TestCase
{
    public function testAListWithArtKeepsIt(): void
    {
        $image = $this->createMock(ImageRepositoryInterface::class);
        $image->expects(self::once())->method('getOriginalRow')->willReturn(['id' => 5]);
        $image->expects(self::never())->method('replace');
        $dic = $this->createMock(ContainerInterface::class);
        $dic->method('get')->willReturn($image);
        $GLOBALS['dic'] = $dic;

        // switched on, so only the existing art row stops the build
        AmpConfig::set('playlist_art_mosaic_fallback', true, true);

        self::assertFalse((new Art(1, 'playlist'))->store_mosaic());
    }

    protected function tearDown(): void
    {
        AmpConfig::set('playlist_art_mosaic_fallback', false, true);
    }
}
