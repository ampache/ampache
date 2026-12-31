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
use Ampache\Module\Api\Exception\ErrorCodeEnum;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserRepositoryInterface;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class UserDelete8MethodTest extends MockeryTestCase
{
    private mixed $previousDic = null;

    /**
     * @return array<string, array{string, string}> the parameter naming the user, and its value
     */
    public static function parameters(): array
    {
        return ['filter' => ['filter', 'target'], 'username' => ['username', 'target']];
    }

    #[DataProvider('parameters')]
    public function testAMissingUserIsNotFoundAgainstTheParameter(string $parameter, string $value): void
    {
        $output = $this->mock(ApiOutputInterface::class);
        $output->shouldReceive('error')->with(8, ErrorCodeEnum::NOT_FOUND, 'Not Found: target', 'user_delete', $parameter)->once()->andReturn('err');

        $this->handle($output, null, [$parameter => $value]);
    }

    #[DataProvider('parameters')]
    public function testAnAdminIsRefusedAgainstTheParameter(string $parameter, string $value): void
    {
        $target           = $this->mock(User::class);
        $target->username = 'target';
        $target->access   = 100;
        $target->shouldNotReceive('delete');
        $output = $this->mock(ApiOutputInterface::class);
        $output->shouldReceive('error')->with(8, ErrorCodeEnum::FAILED_ACCESS_CHECK, 'Access Denied', 'user_delete', $parameter)->once()->andReturn('err');

        $this->handle($output, $target, [$parameter => $value]);
    }

    // a caller deleting their own account is refused like an admin, and the account stays
    public function testDeletingYourselfIsRefused(): void
    {
        $target           = $this->mock(User::class);
        $target->username = 'admin';
        $target->access   = 25;
        $target->shouldNotReceive('delete');
        $output = $this->mock(ApiOutputInterface::class);
        $output->shouldReceive('error')->with(8, ErrorCodeEnum::FAILED_ACCESS_CHECK, 'Access Denied', 'user_delete', 'username')->once()->andReturn('err');

        $this->handle($output, $target, ['username' => 'target']);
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
    private function handle(ApiOutputInterface $output, ?User $target, array $input): void
    {
        $users = $this->mock(UserRepositoryInterface::class);
        $users->shouldReceive('findByUsername')->with('target')->andReturn($target);
        $dic = $this->mock(ContainerInterface::class);
        $dic->shouldReceive('get')->with(UserRepositoryInterface::class)->andReturn($users);

        $this->previousDic = $GLOBALS['dic'] ?? null;
        $GLOBALS['dic']    = $dic;

        $privileges = $this->mock(PrivilegeCheckerInterface::class);
        $privileges->shouldReceive('check')->andReturnTrue();

        $response = $this->mock(ResponseInterface::class);
        $stream   = $this->mock(StreamInterface::class);
        $response->shouldReceive('getBody')->andReturn($stream);
        $stream->shouldReceive('write')->with('err')->once();

        $caller = $this->mock(User::class);
        $caller->shouldReceive('getId')->andReturn(1);
        $caller->username = 'admin';

        new UserDelete8Method($privileges)->handle(
            $this->mock(GatekeeperInterface::class),
            $response,
            $output,
            ['api_format' => 'json', 'auth' => 'some-auth'] + $input,
            $caller,
            8
        );
    }
}
