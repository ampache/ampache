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

namespace Ampache\Module\Api\Method;

use Ampache\Config\ConfigContainerInterface;
use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class GetExternalMetadataMethodTest extends MockeryTestCase
{
    /**
     * @return array<string, array{0: string, 1: class-string, 2: string, 3: string}>
     */
    public static function hiddenObjectProvider(): array
    {
        return [
            'song' => ['song', Song::class, 'createSong', 'isShownTo'],
            'album' => ['album', Album::class, 'createAlbum', 'isShownTo'],
            'artist' => ['artist', Artist::class, 'createArtist', 'isVisible'],
        ];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider(methodName: 'hiddenObjectProvider')]
    public function testHandleRefusesAnObjectTheCallerCannotSee(string $type, string $class, string $factoryMethod, string $check): void
    {
        $modelFactory = $this->mock(ModelFactoryInterface::class);
        $output       = $this->mock(ApiOutputInterface::class);
        $response     = $this->mock(ResponseInterface::class);
        $stream       = $this->mock(StreamInterface::class);
        $user         = $this->mock(User::class);
        $item         = $this->mock($class);

        $modelFactory->shouldReceive($factoryMethod)->with(666)->once()->andReturn($item);
        $item->shouldReceive('get_fullname')->andReturn('name');
        $item->shouldReceive('get_parent_fullname')->andReturn('parent');
        $item->shouldReceive('isNew')->andReturnFalse();
        $item->shouldReceive($check)->with($user)->once()->andReturnFalse();

        $output->shouldReceive('error')
            ->with(8, ErrorCodeEnum::NOT_FOUND, sprintf('Bad Request: %s', $type), 'get_external_metadata', 'filter')
            ->once()
            ->andReturn('error');
        $response->shouldReceive('getBody')->once()->andReturn($stream);
        $stream->shouldReceive('write')->with('error')->once();

        $subject = new GetExternalMetadataMethod($this->mock(ConfigContainerInterface::class), $modelFactory);

        self::assertSame($response, $subject->handle(
            $this->mock(GatekeeperInterface::class),
            $response,
            $output,
            ['type' => $type, 'filter' => '666'],
            $user,
            8
        ));
    }
}
