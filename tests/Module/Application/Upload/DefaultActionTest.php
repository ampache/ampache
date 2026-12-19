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

namespace Ampache\Module\Application\Upload;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Util\AjaxUriRetrieverInterface;
use Ampache\Module\Util\UiInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

class DefaultActionTest extends TestCase
{
    private ConfigContainerInterface&MockObject $configContainer;
    private GuiGatekeeperInterface&MockObject $gatekeeper;
    private DefaultAction $subject;
    private UiInterface&MockObject $ui;

    /**
     * @return iterable<string, array{int, AccessLevelEnum}>
     */
    public static function provideConfiguredLevels(): iterable
    {
        yield 'user' => [25, AccessLevelEnum::USER];
        yield 'content manager' => [50, AccessLevelEnum::CONTENT_MANAGER];
        yield 'admin' => [100, AccessLevelEnum::ADMIN];
        yield 'a level that does not exist falls back to user' => [33, AccessLevelEnum::USER];
    }

    #[RunInSeparateProcess]
    public function testABodyLargerThanPhpAcceptsAnswersWithTheUploadErrorAndNoPage(): void
    {
        if (return_bytes((string) ini_get('post_max_size')) <= 0) {
            self::markTestSkipped('post_max_size is unlimited');
        }

        $this->arrange(true, 25, true);
        $this->ui->expects(self::never())->method('showHeader');

        $_SERVER['CONTENT_LENGTH']  = (string) PHP_INT_MAX;
        $_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
        $this->expectOutputString('{"status":"error"}');
        // the error answer throws away whatever the page had buffered so far
        ob_start();

        self::assertNull($this->subject->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper));
    }

    public function testAnUploadIsRefusedInDemoMode(): void
    {
        $this->arrange(true, 25, true, true);
        $_REQUEST['upload_action'] = 'upload';

        $this->expectException(AccessDeniedException::class);

        $this->subject->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper);
    }

    #[DataProvider('provideConfiguredLevels')]
    public function testThePageAsksForTheConfiguredLevel(int $configured, AccessLevelEnum $expected): void
    {
        $this->configContainer->method('isFeatureEnabled')
            ->willReturnCallback(static fn(string $key): bool => $key === ConfigurationKeyEnum::ALLOW_UPLOAD);
        $this->configContainer->method('getInt')->with(ConfigurationKeyEnum::UPLOAD_ACCESS_LEVEL)->willReturn($configured);
        $this->configContainer->method('get')->willReturn(0);

        $this->gatekeeper->expects(self::once())
            ->method('mayAccess')
            ->with(AccessTypeEnum::INTERFACE, $expected)
            ->willReturn(true);

        $this->expectOutputRegex('/upload_catalog/');

        $this->subject->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper);
    }

    public function testThePageIsRefusedBelowTheConfiguredLevel(): void
    {
        $this->arrange(true, 50, false);

        $this->expectException(AccessDeniedException::class);

        $this->subject->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper);
    }

    public function testThePageIsRefusedWhenTheLevelIsSetToNobody(): void
    {
        $this->arrange(true, 0, true);

        $this->expectException(AccessDeniedException::class);

        $this->subject->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper);
    }

    public function testThePageIsRefusedWhenUploadsAreOff(): void
    {
        $this->arrange(false, 25, true);

        $this->expectException(AccessDeniedException::class);

        $this->subject->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper);
    }

    public function testThePageSaysSoWhenNoUploadCatalogIsSet(): void
    {
        $this->arrange(true, 25, true);

        $this->ui->expects(self::once())->method('showHeader');
        $this->ui->expects(self::once())->method('showFooter');
        $this->expectOutputRegex('/Not Found: upload_catalog.*upload-catalogs/s');

        self::assertNull($this->subject->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper));
    }

    protected function setUp(): void
    {
        $this->configContainer = $this->createMock(ConfigContainerInterface::class);
        $this->gatekeeper      = $this->createMock(GuiGatekeeperInterface::class);
        $this->ui              = $this->createMock(UiInterface::class);

        unset($_REQUEST['upload_action'], $_SERVER['CONTENT_LENGTH']);

        $this->subject = new DefaultAction(
            $this->configContainer,
            $this->ui,
            $this->createStub(AjaxUriRetrieverInterface::class)
        );
    }

    protected function tearDown(): void
    {
        unset($_REQUEST['upload_action'], $_SERVER['CONTENT_LENGTH']);
    }

    private function arrange(bool $allowUpload, int $level, bool $mayAccess, bool $demoMode = false): void
    {
        $this->configContainer->method('isFeatureEnabled')->willReturnMap([
            [ConfigurationKeyEnum::ALLOW_UPLOAD, $allowUpload],
            [ConfigurationKeyEnum::DEMO_MODE, $demoMode],
        ]);
        $this->configContainer->method('getInt')->willReturn($level);
        // no upload catalog
        $this->configContainer->method('get')->willReturn(-1);
        $this->gatekeeper->method('mayAccess')->willReturn($mayAccess);
    }
}
