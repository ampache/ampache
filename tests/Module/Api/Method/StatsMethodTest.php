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
use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Method\Exception\AccessDeniedException;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Database\database_object;
use Ampache\Module\Database\Query\Browse;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Statistics\StatsListBuilderInterface;
use Ampache\Module\System\Preference;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\ArtistRepositoryInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\User;
use Mockery\MockInterface;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Every result path runs through the Stats/Rating/Userflag/Random database statics, so only the
 * guards can be exercised without a database fixture.
 */
class StatsMethodTest extends MockeryTestCase
{
    private AlbumRepositoryInterface|MockInterface|null $albumRepository;
    private ArtistRepositoryInterface|MockInterface|null $artistRepository;
    private BrowseFactoryInterface&MockInterface $browseFactory;
    private ConfigContainerInterface|MockInterface|null $configContainer;
    private ModelFactoryInterface|MockInterface|null $modelFactory;
    private ?StatsMethod $subject;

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
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function gatedTypeProvider(): array
    {
        return [
            'video' => ['video', ConfigurationKeyEnum::ALLOW_VIDEO, 'Enable: video'],
            'podcast' => ['podcast', ConfigurationKeyEnum::PODCAST, 'Enable: podcast'],
            'podcast_episode' => ['podcast_episode', ConfigurationKeyEnum::PODCAST, 'Enable: podcast'],
        ];
    }

    /**
     * GHSA-vfj7-w766-538w: a random-playlist stats lookup must filter playlist_open by the caller, not the target
     */
    public function testGetRandomFiltersPlaylistVisibilityByTheViewerNotTheTarget(): void
    {
        $user     = $this->mock(User::class);
        $browse   = $this->mock(Browse::class);
        $viewerId = 1;
        $targetId = 7;
        $results  = [1, 2];

        AmpConfig::set('memory_cache', true, true);
        new ReflectionProperty(database_object::class, '_enabled')->setValue(null, null);
        Preference::add_to_cache('get_by_user-api_hidden_playlists', $viewerId, ['']);

        $this->browseFactory->shouldReceive('create')
            ->with(null, false)
            ->once()
            ->andReturn($browse);

        $browse->shouldReceive('set_user_id')->with($user)->once();
        $browse->shouldReceive('set_type')->with('playlist_search')->once();
        $browse->shouldReceive('set_sort')->with('rand', null, false)->once();
        $browse->shouldReceive('set_filter')->with('playlist_open', $viewerId)->once();
        $browse->shouldReceive('get_objects')
            ->withNoArgs()
            ->once()
            ->andReturn($results);

        $method = new ReflectionMethod(StatsMethod::class, 'getRandom');

        $this->assertSame(
            $results,
            $method->invoke($this->subject, 'playlist', $user, $targetId, $viewerId, 10, [])
        );
    }

    public function testHandleListsOnlyTheFlagsOfTheUserTheRequestIsAbout(): void
    {
        $viewer   = $this->mock(User::class);
        $response = $this->mock(ResponseInterface::class);
        $output   = $this->mock(ApiOutputInterface::class);
        $stream   = $this->mock(StreamInterface::class);
        $builder  = $this->mock(StatsListBuilderInterface::class);
        $builder->shouldReceive('shownTo')->with('song', \Mockery::any(), $viewer)->andReturnUsing(static fn(string $type, array $objectIds): array => $objectIds);

        $viewer->shouldReceive('getId')->andReturn(1);
        $viewer->shouldReceive('isNew')->andReturnFalse();
        $this->configContainer->shouldReceive('getInt')->with(ConfigurationKeyEnum::POPULAR_THRESHOLD)->andReturn(10);

        $builder->shouldReceive('flagged')
            ->with('song', $viewer, 10, 0, 0, 0, true)
            ->once()
            ->andReturn([]);

        $output->shouldReceive('writeEmpty')->with(8, 'song')->andReturn('empty-result');
        $response->shouldReceive('getBody')->andReturn($stream);
        $stream->shouldReceive('write')->with('empty-result')->once();

        $subject = new StatsMethod(
            $this->albumRepository,
            $this->artistRepository,
            $this->configContainer,
            $this->modelFactory,
            $this->browseFactory,
            $builder
        );

        $subject->handle(
            $this->mock(GatekeeperInterface::class),
            $response,
            $output,
            ['type' => 'song', 'filter' => 'flagged', 'api_format' => 'json', 'auth' => 'some-auth'],
            $viewer,
            8
        );
    }

