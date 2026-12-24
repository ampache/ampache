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

namespace Ampache\Module\Application\Stats;

use Ampache\Module\Application\ApplicationActionInterface;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class WantedAction implements ApplicationActionInterface
{
    public const string REQUEST_KEY = 'wanted';

    public function __construct(
        private UiInterface $ui,
        private BrowseFactoryInterface $browseFactory,
    ) {}

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        $this->ui->showHeader();

        define('TABLE_RENDERED', 1);

        $this->ui->showBoxTop(T_('Wanted Albums'));

        // a manager sees every account's albums unless the sidebar link asked for their own
        $mine = ($_GET['mine'] ?? '') === '1';
        $user = $gatekeeper->getUser();
        if (
            !$mine
            && $user instanceof User
            && $user->has_access(AccessLevelEnum::MANAGER)
        ) {
            $user = null;
        }

        $browse = $this->browseFactory->create();
        $browse->set_type('wanted');
        if ($user instanceof User) {
            $browse->set_filter('user', $user->getId());
        } else {
            $browse->clear_filter('user');
        }

        // newest first until a column is chosen
        if (($browse->get_sort()['name'] ?? null) === null) {
            $browse->set_sort('date', 'DESC');
        }

        // a browse that was never saved holds no rows until the query has run
        $browse->show_objects($browse->get_objects());
        $browse->store();

        $this->ui->showBoxBottom();

        show_table_render(false, true);

        $this->ui->showQueryStats();
        $this->ui->showFooter();

        return null;
    }
}
