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

use Ampache\Gui\Form\StatsFormViewFactoryInterface;
use Ampache\Module\Application\ApplicationActionInterface;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Statistics\Stats;
use Ampache\Module\System\Preference;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class RecentSongAction implements ApplicationActionInterface
{
    public const string REQUEST_KEY = 'recent_song';

    public function __construct(
        private UiInterface $ui,
        private BrowseFactoryInterface $browseFactory,
        private StatsFormViewFactoryInterface $statsFormViewFactory,
    ) {}

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        $by_user = ((int) filter_input(INPUT_GET, 'by_user', FILTER_VALIDATE_INT)) === 1;

        $this->ui->showHeader();
        echo $this->statsFormViewFactory->createRecent($by_user)->render();

        define('TABLE_RENDERED', 1);

        // Temporary workaround to avoid sorting on custom base requests
        define('NO_BROWSE_SORTING', true);

        $user = ($by_user)
            ? $gatekeeper->getUser()
            : null;

        // the More link of a user's page lists that user's plays, unless they keep them private
        $userId = (int) filter_input(INPUT_GET, 'user_id', FILTER_VALIDATE_INT);
        if (
            $userId > 0
            && ($userId === $gatekeeper->getUserId() || $gatekeeper->mayAdminister() || Preference::get_by_user($userId, 'allow_personal_info_recent'))
        ) {
            $user = new User($userId);
        }

        $objects = Stats::get_recent('song', -1, 0, $user);
        $browse  = $this->browseFactory->create();
        $browse->set_use_filters(false);
        $browse->set_type('song');
        $browse->show_objects($objects);
        $browse->store();

        $this->ui->showBoxBottom();

        show_table_render(false, true);

        $this->ui->showQueryStats();
        $this->ui->showFooter();

        return null;
    }
}