    public function testHandleRendersAnotherUsersPlaylistsAsTheCallerSeesThem(): void
    {
        $response = $this->mock(ResponseInterface::class);
        $output   = $this->mock(ApiOutputInterface::class);
        $viewer   = $this->mock(User::class);
        $target   = $this->mock(User::class);
        $stream   = $this->mock(StreamInterface::class);
        $builder  = $this->createStub(StatsListBuilderInterface::class);
        $builder->method('shownTo')->willReturnArgument(1);
        $builder->method('flagged')->willReturn([5]);

        // the target shares recent activity, so the request goes through to the output
        AmpConfig::set('memory_cache', true, true);
        new ReflectionProperty(database_object::class, '_enabled')->setValue(null, null);
        Preference::add_to_cache('get_by_user-allow_personal_info_recent', 7, [1]);

        $viewer->shouldReceive('getId')->andReturn(1);
        $target->shouldReceive('getId')->andReturn(7);
        $target->shouldReceive('isNew')->andReturnFalse();
        $this->modelFactory->shouldReceive('createUser')->with(7)->once()->andReturn($target);
        $this->configContainer->shouldReceive('getInt')->with(ConfigurationKeyEnum::POPULAR_THRESHOLD)->andReturn(10);

        // rendered for the target, the visibility check would let their private playlists through
        $output->shouldReceive('setCount', 'setOffset', 'setLimit');
        $output->shouldReceive('playlists')->with(8, [5], $viewer, 'some-auth')->once()->andReturn('playlists');
        $response->shouldReceive('getBody')->andReturn($stream);
        $stream->shouldReceive('write')->with('playlists')->once();

        $subject = new StatsMethod(
            $this->albumRepository,
            $this->artistRepository,
            $this->configContainer,
            $this->modelFactory,
            $this->browseFactory,
            $builder
        );

        $subject->handle(
            $this->mock(GatekeeperInterface::class),
            $response,
            $output,
            ['type' => 'playlist', 'user_id' => '7', 'filter' => 'flagged', 'api_format' => 'json', 'auth' => 'some-auth'],
            $viewer,
            8
        );
    }

    public function testHandleRendersNothingForAUserWhoKeepsRecentPrivate(): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $viewer     = $this->mock(User::class);
        $target     = $this->mock(User::class);
        $stream     = $this->mock(StreamInterface::class);

        $result = 'empty-result';

        // filter=recent means a missing guard would call get_recently_played on the target; it is deliberately
        // left unstubbed so that path fails the test. the guard must short-circuit to writeEmpty before it.
        // force `allow_personal_info_recent` to 0 for the target without touching the database
        AmpConfig::set('memory_cache', true, true);
        new ReflectionProperty(database_object::class, '_enabled')->setValue(null, null);
        Preference::add_to_cache('get_by_user-allow_personal_info_recent', 7, [0]);

        $viewer->shouldReceive('getId')->andReturn(1);
        $target->shouldReceive('getId')->andReturn(7);
        $target->shouldReceive('isNew')->andReturn(false);

        $this->modelFactory->shouldReceive('createUser')
            ->with(7)
            ->once()
            ->andReturn($target);

        $this->configContainer->shouldReceive('getInt')
            ->with(ConfigurationKeyEnum::POPULAR_THRESHOLD)
            ->once()
            ->andReturn(10);

        $output->shouldReceive('writeEmpty')
            ->with(6, 'song')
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
                ['type' => 'song', 'user_id' => '7', 'filter' => 'recent', 'api_format' => 'json', 'auth' => 'some-auth'],
                $viewer,
                6
            )
        );
    }

    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleReturnsErrorIfTypeIsNotSupported(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);
        $stream     = $this->mock(StreamInterface::class);

        $result = 'error-result';

        $this->configContainer->shouldReceive('getInt')
            ->with(ConfigurationKeyEnum::POPULAR_THRESHOLD)
            ->once()
            ->andReturn(10);

        $output->shouldReceive('error')
            ->with(
                $apiVersion,
                ErrorCodeEnum::BAD_REQUEST,
                'Bad Request: bogus',
                StatsMethod::ACTION,
                'type'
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
                ['type' => 'bogus', 'api_format' => 'json', 'auth' => 'some-auth'],
                $user,
                $apiVersion
            )
        );
    }

    #[DataProvider(methodName: 'gatedTypeProvider')]
    public function testHandleThrowsIfTypeIsDisabled(string $type, string $configKey, string $message): void
    {
        $apiVersion = 8;

        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);

        $this->configContainer->shouldReceive('getInt')
            ->with(ConfigurationKeyEnum::POPULAR_THRESHOLD)
            ->once()
            ->andReturn(10);
        $this->configContainer->shouldReceive('get')
            ->with($configKey)
            ->once()
            ->andReturnFalse();

        $this->expectException(AccessDeniedException::class);
        $this->expectExceptionMessage($message);

        $this->subject->handle(
            $gatekeeper,
            $response,
            $output,
            ['type' => $type, 'api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            $apiVersion
        );
    }

    #[DataProvider(methodName: 'apiVersionProvider')]
    public function testHandleThrowsIfTypeIsMissing(int $apiVersion): void
    {
        $gatekeeper = $this->mock(GatekeeperInterface::class);
        $response   = $this->mock(ResponseInterface::class);
        $output     = $this->mock(ApiOutputInterface::class);
        $user       = $this->mock(User::class);

        $this->expectException(RequestParamMissingException::class);
        $this->expectExceptionMessage(sprintf(T_('Bad Request: %s'), 'type'));

        $this->subject->handle(
            $gatekeeper,
            $response,
            $output,
            ['api_format' => 'json', 'auth' => 'some-auth'],
            $user,
            $apiVersion
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $this->albumRepository   = $this->mock(AlbumRepositoryInterface::class);
        $this->artistRepository  = $this->mock(ArtistRepositoryInterface::class);
        $this->configContainer   = $this->mock(ConfigContainerInterface::class);
        $this->modelFactory      = $this->mock(ModelFactoryInterface::class);
        $this->browseFactory     = $this->mock(BrowseFactoryInterface::class);

        // what the caller may see is checked against the database, so these lists pass as they are
        $statsListBuilder = $this->createStub(StatsListBuilderInterface::class);
        $statsListBuilder->method('shownTo')->willReturnArgument(1);

        $this->subject = new StatsMethod(
            $this->albumRepository,
            $this->artistRepository,
            $this->configContainer,
            $this->modelFactory,
            $this->browseFactory,
            $statsListBuilder
        );
    }
}
