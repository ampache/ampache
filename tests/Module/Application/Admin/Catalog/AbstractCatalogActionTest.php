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
 */

namespace Ampache\Module\Application\Admin\Catalog;

use Ampache\Config\AmpConfig;
use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Util\UiInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

class AbstractCatalogActionTest extends TestCase
{
    private ConfigContainerInterface&MockObject $configContainer;
    private GuiGatekeeperInterface&MockObject $gatekeeper;
    private ServerRequestInterface&MockObject $request;
    private CleanAllCatalogsAction $subject;
    private UiInterface&MockObject $ui;

    /**
     * A link on another site must not be able to start a catalog worker with the manager's session.
     */
    public function testRunRefusesARequestThatCameFromAnotherSite(): void
    {
        $_SERVER['HTTP_REFERER'] = 'https://evil.example/attack.html';

        $this->ui->expects(static::never())->method('showHeader');

        $this->expectException(AccessDeniedException::class);

        $this->subject->run($this->request, $this->gatekeeper);
    }

    public function testRunRefusesARequestWithNoReferer(): void
    {
        unset($_SERVER['HTTP_REFERER']);

        $this->ui->expects(static::never())->method('showHeader');

        $this->expectException(AccessDeniedException::class);

        $this->subject->run($this->request, $this->gatekeeper);
    }

    public function testRunStartsTheWorkerForARequestFromTheSameSiteAndHandsItAToken(): void
    {
        $_SERVER['HTTP_REFERER'] = 'https://ampache.test/admin/catalog.php';

        $this->gatekeeper->method('mayAccess')->willReturn(true);
        $this->configContainer->method('getWebPath')->willReturn('https://ampache.test/admin');
        $this->ui->expects(static::once())->method('showHeader');

        ob_start();

        try {
            $this->subject->run($this->request, $this->gatekeeper);
        } finally {
            $output = (string) ob_get_clean();
        }

        static::assertStringContainsString('worker=catalog&action=clean_all_catalogs', $output);
        static::assertStringContainsString('&form_validation=', $output);
        static::assertSame(['catalog_worker'], array_column($_SESSION['forms'], 'name'));
    }

    protected function setUp(): void
    {
        $_SESSION = [];
        AmpConfig::set('web_path', 'https://ampache.test', true);
        AmpConfig::set('ajax_load', true, true);

        $this->configContainer = $this->createMock(ConfigContainerInterface::class);
        $this->gatekeeper      = $this->createMock(GuiGatekeeperInterface::class);
        $this->request         = $this->createMock(ServerRequestInterface::class);
        $this->ui              = $this->createMock(UiInterface::class);

        $this->subject = new CleanAllCatalogsAction($this->ui, $this->configContainer);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_REFERER']);
        $_SESSION = [];
        AmpConfig::set('web_path', '', true);
        AmpConfig::set('ajax_load', false, true);
    }
}
