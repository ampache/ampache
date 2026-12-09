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

use Ampache\Gui\Preferences\PreferenceHelpCatalog;
use Ampache\Gui\Rights\RightsView;
use Ampache\Module\Application\ApplicationActionInterface;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Authorization\Rights\RightsEvaluator;
use Ampache\Module\Authorization\Rights\RightsMatrix;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The whole rights matrix read against this server's settings, or the rights page of the account picked
 */
final readonly class ShowRightsAction implements ApplicationActionInterface
{
    public const string REQUEST_KEY = 'show_rights';

    public function __construct(
        private UiInterface $ui,
        private UserRepositoryInterface $userRepository,
        private RightsMatrix $rightsMatrix,
        private RightsEvaluator $rightsEvaluator,
        private PreferenceHelpCatalog $preferenceHelpCatalog,
    ) {}

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        if ($gatekeeper->mayAdminister() === false) {
            throw new AccessDeniedException();
        }

        $username = trim((string) ($request->getQueryParams()['username'] ?? ''));
        $user     = null;
        if ($username !== '') {
            $user = $this->userRepository->findByUsername($username);
        }

        // the box title is printed as markup, so the names going into it are escaped here
        $title = T_('Rights');
        if ($username !== '') {
            $title = sprintf(T_('No user named %s, every level shown'), scrub_out($username));
        }

        if ($user instanceof User) {
            $title = sprintf(T_('Rights of %s'), scrub_out($user->username));
        }

        $this->ui->showHeader();
        $this->ui->showBoxTop($title, 'box box_rights');
        echo new RightsView(
            $this->rightsMatrix,
            $this->rightsEvaluator,
            $this->preferenceHelpCatalog,
            $this->rightsEvaluator->collect($user),
            true,
            $user,
            $username
        )->render();
        $this->ui->showBoxBottom();
        $this->ui->showQueryStats();
        $this->ui->showFooter();

        return null;
    }
}
