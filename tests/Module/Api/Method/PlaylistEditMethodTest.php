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

use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Method\Exception\AccessFailedException;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Mockery\MockInterface;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class PlaylistEditMethodTest extends MockeryTestCase
{
    private ModelFactoryInterface|MockInterface|null $modelFactory;
    private PrivilegeCheckerInterface|MockInterface|null $privilegeChecker;
    private ?PlaylistEditMethod $subject;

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

    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleLetsAnAdminHandThePlaylistOver(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);
        $playlist   = $this->mock(Playlist::class);
        $stream     = $this->mock(StreamInterface::class);

        $objectId = 666;

        $this->mockPlaylist($playlist, $user, $objectId, true, false);
        $playlist->name = 'some-name';
        $playlist->type = 'private';
        $playlist->user = 42;

        $user->shouldReceive('getId')->andReturn(7);
        $this->privilegeChecker->shouldReceive('check')
            ->with(AccessTypeEnum::INTERFACE, AccessLevelEnum::ADMIN, 7)
            ->once()
            ->andReturnTrue();

        $newOwner = $this->mock(User::class);
        $newOwner->shouldReceive('isNew')->andReturnFalse();
        $this->modelFactory->shouldReceive('createUser')->with(1)->andReturn($newOwner);

        $playlist->shouldReceive('update')
            ->with([
                'name' => 'some-name',
                'playlist_type' => 'private',
                'playlist_user' => 1,
            ])
            ->once();

        $output->shouldReceive('success')->andReturn('ok');
        $response->shouldReceive('getBody')->andReturn($stream);
        $stream->shouldReceive('write');

        $this->subject->handle(
            $gatekeeper,
            $response,
            $output,
            ['filter' => (string) $objectId, 'owner' => '1', 'api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            $apiVersion
        );
    }

    /**
     * A collaborator reordering the playlist may not smuggle a metadata edit in on the same request; the
     * whole request is refused, and neither the reorder nor the metadata is ever written.
     */
    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleRefusesAMetadataEditBundledWithAReorderFromCollaborator(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);
        $playlist   = $this->mock(Playlist::class);

        $objectId = 666;

        $this->mockPlaylist($playlist, $user, $objectId, false, true);
        $playlist->name = 'some-name';
        $playlist->type = 'private';
        $playlist->user = 42;

        // neither the reorder nor the metadata write may be reached for a bundled request like this
        $playlist->shouldReceive('set_by_track_number')->never();
        $playlist->shouldReceive('update')->never();

        $this->expectException(AccessFailedException::class);

        $this->subject->handle(
            $gatekeeper,
            $response,
            $output,
            [
                'filter' => (string) $objectId,
                'name' => 'new-name',
                'items' => '1',
                'tracks' => '1',
                'api_format' => 'json',
                'auth' => 'some-auth',
            ],
            $user,
            $apiVersion
        );
    }

    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleRefusesAnOwnerThatDoesNotExist(int $apiVersion): void
    {
        $user     = $this->mock(User::class);
        $playlist = $this->mock(Playlist::class);

        $this->mockPlaylist($playlist, $user, 666, true, false);
        $playlist->name = 'some-name';
        $playlist->type = 'private';
        $playlist->user = 42;
        $playlist->shouldNotReceive('update');

        $user->shouldReceive('getId')->andReturn(7);
        $this->privilegeChecker->shouldReceive('check')->andReturnTrue();

        $nobody = $this->mock(User::class);
        $nobody->shouldReceive('isNew')->andReturnTrue();
        $this->modelFactory->shouldReceive('createUser')->with(9999)->andReturn($nobody);

        $this->expectException(ResultEmptyException::class);

        $this->subject->handle(
            $this->mock(GatekeeperInterface::class),
            $this->mock(ResponseInterface::class),
            $this->mock(ApiOutputInterface::class),
            ['filter' => '666', 'owner' => '9999', 'api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            $apiVersion
        );
    }

    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleRefusesASongThatDoesNotExistBeforeReplacingAnyTrack(int $apiVersion): void
    {
        $playlist = $this->mock(Playlist::class);
        $user     = $this->mock(User::class);

        $this->mockPlaylist($playlist, $user, 666, true, true);
        $this->mockSong(8, false);
        $this->mockSong(9, true);
        $playlist->shouldNotReceive('set_by_track_number');

        $this->expectException(ResultEmptyException::class);

        $this->subject->handle(
            $this->mock(GatekeeperInterface::class),
            $this->mock(ResponseInterface::class),
            $this->mock(ApiOutputInterface::class),
            ['filter' => '666', 'items' => '8,9', 'tracks' => '1,2', 'api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            $apiVersion
        );
    }

    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleRefusesATypeThatIsNotPrivateOrPublic(int $apiVersion): void
    {
        $playlist = $this->mock(Playlist::class);
        $playlist->shouldReceive('isNew')->andReturnFalse();
        $playlist->shouldNotReceive('update');
        $playlist->shouldNotReceive('set_by_track_number');
        $this->modelFactory->shouldReceive('createPlaylist')->with(666)->andReturn($playlist);

        $this->expectException(RequestParamMissingException::class);
        $this->expectExceptionMessage('Bad Request: type');

        $this->subject->handle(
            $this->mock(GatekeeperInterface::class),
            $this->mock(ResponseInterface::class),
            $this->mock(ApiOutputInterface::class),
            ['filter' => '666', 'type' => 'bogus', 'api_format' => 'json', 'auth' => 'some-auth'],
            $this->mock(User::class),
            $apiVersion
        );
    }

    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleRefusesToHandThePlaylistToSomebodyElse(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);
        $playlist   = $this->mock(Playlist::class);

        $objectId = 666;

        $this->mockPlaylist($playlist, $user, $objectId, true, false);
        $playlist->name = 'some-name';
        $playlist->type = 'private';
        $playlist->user = 42;

        $user->shouldReceive('getId')->andReturn(7);
        $this->privilegeChecker->shouldReceive('check')
            ->with(AccessTypeEnum::INTERFACE, AccessLevelEnum::ADMIN, 7)
            ->once()
            ->andReturnFalse();

        // the tell that the guard fired: the playlist is never written to when reassigning is refused
        $playlist->shouldReceive('update')->never();

        $this->expectException(AccessFailedException::class);

        $this->subject->handle(
            $gatekeeper,
            $response,
            $output,
            ['filter' => (string) $objectId, 'owner' => '1', 'api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            $apiVersion
        );
    }

    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleReturnsErrorIfNothingChanged(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);
        $playlist   = $this->mock(Playlist::class);
        $stream     = $this->mock(StreamInterface::class);

        $objectId = 666;
        $result   = 'error-result';

        $this->mockPlaylist($playlist, $user, $objectId, true, false);

        $playlist->name = 'some-name';
        $playlist->type = 'private';
        $playlist->user = 42;

        $output->shouldReceive('error')
            ->with(
                $apiVersion,
                ErrorCodeEnum::BAD_REQUEST,
                'Bad Request',
                PlaylistEditMethod::ACTION,
                'input'
            )
            ->once()
            ->andReturn($result);

        $response->shouldReceive('getBody')
            ->withNoArgs()
            ->once()
            ->andReturn($stream);
        $stream->shouldReceive('write')
            ->with($result)
            ->once();

        $this->assertSame(
            $response,
            $this->subject->handle(
                $gatekeeper,
                $response,
                $output,
                ['filter' => (string) $objectId, 'api_format' => 'json', 'auth' => 'some-auth'],
                $user,
                $apiVersion
            )
        );
    }

    /**
     * has_collaborate allows reordering with no ownership of the list at all, and that alone is enough
     * to save the track order without touching name, type or owner.
     */
    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleSavesAReorderFromACollaboratorWithNoOtherChange(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);
        $playlist   = $this->mock(Playlist::class);
        $stream     = $this->mock(StreamInterface::class);

        $objectId = 666;
        $result   = 'track-result';

        $this->mockPlaylist($playlist, $user, $objectId, false, true);
        $this->mockSong(9, false);

        $playlist->shouldReceive('set_by_track_number')
            ->with(9, 1)
            ->once();
        $playlist->shouldReceive('update')->never();

        $output->shouldReceive('success')
            ->with($apiVersion, 'playlist track changes saved')
            ->once()
            ->andReturn($result);

        $response->shouldReceive('getBody')
            ->withNoArgs()
            ->once()
            ->andReturn($stream);
        $stream->shouldReceive('write')
            ->with($result)
            ->once();

        $this->assertSame(
            $response,
            $this->subject->handle(
                $gatekeeper,
                $response,
                $output,
                [
                    'filter' => (string) $objectId,
                    'items' => '9',
                    'tracks' => '1',
                    'api_format' => 'json',
                    'auth' => 'some-auth',
                ],
                $user,
                $apiVersion
            )
        );
    }

    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleSavesTheNewName(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);
        $playlist   = $this->mock(Playlist::class);
        $stream     = $this->mock(StreamInterface::class);

        $objectId = 666;
        $result   = 'some-result';

        $this->mockPlaylist($playlist, $user, $objectId, true, false);

        $playlist->name = 'some-name';
        $playlist->type = 'private';
        $playlist->user = 42;

        $playlist->shouldReceive('update')
            ->with([
                'name' => 'new-name',
                'playlist_type' => 'private',
                'playlist_user' => 42,
            ])
            ->once();

        // the resolved api version must reach the output untouched
        $output->shouldReceive('success')
            ->with($apiVersion, 'playlist changes saved')
            ->once()
            ->andReturn($result);

        $response->shouldReceive('getBody')
            ->withNoArgs()
            ->once()
            ->andReturn($stream);
        $stream->shouldReceive('write')
            ->with($result)
            ->once();

        $this->assertSame(
            $response,
            $this->subject->handle(
                $gatekeeper,
                $response,
                $output,
                [
                    'filter' => (string) $objectId,
                    'name' => 'new-name',
                    'api_format' => 'json',
                    'auth' => 'some-auth',
                ],
                $user,
                $apiVersion
            )
        );
    }

    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleThrowsIfAccessDenied(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);
        $playlist   = $this->mock(Playlist::class);

        $objectId = 666;

        $this->mockPlaylist($playlist, $user, $objectId, false, false);

        $this->expectException(AccessFailedException::class);
        $this->expectExceptionMessage(sprintf(T_('Require: %s'), 100));

        $this->subject->handle(
            $gatekeeper,
            $response,
            $output,
            ['filter' => (string) $objectId, 'api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            $apiVersion
        );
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
    public function testHandleThrowsIfPlaylistIsNotFound(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);
        $playlist   = $this->mock(Playlist::class);

        $objectId = 666;

        $this->modelFactory->shouldReceive('createPlaylist')
            ->with($objectId)
            ->once()
            ->andReturn($playlist);

        $playlist->shouldReceive('isNew')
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
        $this->modelFactory     = $this->mock(ModelFactoryInterface::class);
        $this->privilegeChecker = $this->mock(PrivilegeCheckerInterface::class);

        $this->subject = new PlaylistEditMethod(
            $this->modelFactory,
            $this->privilegeChecker
        );
    }

    private function mockPlaylist(
        MockInterface $playlist,
        MockInterface $user,
        int $objectId,
        bool $hasAccess,
        bool $hasCollab,
    ): void {
        $this->modelFactory->shouldReceive('createPlaylist')
            ->with($objectId)
            ->once()
            ->andReturn($playlist);

        $playlist->shouldReceive('isNew')
            ->withNoArgs()
            ->once()
            ->andReturnFalse();
        $playlist->shouldReceive('has_access')
            ->with($user)
            ->once()
            ->andReturn($hasAccess);
        $playlist->shouldReceive('has_collaborate')
            ->with($user)
            ->once()
            ->andReturn($hasCollab);
    }

    private function mockSong(int $songId, bool $isNew): void
    {
        $song = $this->mock(Song::class);
        $song->shouldReceive('isNew')->andReturn($isNew);
        $this->modelFactory->shouldReceive('createSong')->with($songId)->andReturn($song);
    }
}
