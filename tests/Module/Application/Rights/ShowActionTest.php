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

namespace Ampache\Module\Application\Rights;

use Ampache\Config\ConfigContainer;
use Ampache\Gui\Preferences\PreferenceHelpCatalog;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Authorization\Rights\RightsEvaluator;
use Ampache\Module\Authorization\Rights\RightsMatrix;
use Ampache\Module\Database\database_object;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\User;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

class ShowActionTest extends TestCase
{
    public function testNobodySignedInIsRefused(): void
    {
        $gatekeeper = $this->createStub(GuiGatekeeperInterface::class);
        $gatekeeper->method('getUser')->willReturn(null);

        $this->expectException(AccessDeniedException::class);

        $this->createSubject($this->createStub(UiInterface::class))->run($this->createStub(ServerRequestInterface::class), $gatekeeper);
    }

    public function testTheAccountSeesItsOwnRights(): void
    {
        $user           = $this->createStub(User::class);
        $user->username = 'alice';
        $user->access   = 25;
        $user->method('getId')->willReturn(3);

        // Preference::get_by_user() reads its cache before the database
        foreach (new RightsMatrix()->settings() as $setting) {
            database_object::add_to_cache('get_by_user-' . $setting, -1, ['1']);
            database_object::add_to_cache('get_by_user-' . $setting, 3, ['1']);
        }

        $gatekeeper = $this->createStub(GuiGatekeeperInterface::class);
        $gatekeeper->method('getUser')->willReturn($user);

        $ui = $this->createMock(UiInterface::class);
        $ui->expects(self::once())
            ->method('showBoxTop')
            ->with('Your Rights');

        ob_start();
        try {
            $this->createSubject($ui)->run($this->createStub(ServerRequestInterface::class), $gatekeeper);
        } finally {
            $output = (string) ob_get_clean();
        }

        self::assertStringContainsString('You are alice, with the rights of: User (access level 25)', $output);
        self::assertStringContainsString('id="rights_mine"', $output);
        // the guards are for the generated documentation, not for the page
        self::assertStringNotContainsString('WithdrawnFilter::seesWithdrawn', $output);
    }

    protected function tearDown(): void
    {
        database_object::clear_cache();
    }

    private function createSubject(UiInterface $ui): ShowAction
    {
        $matrix = new RightsMatrix();

        return new ShowAction($ui, $matrix, new RightsEvaluator(new ConfigContainer([]), $matrix), new PreferenceHelpCatalog());
    }
}
