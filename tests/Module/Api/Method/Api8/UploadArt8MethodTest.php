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
use Ampache\Module\Database\Query\Smartlist;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\User;
use Mockery\MockInterface;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * The insert itself goes through Art::insert() and the database, so only the guards are exercised.
 */
class UploadArt8MethodTest extends MockeryTestCase
{
    private ConfigContainerInterface|MockInterface|null $configContainer;
    private MockInterface|ModelFactoryInterface|null $modelFactory;
    private MockInterface|PrivilegeCheckerInterface|null $privilegeChecker;
    private ?UploadArt8Method $subject;

    public function testHandleChecksAccessBeforeAnythingElse(): void
    {
        $user = $this->mock(User::class);
        $user->shouldReceive('getId')->andReturn(1);
        $this->privilegeChecker->shouldReceive('check')->with(AccessTypeEnum::INTERFACE, AccessLevelEnum::USER, 1)->once()->andReturnFalse();

        $this->expectException(AccessFailedException::class);

        $this->callHandler($user, []);
    }

    public function testHandleRefusesAnObjectOwnedBySomeoneElse(): void
    {
        $user      = $this->userWithAccess();
        $smartlist = $this->mock(Smartlist::class);

        $this->modelFactory->shouldReceive('createSmartlist')->with(5, $user)->once()->andReturn($smartlist);
        $smartlist->shouldReceive('isNew')->once()->andReturnFalse();
        $smartlist->shouldReceive('get_user_owner')->once()->andReturn(99);
        $this->privilegeChecker->shouldReceive('check')->with(AccessTypeEnum::INTERFACE, AccessLevelEnum::CONTENT_MANAGER, 1)->once()->andReturnFalse();

        $this->expectException(AccessFailedException::class);

        $this->callHandler($user, ['type' => 'search', 'filter' => '5']);
    }

    public function testHandleRefusesATypeThatHasNoArt(): void
    {
        $output   = $this->mock(ApiOutputInterface::class);
        $response = $this->mock(ResponseInterface::class);
        $stream   = $this->mock(StreamInterface::class);

        $output->shouldReceive('error')
            ->with(8, ErrorCodeEnum::BAD_REQUEST, 'Bad Request: user', UploadArt8Method::ACTION, 'type')
            ->once()
            ->andReturn('error-result');
        $response->shouldReceive('getBody')->once()->andReturn($stream);
        $stream->shouldReceive('write')->with('error-result')->once();

        self::assertSame(
            $response,
            $this->subject->handle(
                $this->mock(GatekeeperInterface::class),
                $response,
                $output,
                ['type' => 'user', 'filter' => '5', 'api_format' => 'json', 'auth' => 'some-auth'],
                $this->userWithAccess(),
                8
            )
        );
    }

    public function testHandleThrowsIfFilterIsMissing(): void
    {
        $this->expectException(RequestParamMissingException::class);

        $this->callHandler($this->userWithAccess(), ['type' => 'album']);
    }

    public function testHandleThrowsIfTheFeatureIsDisabled(): void
    {
        $this->configContainer->shouldReceive('get')->with(ConfigurationKeyEnum::PODCAST)->once()->andReturnFalse();

        $this->expectException(AccessDeniedException::class);

        $this->callHandler($this->userWithAccess(), ['type' => 'podcast', 'filter' => '5']);
    }

    public function testHandleThrowsIfTheSmartlistIsNotFound(): void
    {
        $user      = $this->userWithAccess();
        $smartlist = $this->mock(Smartlist::class);

        $this->modelFactory->shouldReceive('createSmartlist')->with(5, $user)->once()->andReturn($smartlist);
        $smartlist->shouldReceive('isNew')->once()->andReturnTrue();

        $this->expectException(ResultEmptyException::class);

        $this->callHandler($user, ['type' => 'smartlist', 'filter' => 'smart_5']);
    }

    public function testHandleThrowsIfTypeIsMissing(): void
    {
        $this->expectException(RequestParamMissingException::class);

        $this->callHandler($this->userWithAccess(), ['filter' => '5']);
    }

    #[Override]
    protected function setUp(): void
    {
        $this->configContainer  = $this->mock(ConfigContainerInterface::class);
        $this->modelFactory     = $this->mock(ModelFactoryInterface::class);
        $this->privilegeChecker = $this->mock(PrivilegeCheckerInterface::class);

        $this->subject = new UploadArt8Method(
            $this->privilegeChecker,
            $this->modelFactory,
            $this->configContainer,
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
            array_merge(['api_format' => 'json', 'auth' => 'some-auth'], $input),
            $user,
            8
        );
    }

    private function userWithAccess(): User&MockInterface
    {
        $user = $this->mock(User::class);
        $user->shouldReceive('getId')->andReturn(1);
        $this->privilegeChecker->shouldReceive('check')->with(AccessTypeEnum::INTERFACE, AccessLevelEnum::USER, 1)->once()->andReturnTrue();

        return $user;
    }
}
