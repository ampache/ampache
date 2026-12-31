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
use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Module\Statistics\Stats;
use Ampache\Module\User\Authorization\UserKeyGeneratorInterface;
use Ampache\Module\User\UserStateTogglerInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserRepositoryInterface;
use Mockery\MockInterface;
use Override;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use ReflectionClass;

class UserEdit8MethodTest extends MockeryTestCase
{
    private ApiOutputInterface|MockInterface|null $output;
    private mixed $previousDic = null;
    private ?UserEdit8Method $subject;
    private User|MockInterface|null $target;
    private UserStateTogglerInterface|MockInterface|null $toggler;

    public function testAnAdminPasswordIsRefusedAgainstThePassword(): void
    {
        $this->target->access = 100;
        $this->target->shouldNotReceive('update_password');
        $this->output->shouldReceive('error')->with(8, ErrorCodeEnum::FAILED_ACCESS_CHECK, 'Access Denied', 'user_edit', 'password')->once()->andReturn('err');
        $this->output->shouldNotReceive('success');

        $this->handle(['password' => 'secret']);
    }

    public function testAnEmptyValueClearsTheField(): void
    {
        $this->target->shouldReceive('update_email')->with('')->once();
        $this->target->shouldReceive('update_website')->with('')->once();
        $this->target->shouldReceive('update_city')->with('')->once();
        $this->output->shouldReceive('success')->once()->andReturn('ok');

        $this->handle(['email' => '', 'website' => '', 'city' => '']);
    }

    public function testAnInvalidEmailIsRefusedAndNothingIsWritten(): void
    {
        $this->target->shouldNotReceive('update_email');
        $this->target->shouldNotReceive('update_fullname');
        $this->output->shouldReceive('error')->with(8, ErrorCodeEnum::BAD_REQUEST, 'Bad Request: email', 'user_edit', 'email')->once()->andReturn('err');
        $this->output->shouldNotReceive('success');

        $this->handle(['email' => 'not-an-address', 'fullname' => 'New Name']);
    }

    public function testAnInvalidWebsiteIsRefused(): void
    {
        $this->target->shouldNotReceive('update_website');
        $this->output->shouldReceive('error')->with(8, ErrorCodeEnum::BAD_REQUEST, 'Bad Request: website', 'user_edit', 'website')->once()->andReturn('err');

        $this->handle(['website' => 'not a url']);
    }

    public function testDisableOneDisablesTheAccountBeingEdited(): void
    {
        $this->target->disabled = false;
        $this->toggler->shouldReceive('disable')->with($this->target)->once();
        $this->toggler->shouldNotReceive('enable');
        $this->output->shouldReceive('success')->once()->andReturn('ok');

        $this->handle(['disable' => '1']);
    }

    public function testDisableZeroEnablesTheAccountBeingEditedNotTheCaller(): void
    {
        $this->target->disabled = true;
        $this->toggler->shouldReceive('enable')->with($this->target)->once();
        $this->toggler->shouldNotReceive('disable');
        $this->output->shouldReceive('success')->once()->andReturn('ok');

        $this->handle(['disable' => '0']);
    }

    #[Override]
    protected function setUp(): void
    {
        $this->toggler = $this->mock(UserStateTogglerInterface::class);
        $this->output  = $this->mock(ApiOutputInterface::class);

        $this->target           = $this->mock(User::class);
        $this->target->access   = 25;
        $this->target->disabled = false;
        $this->target->shouldReceive('getId')->andReturn(7);

        $users = $this->mock(UserRepositoryInterface::class);
        $users->shouldReceive('findByUsername')->with('target')->andReturn($this->target);
        $dic = $this->mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(UserRepositoryInterface::class)->andReturn($users);

        $this->previousDic = $GLOBALS['dic'] ?? null;
        $GLOBALS['dic']    = $dic;

        $privileges = $this->mock(PrivilegeCheckerInterface::class);
        $privileges->shouldReceive('check')->andReturnTrue();

        $this->subject = new UserEdit8Method(
            $this->mock(ConfigContainerInterface::class)->shouldIgnoreMissing(),
            $privileges,
            $this->mock(UserKeyGeneratorInterface::class),
            $this->toggler,
            new ReflectionClass(Stats::class)->newInstanceWithoutConstructor(),
        );
    }

    #[Override]
    protected function tearDown(): void
    {
        $GLOBALS['dic'] = $this->previousDic;

        parent::tearDown();
    }

    /**
     * @param array<string, string> $input
     */
    private function handle(array $input): void
    {
        $response = $this->mock(ResponseInterface::class);
        $stream   = $this->mock(StreamInterface::class);
        $response->shouldReceive('getBody')->andReturn($stream);
        $stream->shouldReceive('write');

        $caller = $this->mock(User::class);
        $caller->shouldReceive('getId')->andReturn(1);
        $caller->disabled = false;

        $this->subject->handle(
            $this->mock(GatekeeperInterface::class),
            $response,
            $this->output,
            ['filter' => 'target', 'api_format' => 'json', 'auth' => 'some-auth'] + $input,
            $caller,
            8
        );
    }
}
