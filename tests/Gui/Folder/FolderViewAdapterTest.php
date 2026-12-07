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

namespace Ampache\Gui\Folder;

use Ampache\Config\ConfigContainerInterface;
use Ampache\MockeryTestCase;
use Ampache\Module\Authorization\Check\FunctionCheckerInterface;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Util\ZipHandlerInterface;
use Ampache\Repository\Model\Folder;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Song;

class FolderViewAdapterTest extends MockeryTestCase
{
    // the edit button of a song listed in a folder follows the rule the edit action applies
    public function testIsEditableAsksWhetherTheUploadMayBeEdited(): void
    {
        $gatekeeper = $this->mock(GuiGatekeeperInterface::class);
        $song       = $this->mock(Song::class);

        $song->shouldReceive('get_user_owner')->withNoArgs()->once()->andReturn(42);
        $gatekeeper->shouldReceive('mayEditUpload')->with(42)->once()->andReturnFalse();

        self::assertFalse($this->createSubject($gatekeeper, $song, 'song')->isEditable());
    }

    public function testIsEditableIsFalseForAFolder(): void
    {
        $gatekeeper = $this->mock(GuiGatekeeperInterface::class);
        $gatekeeper->shouldNotReceive('mayEditUpload');

        self::assertFalse($this->createSubject($gatekeeper, $this->mock(Folder::class), 'folder')->isEditable());
    }

    private function createSubject(GuiGatekeeperInterface $gatekeeper, Folder|Song $object, string $objectType): FolderViewAdapter
    {
        return new FolderViewAdapter(
            $this->mock(ConfigContainerInterface::class),
            $this->mock(ModelFactoryInterface::class),
            $this->mock(ZipHandlerInterface::class),
            $this->mock(FunctionCheckerInterface::class),
            $gatekeeper,
            $this->mock(Folder::class),
            $object,
            $objectType,
        );
    }
}
