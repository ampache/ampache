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

namespace Ampache\Module\Application\Artist;

use Ampache\Config\ConfigContainerInterface;
use Ampache\MockeryTestCase;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Application\Exception\ObjectNotFoundException;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Catalog\SingleItemUpdaterInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\ModelFactoryInterface;
use Mockery\MockInterface;
use Override;
use Psr\Http\Message\ServerRequestInterface;

class UpdateFromTagsActionTest extends MockeryTestCase
{
    private ConfigContainerInterface|MockInterface|null $configContainer;
    private ModelFactoryInterface|MockInterface|null $modelFactory;
    private SingleItemUpdaterInterface|MockInterface|null $singleItemUpdater;
    private ?UpdateFromTagsAction $subject;
    private UiInterface|MockInterface|null $ui;

    public function testRunIsNotFoundBeforeAnyRightIsRead(): void
    {
        $request    = $this->mock(ServerRequestInterface::class);
        $gatekeeper = $this->mock(GuiGatekeeperInterface::class);
        $item       = $this->mock(Artist::class);

        $request->shouldReceive('getQueryParams')->withNoArgs()->once()->andReturn(['artist' => '666']);
        $this->modelFactory->shouldReceive('createArtist')->with(666)->once()->andReturn($item);
        $item->shouldReceive('isNew')->withNoArgs()->once()->andReturnTrue();
        $gatekeeper->shouldNotReceive('mayEditUpload');

        $this->expectException(ObjectNotFoundException::class);

        $this->subject->run($request, $gatekeeper);
    }

    public function testRunRefusesWhoMayNotEditTheUpload(): void
    {
        $request    = $this->mock(ServerRequestInterface::class);
        $gatekeeper = $this->mock(GuiGatekeeperInterface::class);
        $artist     = $this->mock(Artist::class);

        $request->shouldReceive('getQueryParams')->withNoArgs()->once()->andReturn(['artist' => '666']);
        $this->modelFactory->shouldReceive('createArtist')->with(666)->once()->andReturn($artist);
        $artist->shouldReceive('isNew')->withNoArgs()->once()->andReturnFalse();
        $artist->shouldReceive('get_user_owner')->withNoArgs()->once()->andReturn(24);
        $gatekeeper->shouldReceive('mayEditUpload')->with(24)->once()->andReturnFalse();
        $this->singleItemUpdater->shouldNotReceive('update');

        $this->expectException(AccessDeniedException::class);

        $this->subject->run($request, $gatekeeper);
    }

    public function testRunRenders(): void
    {
        $request    = $this->mock(ServerRequestInterface::class);
        $gatekeeper = $this->mock(GuiGatekeeperInterface::class);
        $artist     = $this->mock(Artist::class);

        $artistId = 666;
        $webPath  = 'some-web-path';

        $request->shouldReceive('getQueryPArams')
            ->withNoArgs()
            ->once()
            ->andReturn(['artist' => (string) $artistId]);

        $this->modelFactory->shouldReceive('createArtist')
            ->with($artistId)
            ->once()
            ->andReturn($artist);

        $artist->shouldReceive('isNew')
            ->withNoArgs()
            ->once()
            ->andReturnFalse();

        $artist->shouldReceive('get_user_owner')
            ->withNoArgs()
            ->once()
            ->andReturn(24);

        $gatekeeper->shouldReceive('mayEditUpload')
            ->with(24)
            ->once()
            ->andReturnTrue();

        $this->ui->shouldReceive('showHeader')
            ->withNoArgs()
            ->once();
        $this->singleItemUpdater->shouldReceive('update')
            ->once()
            ->andReturn('some-target-url');
        $this->ui->shouldReceive('showQueryStats')
            ->withNoArgs()
            ->once();
        $this->ui->shouldReceive('showFooter')
            ->withNoArgs()
            ->once();

        $this->configContainer->shouldReceive('getWebPath')
            ->withNoArgs()
            ->once()
            ->andReturn($webPath);

        ob_start();

        try {
            $result = $this->subject->run($request, $gatekeeper);
        } finally {
            $output = (string) ob_get_clean();
        }

        self::assertNull($result);
        self::assertNotSame('', $output);
    }

    #[Override]
    protected function setUp(): void
    {
        $this->modelFactory      = $this->mock(ModelFactoryInterface::class);
        $this->configContainer   = $this->mock(ConfigContainerInterface::class);
        $this->singleItemUpdater = $this->mock(SingleItemUpdaterInterface::class);
        $this->ui                = $this->mock(UiInterface::class);

        $this->subject = new UpdateFromTagsAction(
            $this->modelFactory,
            $this->configContainer,
            $this->ui,
            $this->singleItemUpdater
        );
    }
}
