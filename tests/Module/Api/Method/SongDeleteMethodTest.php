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

use Ampache\Config\AmpConfig;
use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\Exception\AccessFailedException;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\Song\Deletion\SongDeleterInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Mockery\MockInterface;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * A delete that goes through recounts the song table through a Catalog database static, so only the guards
 * ahead of it can be exercised without a database fixture.
 */
class SongDeleteMethodTest extends MockeryTestCase
{
    private ModelFactoryInterface|MockInterface|null $modelFactory;
    private MockInterface|SongDeleterInterface|null $songDeleter;
    private ?SongDeleteMethod $subject;

    /**
     * The same method serves both api versions; the version is only handed to the output
     *
     * @return array<string, array{0: int}>
     */
    public static function apiVersionProvider(): array
    {
        return [
            'api6' => [6],
            'api8' => [8],
        ];
    }

    /**
     * The api reaches the same guard as the web page: an upload is only removed by its owner or a manager
     */
    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleRefusesAUserWhoDoesNotOwnTheSong(int $apiVersion): void
    {
        $user = $this->mock(User::class);
        $song = $this->mock(Song::class);

        $user->shouldReceive('getId')->andReturn(42);
        $song->shouldReceive('isNew')->andReturnFalse();
        $song->shouldReceive('get_user_owner')->andReturn(7);
        $this->modelFactory->shouldReceive('createSong')->with(666)->andReturn($song);
        $this->songDeleter->shouldNotReceive('delete');

        $privilegeChecker = $this->mock(PrivilegeCheckerInterface::class);
        $privilegeChecker->shouldReceive('check')->andReturnFalse();
        $dic = $this->mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(PrivilegeCheckerInterface::class)->andReturn($privilegeChecker);

        $previousDic    = $GLOBALS['dic'] ?? null;
        $GLOBALS['dic'] = $dic;
        AmpConfig::set('delete_from_disk', true, true);
        AmpConfig::set('upload_allow_remove', true, true);

        $this->expectException(AccessFailedException::class);

        try {
            $this->subject->handle(
                $this->mock(GatekeeperInterface::class),
                $this->mock(ResponseInterface::class),
                $this->mock(ApiOutputInterface::class),
                ['filter' => '666', 'api_format' => 'json', 'auth' => 'some-auth'],
                $user,
                $apiVersion
            );
        } finally {
            $GLOBALS['dic'] = $previousDic;
            AmpConfig::set('delete_from_disk', false, true);
            AmpConfig::set('upload_allow_remove', false, true);
        }
    }

    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleThrowsIfFilterIsMissing(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);

        $this->expectException(RequestParamMissingException::class);
        $this->expectExceptionMessage(sprintf(T_('Bad Request: %s'), 'filter'));

        $this->subject->handle(
            $gatekeeper,
            $response,
            $output,
            ['api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            $apiVersion
        );
    }

    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleThrowsIfSongIsNotFound(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);
        $song       = $this->mock(Song::class);

        $objectId = 666;

        $this->modelFactory->shouldReceive('createSong')
            ->with($objectId)
            ->once()
            ->andReturn($song);

        $song->shouldReceive('isNew')
            ->withNoArgs()
            ->once()
            ->andReturnTrue();

        $this->expectException(ResultEmptyException::class);
        $this->expectExceptionMessage((string) $objectId);

        $this->subject->handle(
            $gatekeeper,
            $response,
            $output,
            ['filter' => (string) $objectId, 'api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            $apiVersion
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $this->modelFactory = $this->mock(ModelFactoryInterface::class);
        $this->songDeleter  = $this->mock(SongDeleterInterface::class);

        $this->subject = new SongDeleteMethod(
            $this->modelFactory,
            $this->songDeleter
        );
    }
}
