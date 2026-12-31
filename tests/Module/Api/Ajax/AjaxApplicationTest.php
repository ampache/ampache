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

namespace Ampache\Module\Api\Ajax;

use Ampache\Config\AmpConfig;
use Ampache\MockeryTestCase;
use Ampache\Module\Api\Ajax\Handler\AjaxHandlerInterface;
use Ampache\Module\Api\Ajax\Handler\CatalogAjaxHandler;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Repository\Model\User;
use Psr\Container\ContainerInterface;

class AjaxApplicationTest extends MockeryTestCase
{
    /** @var array<string, mixed> */
    private array $savedRequest = [];

    /** @var array<string, mixed> */
    private array $savedServer = [];

    private mixed $savedUser    = null;
    private mixed $savedWebPath = null;

    public function testAStateChangingActionFromAnotherSiteIsRefused(): void
    {
        $_SERVER['HTTP_REFERER'] = 'https://evil.example/page';

        $container = $this->mock(ContainerInterface::class);
        $container->shouldNotReceive('get');

        $this->expectException(AccessDeniedException::class);

        $this->runAction($container);
    }

    public function testAStateChangingActionFromTheSameSiteIsHandled(): void
    {
        $_SERVER['HTTP_REFERER'] = 'https://music.example/browse.php';

        $handler = $this->mock(AjaxHandlerInterface::class);
        $handler->expects('handle');
        $container = $this->mock(ContainerInterface::class);
        $container->expects('get')->with(CatalogAjaxHandler::class)->andReturn($handler);

        $this->runAction($container);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['', 'basket'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['localplay', 'command'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['localplay', 'repeat'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['localplay', 'random'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['localplay', 'seek'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['user', 'flip_follow'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['album', 'flip_state'])]
    public function testEveryHandlerRefusesAStateChangeFromAnotherSite(string $page, string $action): void
    {
        $_SERVER['HTTP_REFERER'] = 'https://evil.example/page';
        $_REQUEST                = ['page' => $page, 'action' => $action];

        $container = $this->mock(ContainerInterface::class);
        $container->shouldNotReceive('get');

        $this->expectException(AccessDeniedException::class);

        $this->runAction($container);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->savedServer   = $_SERVER;
        $this->savedRequest  = $_REQUEST;
        $this->savedWebPath  = AmpConfig::get('web_path');
        $this->savedUser     = $GLOBALS['user'] ?? null;

        $_REQUEST            = ['page' => 'catalog', 'action' => 'flip_state', 'catalog_id' => '1'];
        $GLOBALS['user']     = $this->mock(User::class);
        AmpConfig::set('web_path', 'https://music.example', true);
    }

    protected function tearDown(): void
    {
        $_SERVER  = $this->savedServer;
        $_REQUEST = $this->savedRequest;
        AmpConfig::set('web_path', $this->savedWebPath, true);
        if ($this->savedUser === null) {
            unset($GLOBALS['user']);
        } else {
            $GLOBALS['user'] = $this->savedUser;
        }

        parent::tearDown();
    }

    private function runAction(ContainerInterface $container): void
    {
        new AjaxApplication($container)->run();
    }
}
