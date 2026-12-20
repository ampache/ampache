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

namespace Ampache\Module\Application\Register;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\MockeryTestCase;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Repository\UserRepositoryInterface;
use Mockery\MockInterface;
use Psr\Http\Message\ServerRequestInterface;

class ValidateActionTest extends MockeryTestCase
{
    private ConfigContainerInterface&MockInterface $configContainer;

    /** @var array<string, mixed> */
    private array $savedGet = [];

    private UserRepositoryInterface&MockInterface $userRepository;

    public function testAWrongCodeChangesNothing(): void
    {
        $this->arrange(false);
        $_GET['auth'] = 'wrong';
        $this->userRepository->shouldNotReceive('activateByUsername');
        $this->userRepository->shouldNotReceive('clearValidationByUsername');

        $this->runAction();
    }

    public function testConfirmingEmailEnablesTheAccount(): void
    {
        $this->arrange(false);
        $this->userRepository->expects('activateByUsername')->with('bob');

        $this->runAction();
    }

    public function testConfirmingEmailKeepsAnAccountAwaitingAdminDisabled(): void
    {
        $this->arrange(true);
        $this->userRepository->expects('clearValidationByUsername')->with('bob');
        $this->userRepository->shouldNotReceive('activateByUsername');

        $this->runAction();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->savedGet        = $_GET;
        $this->configContainer = $this->mock(ConfigContainerInterface::class);
        $this->userRepository  = $this->mock(UserRepositoryInterface::class);
    }

    protected function tearDown(): void
    {
        $_GET = $this->savedGet;

        parent::tearDown();
    }

    private function arrange(bool $adminRequired): void
    {
        $_GET = ['username' => 'bob', 'auth' => 'code123'];

        $this->configContainer->allows('isFeatureEnabled')->with(ConfigurationKeyEnum::ALLOW_PUBLIC_REGISTRATION)->andReturn(true);
        $this->configContainer->allows('isFeatureEnabled')->with(ConfigurationKeyEnum::ADMIN_ENABLE_REQUIRED)->andReturn($adminRequired);
        $this->userRepository->allows('getValidationByUsername')->with('bob')->andReturn('code123');
    }

    private function runAction(): void
    {
        ob_start();
        (new ValidateAction($this->configContainer, $this->userRepository))->run(
            $this->mock(ServerRequestInterface::class),
            $this->mock(GuiGatekeeperInterface::class)
        );
        ob_end_clean();
    }
}
