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

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Method\Exception\AccessDeniedException;
use Ampache\Module\Api\Method\Exception\AccessFailedException;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Method\Exception\ResultEmptyException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\Podcast\PodcastSyncerInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\User;
use Mockery\MockInterface;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * The successful path extends the session through the Session::extend() database static, so only the guards and the failed download are exercised.
 */
class PodcastEpisodeUpdate8MethodTest extends MockeryTestCase
{
    private ConfigContainerInterface|MockInterface|null $configContainer;
    private ModelFactoryInterface|MockInterface|null $modelFactory;
    private MockInterface|PodcastSyncerInterface|null $podcastSyncer;
    private MockInterface|PrivilegeCheckerInterface|null $privilegeChecker;
    private ?PodcastEpisodeUpdate8Method $subject;

    public function testHandleChecksAccessBeforeAnythingElse(): void
    {
        $user = $this->mock(User::class);
        $this->mockAccess($user, false);

        $this->expectException(AccessFailedException::class);

        $this->callHandler($user, ['api_format' => 'json', 'auth' => 'some-auth']);
    }

    public function testHandleReturnsErrorIfTheFileIsStillMissingAfterTheDownload(): void
    {
        $user    = $this->mock(User::class);
        $episode = $this->mock(Podcast_Episode::class);
        $stream  = $this->mock(StreamInterface::class);
        $output  = $this->mock(ApiOutputInterface::class);
        $this->mockAccess($user, true);
        $this->mockPodcastEnabled();

        $this->modelFactory->shouldReceive('createPodcastEpisode')->with(666)->once()->andReturn($episode);
        $episode->shouldReceive('isNew')->once()->andReturnFalse();
        $episode->shouldReceive('getFile')->once()->andReturn('');
        $this->podcastSyncer->shouldReceive('syncEpisode')->with($episode)->once()->andReturnFalse();

        $output->shouldReceive('error')
            ->with(8, ErrorCodeEnum::BAD_REQUEST, 'Bad Request: 666', PodcastEpisodeUpdate8Method::ACTION, 'podcast_episode')
            ->once()
            ->andReturn('error-result');

        $response = $this->mock(ResponseInterface::class);
        $response->shouldReceive('getBody')->once()->andReturn($stream);
        $stream->shouldReceive('write')->with('error-result')->once();

        self::assertSame(
            $response,
            $this->subject->handle(
                $this->mock(GatekeeperInterface::class),
                $response,
                $output,
                ['filter' => '666', 'api_format' => 'json', 'auth' => 'some-auth'],
                $user,
                8
            )
        );
    }

    public function testHandleThrowsIfDisabled(): void
    {
        $user = $this->mock(User::class);
        $this->mockAccess($user, true);
        $this->configContainer->shouldReceive('get')->with(ConfigurationKeyEnum::PODCAST)->once()->andReturnFalse();

        $this->expectException(AccessDeniedException::class);

        $this->callHandler($user, ['filter' => '666', 'api_format' => 'json', 'auth' => 'some-auth']);
    }

    public function testHandleThrowsIfEpisodeIsNotFound(): void
    {
        $user    = $this->mock(User::class);
        $episode = $this->mock(Podcast_Episode::class);
        $this->mockAccess($user, true);
        $this->mockPodcastEnabled();

        $this->modelFactory->shouldReceive('createPodcastEpisode')->with(666)->once()->andReturn($episode);
        $episode->shouldReceive('isNew')->once()->andReturnTrue();

        $this->expectException(ResultEmptyException::class);

        $this->callHandler($user, ['filter' => '666', 'api_format' => 'json', 'auth' => 'some-auth']);
    }

    public function testHandleThrowsIfFilterIsMissing(): void
    {
        $user = $this->mock(User::class);
        $this->mockAccess($user, true);
        $this->mockPodcastEnabled();

        $this->expectException(RequestParamMissingException::class);

        $this->callHandler($user, ['api_format' => 'json', 'auth' => 'some-auth']);
    }

    #[Override]
    protected function setUp(): void
    {
        $this->configContainer  = $this->mock(ConfigContainerInterface::class);
        $this->modelFactory     = $this->mock(ModelFactoryInterface::class);
        $this->podcastSyncer    = $this->mock(PodcastSyncerInterface::class);
        $this->privilegeChecker = $this->mock(PrivilegeCheckerInterface::class);

        $this->subject = new PodcastEpisodeUpdate8Method(
            $this->configContainer,
            $this->modelFactory,
            $this->podcastSyncer,
            $this->privilegeChecker
        );
    }

    /**
     * @param array<string, string> $input
     */
    private function callHandler(User $user, array $input): ResponseInterface
    {
        return $this->subject->handle(
            $this->mock(GatekeeperInterface::class),
            $this->mock(ResponseInterface::class),
            $this->mock(ApiOutputInterface::class),
            $input,
            $user,
            8
        );
    }

    private function mockAccess(MockInterface $user, bool $granted): void
    {
        $user->shouldReceive('getId')->withNoArgs()->once()->andReturn(42);

        $this->privilegeChecker->shouldReceive('check')
            ->with(AccessTypeEnum::INTERFACE, AccessLevelEnum::CONTENT_MANAGER, 42)
            ->once()
            ->andReturn($granted);
    }

    private function mockPodcastEnabled(): void
    {
        $this->configContainer->shouldReceive('get')->with(ConfigurationKeyEnum::PODCAST)->once()->andReturnTrue();
    }
}
