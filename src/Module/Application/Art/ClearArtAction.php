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

namespace Ampache\Module\Application\Art;

use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\System\Core;
use Ampache\Module\Util\DeletionUrlResolverInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\library_item;
use Ampache\Repository\Model\ModelFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class ClearArtAction extends AbstractArtAction
{
    public const string REQUEST_KEY = 'clear_art';

    public function __construct(
        private readonly ModelFactoryInterface $modelFactory,
        private readonly UiInterface $ui,
        private readonly DeletionUrlResolverInterface $deletionUrlResolver,
    ) {}

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        if (!check_http_referer()) {
            throw new AccessDeniedException();
        }

        $object_type = (string) filter_input(INPUT_GET, 'object_type', FILTER_SANITIZE_SPECIAL_CHARS);
        $kind        = ((string) filter_input(INPUT_GET, 'kind', FILTER_SANITIZE_SPECIAL_CHARS) === 'preview')
            ? 'preview'
            : 'default';

        $burl = $this->deletionUrlResolver->resolveBurl(Core::get_get('burl'));

        $item = $this->getItem($gatekeeper);

        if (!$item instanceof library_item) {
            throw new AccessDeniedException();
        }

        $art = $this->modelFactory->createArt($item->getId(), $object_type, $kind);
        $art->reset();

        $this->ui->showHeader();

        $this->ui->showContinue(
            T_('No Problem'),
            T_('Art information has been removed from the database'),
            $burl
        );

        $this->ui->showQueryStats();
        $this->ui->showFooter();

        return null;
    }
}
