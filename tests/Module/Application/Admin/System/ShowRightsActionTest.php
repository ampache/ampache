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

namespace Ampache\Module\Application\Admin\System;

use Ampache\Config\ConfigContainer;
use Ampache\Gui\Preferences\PreferenceHelpCatalog;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Authorization\Rights\RightsEvaluator;
use Ampache\Module\Authorization\Rights\RightsMatrix;
use Ampache\Module\Database\database_object;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\UserRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

class ShowRightsActionTest extends TestCase
{
    public function testOnlyAnAdministratorSeesTheMatrix(): void
    {
        $gatekeeper = $this->createStub(GuiGatekeeperInterface::class);
        $gatekeeper->method('mayAdminister')->willReturn(false);

        $this->expectException(AccessDeniedException::class);

        $this->createSubject($this->createStub(UiInterface::class))->run($this->createStub(ServerRequestInterface::class), $gatekeeper);
    }

    public function testTheNameAskedForIsEscapedInTheTitle(): void
    {
        // Preference::get_by_user() reads its cache before the database
        foreach (new RightsMatrix()->settings() as $setting) {
            database_object::add_to_cache('get_by_user-' . $setting, -1, ['1']);
        }

        $gatekeeper = $this->createStub(GuiGatekeeperInterface::class);
        $gatekeeper->method('mayAdminister')->willReturn(true);

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['username' => '<b>x</b>']);

        $ui = $this->createMock(UiInterface::class);
        $ui->expects(self::once())
            ->method('showBoxTop')
            ->with('No user named &lt;b&gt;x&lt;/b&gt;, every level shown');

        ob_start();
        try {
            $this->createSubject($ui)->run($request, $gatekeeper);
        } finally {
            $output = (string) ob_get_clean();
        }

        // the form keeps the name, escaped by the view
        self::assertStringContainsString('value="&lt;b&gt;x&lt;/b&gt;"', $output);
    }

    protected function tearDown(): void
    {
        database_object::clear_cache();
    }

    private function createSubject(UiInterface $ui): ShowRightsAction
    {
        $matrix = new RightsMatrix();

        return new ShowRightsAction(
            $ui,
            $this->createStub(UserRepositoryInterface::class),
            $matrix,
            new RightsEvaluator(new ConfigContainer([]), $matrix),
            new PreferenceHelpCatalog()
        );
    }
}
