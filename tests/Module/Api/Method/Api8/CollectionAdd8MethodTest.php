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

namespace Ampache\Module\Api\Method\Api8;

use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Database\Query\Smartlist;
use Ampache\Repository\CollectionRepositoryInterface;
use Ampache\Repository\Model\Collection;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\User;
use Mockery\MockInterface;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class CollectionAdd8MethodTest extends MockeryTestCase
{
    private CollectionRepositoryInterface|MockInterface|null $collectionRepository;
    private ModelFactoryInterface|MockInterface|null $modelFactory;
    private ?CollectionAdd8Method $subject;

    public function testHandleAddsAPlaylistTheCallerCanSee(): void
    {
        $user       = $this->mock(User::class);
        $collection = $this->mock(Collection::class);
        $playlist   = $this->mock(Playlist::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $stream     = $this->mock(StreamInterface::class);

        $this->expectEditableCollection($collection, $user);
        $this->collectionRepository->shouldReceive('objectExists')->with('playlist', 9)->once()->andReturnTrue();
        $this->modelFactory->shouldReceive('createPlaylist')->with(9)->once()->andReturn($playlist);
        $playlist->shouldReceive('isVisible')->with($user)->once()->andReturnTrue();
        $collection->shouldReceive('add_item')->with(9, 'playlist')->once()->andReturnTrue();
        $output->shouldReceive('success')->with(8, 'added to collection')->once()->andReturn('ok');
        $response->shouldReceive('getBody')->andReturn($stream);
        $stream->shouldReceive('write')->with('ok')->once();

        self::assertSame($response, $this->subject->handle(
            $this->mock(GatekeeperInterface::class),
            $response,
            $output,
            ['filter' => '5', 'id' => '9', 'object_type' => 'playlist', 'api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            8
        ));
    }

    public function testHandleAddsASmartlistGivenItsPrefixedId(): void
    {
        $user       = $this->mock(User::class);
        $collection = $this->mock(Collection::class);
        $smartlist  = $this->mock(Smartlist::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $stream     = $this->mock(StreamInterface::class);

        $this->expectEditableCollection($collection, $user);
        $this->collectionRepository->shouldReceive('objectExists')->with('smartlist', 9)->once()->andReturnTrue();
        $this->modelFactory->shouldReceive('createSmartlist')->with(9)->once()->andReturn($smartlist);
        $smartlist->shouldReceive('isVisible')->with($user)->once()->andReturnTrue();
        $collection->shouldReceive('add_item')->with(9, 'smartlist')->once()->andReturnTrue();
        $output->shouldReceive('success')->with(8, 'added to collection')->once()->andReturn('ok');
        $response->shouldReceive('getBody')->andReturn($stream);
        $stream->shouldReceive('write')->with('ok')->once();

        self::assertSame($response, $this->handle($user, 'smartlist', 'smart_9', $response, $output));
    }

    public function testHandleAddsTheMediaInsideAnAlbumWhenAskedForItsContents(): void
    {
        $user       = $this->mock(User::class);
        $collection = $this->mock(Collection::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $stream     = $this->mock(StreamInterface::class);

        $this->expectEditableCollection($collection, $user);
        $this->collectionRepository->shouldReceive('objectExists')->with('album', 9)->once()->andReturnTrue();
        $collection->shouldReceive('expandContents')->with('album', 9, $user)->once()->andReturn([
            ['object_id' => 4, 'object_type' => 'song'],
            ['object_id' => 6, 'object_type' => 'song'],
        ]);
        $collection->shouldReceive('add_item')->with(4, 'song')->once()->andReturnTrue();
        $collection->shouldReceive('add_item')->with(6, 'song')->once()->andReturnTrue();
        $collection->shouldNotReceive('add_item')->with(9, 'album');
        $output->shouldReceive('success')->with(8, 'added to collection')->once()->andReturn('ok');
        $response->shouldReceive('getBody')->andReturn($stream);
        $stream->shouldReceive('write')->with('ok')->once();

        self::assertSame($response, $this->handle($user, 'album', '9', $response, $output, '1'));
    }

    public function testHandleDoesNotLookAtVisibilityForOtherTypes(): void
    {
        $user       = $this->mock(User::class);
        $collection = $this->mock(Collection::class);

        $this->expectEditableCollection($collection, $user);
        $this->collectionRepository->shouldReceive('objectExists')->with('song', 9)->once()->andReturnFalse();
        $this->modelFactory->shouldNotReceive('createPlaylist');

        $this->expectException(ResultEmptyException::class);

        $this->handle($user, 'song', '9');
    }

    public function testHandleRefusesAPrivatePlaylistTheCallerCannotSee(): void
    {
        $user       = $this->mock(User::class);
        $collection = $this->mock(Collection::class);
        $playlist   = $this->mock(Playlist::class);

        $this->expectEditableCollection($collection, $user);
        $this->collectionRepository->shouldReceive('objectExists')->with('playlist', 9)->once()->andReturnTrue();
        $this->modelFactory->shouldReceive('createPlaylist')->with(9)->once()->andReturn($playlist);
        $playlist->shouldReceive('isVisible')->with($user)->once()->andReturnFalse();
        $collection->shouldNotReceive('add_item');

        // the same exception a missing id produces, so the answer does not say the private id exists
        $this->expectException(ResultEmptyException::class);
        $this->expectExceptionMessage('9');

        $this->handle($user, 'playlist', '9');
    }

    public function testHandleRefusesAPrivateSmartlistTheCallerCannotSee(): void
    {
        $user       = $this->mock(User::class);
        $collection = $this->mock(Collection::class);
        $smartlist  = $this->mock(Smartlist::class);

        $this->expectEditableCollection($collection, $user);
        $this->collectionRepository->shouldReceive('objectExists')->with('smartlist', 9)->once()->andReturnTrue();
        $this->modelFactory->shouldReceive('createSmartlist')->with(9)->once()->andReturn($smartlist);
        $smartlist->shouldReceive('isVisible')->with($user)->once()->andReturnFalse();
        $collection->shouldNotReceive('add_item');

        $this->expectException(ResultEmptyException::class);

        $this->handle($user, 'smartlist', '9');
    }

    public function testHandleRefusesContentsOfAnObjectThatIsNotAContainer(): void
    {
        $user       = $this->mock(User::class);
        $collection = $this->mock(Collection::class);

        $this->expectEditableCollection($collection, $user);

        $this->expectException(RequestParamMissingException::class);

        $this->handle($user, 'song', '9', null, null, '1');
    }

    #[Override]
    protected function setUp(): void
    {
        $this->collectionRepository = $this->mock(CollectionRepositoryInterface::class);
        $this->modelFactory         = $this->mock(ModelFactoryInterface::class);

        $this->subject = new CollectionAdd8Method($this->collectionRepository, $this->modelFactory);
    }

    private function expectEditableCollection(MockInterface $collection, User $user): void
    {
        $this->collectionRepository->shouldReceive('findById')->with(5)->once()->andReturn($collection);
        $collection->shouldReceive('isVisible')->with($user)->andReturnTrue();
        $collection->shouldReceive('has_collaborate')->with($user)->andReturnTrue();
        $collection->shouldReceive('acceptsType')->andReturnTrue();
    }

    private function handle(
        User $user,
        string $type,
        string $id,
        ?ResponseInterface $response = null,
        ?ApiOutputInterface $output = null,
        string $contents = '0',
    ): ResponseInterface {
        return $this->subject->handle(
            $this->mock(GatekeeperInterface::class),
            $response ?? $this->mock(ResponseInterface::class),
            $output ?? $this->mock(ApiOutputInterface::class),
            ['filter' => '5', 'id' => $id, 'object_type' => $type, 'contents' => $contents, 'api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            8
        );
    }
}
