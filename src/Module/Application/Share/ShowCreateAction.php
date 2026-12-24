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

namespace Ampache\Module\Application\Share;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Gui\Share\AddShareView;
use Ampache\Module\Api\Method\ArtVisibilityTrait;
use Ampache\Module\Application\ApplicationActionInterface;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\User\PasswordGeneratorInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Module\Util\ZipHandlerInterface;
use Ampache\Repository\Model\displayable_item;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\Share;
use Ampache\Repository\Model\ShownItemInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class ShowCreateAction implements ApplicationActionInterface
{
    use ArtVisibilityTrait;

    public const string REQUEST_KEY = 'show_create';

    public function __construct(
        private RequestParserInterface $requestParser,
        private ConfigContainerInterface $configContainer,
        private UiInterface $ui,
        private PasswordGeneratorInterface $passwordGenerator,
        private ZipHandlerInterface $zipHandler,
        private LibraryItemLoaderInterface $libraryItemLoader,
        private ModelFactoryInterface $modelFactory,
    ) {}

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        if (!$this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::SHARE)) {
            throw new AccessDeniedException('Access Denied: sharing features are not enabled.');
        }

        $object_type = LibraryItemEnum::from($this->requestParser->getFromRequest('type'));
        $object_id   = (int) $this->requestParser->getFromRequest('id');

        $this->ui->showHeader();

        if (
            in_array($object_type, Share::VALID_TYPES, true)
            && $object_id !== 0
        ) {
            $object = $this->libraryItemLoader->load(
                $object_type,
                $object_id,
                ExternalShareAction::SHAREABLE_ITEMS
            );

            // another user's private playlist is refused like a missing one, its name would say it exists
            $viewer = $gatekeeper->getUser();
            if (
                $object instanceof displayable_item
                && (!$object instanceof ShownItemInterface || $object->isShownTo($viewer))
                && (
                    !$object instanceof Playlist
                    || $this->isListVisible($this->modelFactory, 'playlist', $object_id, $viewer)
                )
            ) {
                echo new AddShareView(
                    $object,
                    $object_type,
                    $this->passwordGenerator->generate_token(),
                    $this->zipHandler->isZipable($object_type->value),
                    false,
                    '',
                    $this->configContainer->getWebPath('/client'),
                    $this->configContainer->getInt('share_expire')
                )->render();
            }
        }

        $this->ui->showFooter();

        return null;
    }
}
