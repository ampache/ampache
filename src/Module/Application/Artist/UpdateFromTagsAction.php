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
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Gui\Form\UpdateItemsView;
use Ampache\Module\Application\ApplicationActionInterface;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Application\Exception\ObjectNotFoundException;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Catalog\SingleItemUpdaterInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class UpdateFromTagsAction implements ApplicationActionInterface
{
    public const string REQUEST_KEY = 'update_from_tags';

    public function __construct(
        private ModelFactoryInterface $modelFactory,
        private ConfigContainerInterface $configContainer,
        private UiInterface $ui,
        private SingleItemUpdaterInterface $singleItemUpdater,
    ) {}

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        $artistId = (int) ($request->getQueryParams()['artist'] ?? 0);
        $artist   = $this->modelFactory->createArtist($artistId);
        if ($artist->isNew()) {
            throw new ObjectNotFoundException($artistId);
        }

        // the owner of an upload may only rewrite it from its tags while upload_allow_edit lets them edit it
        if (
            $gatekeeper->mayAccess(AccessTypeEnum::INTERFACE, AccessLevelEnum::CONTENT_MANAGER) === false
            && (
                $gatekeeper->getUserId() !== $artist->get_user_owner()
                || $this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::UPLOAD_ALLOW_EDIT) === false
            )
        ) {
            throw new AccessDeniedException();
        }

        $this->ui->showHeader();
        echo new UpdateItemsView(
            $this->singleItemUpdater->update(
                'artist',
                $artistId,
                null,
                sprintf(
                    '%s/artists.php?action=show&artist=%d',
                    $this->configContainer->getWebPath(),
                    $artistId
                )
            )
        )->render();
        $this->ui->showQueryStats();
        $this->ui->showFooter();

        return null;
    }
}
