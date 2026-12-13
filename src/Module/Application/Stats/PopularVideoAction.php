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

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Gui\Form\StatsFormViewFactoryInterface;
use Ampache\Module\Application\ApplicationActionInterface;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\VideoRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class PopularVideoAction implements ApplicationActionInterface
{
    public const string REQUEST_KEY = 'popular_video';

    public function __construct(
        private UiInterface $ui,
        private BrowseFactoryInterface $browseFactory,
        private ConfigContainerInterface $configContainer,
        private VideoRepositoryInterface $videoRepository,
        private StatsFormViewFactoryInterface $statsFormViewFactory,
    ) {}

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        $thresh_value = $this->configContainer->get(ConfigurationKeyEnum::STATS_THRESHOLD);

        $by_user = ((int) filter_input(INPUT_GET, 'by_user', FILTER_VALIDATE_INT)) === 1;

        $this->ui->showHeader();
        echo $this->statsFormViewFactory->createPopular($by_user)->render();

        define('TABLE_RENDERED', 1);

        if (
            $this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::ALLOW_VIDEO)
            && $this->videoRepository->getItemCount()
        ) {
            $browse = $this->browseFactory->create();
            $browse->set_threshold((string) $thresh_value);
            $browse->set_type('video');
            $browse->set_simple_browse(true);
            $browse->set_filter('played_days', (int) $thresh_value);
            if ($by_user && $gatekeeper->getUser() instanceof User) {
                $browse->set_filter('played_by', $gatekeeper->getUser()->getId());
            }

            $browse->set_sort('play_count', 'DESC', false);
            $browse->show_objects();
            $browse->store();
        }

        $this->ui->showBoxBottom();

        show_table_render(false, true);

        $this->ui->showQueryStats();
        $this->ui->showFooter();

        return null;
    }
}
