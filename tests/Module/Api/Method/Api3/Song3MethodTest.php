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

namespace Ampache\Module\Api\Method\Api3;

use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;

class Song3MethodTest extends MockeryTestCase
{
    /**
     * @return array<string, array{0: bool, 1: list<int>}>
     */
    public static function visibilityProvider(): array
    {
        return [
            'visible' => [true, [666]],
            'hidden' => [false, []],
        ];
    }

    /**
     * @param list<int> $expected
     */
    #[DataProvider(methodName: 'visibilityProvider')]
    public function testHandleOnlyReturnsASongTheCallerCanSee(bool $visible, array $expected): void
    {
        $modelFactory  = $this->mock(ModelFactoryInterface::class);
        $streamFactory = $this->mock(StreamFactoryInterface::class);
        $song          = $this->mock(Song::class);
        $user          = $this->mock(User::class);
        $response      = $this->mock(ResponseInterface::class);
        $output        = $this->mock(ApiOutputInterface::class);
        $stream        = $this->mock(StreamInterface::class);

        $modelFactory->shouldReceive('createSong')->with(666)->once()->andReturn($song);
        $song->shouldReceive('isNew')->withNoArgs()->andReturnFalse();
        $song->shouldReceive('isVisible')->with($user)->once()->andReturn($visible);
        $song->shouldReceive('getCatalogId')->andReturn(1);
        $user->shouldReceive('getId')->andReturn(5);
        $output->shouldReceive('songs')->with(3, $expected, $user, 'some-auth')->once()->andReturn('songs-result');
        $streamFactory->shouldReceive('createStream')->with('songs-result')->once()->andReturn($stream);
        $response->shouldReceive('withBody')->with($stream)->once()->andReturnSelf();

        $subject = new Song3Method($streamFactory, $modelFactory);

        // version 3 closes the output buffer before it answers
        ob_start();
        ob_start();

        self::assertSame($response, $subject->handle(
            $this->mock(GatekeeperInterface::class),
            $response,
            $output,
            ['filter' => '666', 'api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            3
        ));
        ob_end_clean();
    }
}
