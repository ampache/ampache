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

namespace Ampache\Module\Application\Album;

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

final readonly class UpdateDiskFromTagsAction implements ApplicationActionInterface
{
    public const string REQUEST_KEY = 'update_disk_from_tags';

    public function __construct(
        private ModelFactoryInterface $modelFactory,
        private UiInterface $ui,
        private ConfigContainerInterface $configContainer,
        private SingleItemUpdaterInterface $singleItemUpdater,
    ) {}

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        $albumDiskId = (int) ($request->getQueryParams()['album_disk'] ?? 0);
        $albumDisk   = $this->modelFactory->createAlbumDisk($albumDiskId);
        if ($albumDisk->isNew()) {
            throw new ObjectNotFoundException($albumDiskId);
        }

        // the owner of an upload may only rewrite it from its tags while upload_allow_edit lets them edit it
        if (
            $gatekeeper->mayAccess(AccessTypeEnum::INTERFACE, AccessLevelEnum::CONTENT_MANAGER) === false
            && (
                $gatekeeper->getUserId() !== $albumDisk->get_user_owner()
                || $this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::UPLOAD_ALLOW_EDIT) === false
            )
        ) {
            throw new AccessDeniedException();
        }

        $this->ui->showHeader();
        $this->ui->showBoxTop(T_('Starting Update from Tags'), 'box box_update_items');
        echo new UpdateItemsView(
            $this->singleItemUpdater->update(
                'album_disk',
                $albumDiskId,
                $albumDisk->getCatalogId(),
                sprintf(
                    '%s/albums.php?action=show_disk&album_disk=%d',
                    $this->configContainer->getWebPath(),
                    $albumDiskId
                )
            )
        )->render();
        $this->ui->showBoxBottom();
        $this->ui->showQueryStats();
        $this->ui->showFooter();

        return null;
    }
}
