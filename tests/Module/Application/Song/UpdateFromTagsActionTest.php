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

namespace Ampache\Module\Application\Song;

use Ampache\Config\ConfigContainerInterface;
use Ampache\MockeryTestCase;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Application\Exception\ObjectNotFoundException;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Catalog\SingleItemUpdaterInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Song;
use Mockery\MockInterface;
use Override;
use Psr\Http\Message\ServerRequestInterface;

class UpdateFromTagsActionTest extends MockeryTestCase
{
    private GuiGatekeeperInterface&MockInterface $gatekeeper;
    private ModelFactoryInterface&MockInterface $modelFactory;
    private ServerRequestInterface&MockInterface $request;
    private SingleItemUpdaterInterface&MockInterface $singleItemUpdater;
    private Song&MockInterface $song;
    private UpdateFromTagsAction $subject;

    public function testRunIsNotFoundBeforeAnyRightIsRead(): void
    {
        $this->song->shouldReceive('isNew')->withNoArgs()->once()->andReturnTrue();
        $this->gatekeeper->shouldNotReceive('mayEditUpload');

        $this->expectException(ObjectNotFoundException::class);

        $this->subject->run($this->request, $this->gatekeeper);
    }

    public function testRunRefusesWhoMayNotEditTheUpload(): void
    {
        $this->song->shouldReceive('isNew')->withNoArgs()->once()->andReturnFalse();
        $this->song->shouldReceive('get_user_owner')->withNoArgs()->once()->andReturn(24);
        $this->gatekeeper->shouldReceive('mayEditUpload')->with(24)->once()->andReturnFalse();
        $this->singleItemUpdater->shouldNotReceive('update');

        $this->expectException(AccessDeniedException::class);

        $this->subject->run($this->request, $this->gatekeeper);
    }

    #[Override]
    protected function setUp(): void
    {
        $this->gatekeeper        = $this->mock(GuiGatekeeperInterface::class);
        $this->modelFactory      = $this->mock(ModelFactoryInterface::class);
        $this->request           = $this->mock(ServerRequestInterface::class);
        $this->singleItemUpdater = $this->mock(SingleItemUpdaterInterface::class);
        $this->song              = $this->mock(Song::class);

        $this->request->shouldReceive('getQueryParams')->withNoArgs()->once()->andReturn(['song_id' => '666']);
        $this->modelFactory->shouldReceive('createSong')->with(666)->once()->andReturn($this->song);

        $this->subject = new UpdateFromTagsAction(
            $this->modelFactory,
            $this->mock(UiInterface::class),
            $this->mock(ConfigContainerInterface::class),
            $this->singleItemUpdater
        );
    }
}
