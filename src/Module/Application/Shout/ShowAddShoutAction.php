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

namespace Ampache\Module\Application\Shout;

use Ampache\Config\AmpConfig;
use Ampache\Gui\Shout\AddShoutView;
use Ampache\Module\Application\ApplicationActionInterface;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Shout\ShoutObjectLoaderInterface;
use Ampache\Module\Shout\ShoutRendererInterface;
use Ampache\Module\System\AmpError;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\library_item;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\ShownItemInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\ShoutRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class ShowAddShoutAction implements ApplicationActionInterface
{
    public const string REQUEST_KEY = 'show_add_shout';

    public function __construct(
        private RequestParserInterface $requestParser,
        private UiInterface $ui,
        private ShoutRepositoryInterface $shoutRepository,
        private ShoutRendererInterface $shoutRenderer,
        private ShoutObjectLoaderInterface $shoutObjectLoader,
    ) {}

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        $object_type = LibraryItemEnum::tryFrom($this->requestParser->getFromRequest('type'));
        $object_id   = (int) $this->requestParser->getFromRequest('id');

        // Get our object first
        $object = ($object_type instanceof LibraryItemEnum)
            ? $this->shoutObjectLoader->loadByObjectType($object_type, $object_id)
            : null;

        $this->ui->showHeader();

        if (
            !$object instanceof library_item
            || !$object->getId()
            || ($object instanceof ShownItemInterface && !$object->isShownTo($gatekeeper->getUser()))
        ) {
            AmpError::add('general', T_('Invalid object selected'));
            echo AmpError::display('general');

            $this->ui->showQueryStats();
            $this->ui->showFooter();

            return null;
        }

        $data = '';
        if ($object::class === Song::class) {
            $data = $this->requestParser->getFromRequest('offset');
        }

        $shouts = $this->shoutRepository->getBy($object_type, $object->getId());

        // Now go ahead and display the page where we let them add a comment etc
        echo new AddShoutView(
            $object,
            $object_type,
            $data,
            iterator_to_array($shouts),
            $this->shoutRenderer,
            AmpConfig::get_web_path('/client'),
            $gatekeeper->mayAccess(AccessTypeEnum::INTERFACE, AccessLevelEnum::USER),
            $gatekeeper->mayAccess(AccessTypeEnum::INTERFACE, AccessLevelEnum::CONTENT_MANAGER)
        )->render();

        $this->ui->showQueryStats();
        $this->ui->showFooter();

        return null;
    }
}
