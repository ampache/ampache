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

namespace Ampache\Module\Api\Method\Api5;

use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

class GetArt5MethodTest extends MockeryTestCase
{
    /**
     * @return array<string, array{0: string, 1: class-string, 2: string}>
     */
    public static function hiddenObjectProvider(): array
    {
        return [
            'disabled song' => ['song', Song::class, 'createSong'],
            'private playlist' => ['playlist', Playlist::class, 'createPlaylist'],
        ];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider(methodName: 'hiddenObjectProvider')]
    public function testHandleRefusesArtOfAHiddenObject(string $type, string $class, string $factoryMethod): void
    {
        $modelFactory = $this->mock(ModelFactoryInterface::class);
        $item         = $this->mock($class);
        $user         = $this->mock(User::class);
        $response     = $this->mock(ResponseInterface::class);

        $modelFactory->shouldReceive($factoryMethod)->with(666)->once()->andReturn($item);
        $item->shouldReceive('isNew')->withNoArgs()->andReturnFalse();
        $item->shouldReceive('isVisible')->with($user)->once()->andReturnFalse();
        $response->shouldReceive('withStatus')->with(404)->once()->andReturnSelf();

        $subject = new GetArt5Method($modelFactory, $this->mock(StreamFactoryInterface::class));

        self::assertSame($response, $subject->handle(
            $this->mock(GatekeeperInterface::class),
            $response,
            $this->mock(ApiOutputInterface::class),
            ['id' => '666', 'type' => $type, 'api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            5
        ));
    }
}
