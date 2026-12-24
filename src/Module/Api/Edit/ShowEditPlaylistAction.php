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

namespace Ampache\Module\Api\Edit;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Gui\GuiFactoryInterface;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\Query\Browse;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Repository\Model\library_item;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\Share;
use Ampache\Repository\ShareRepositoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;

final class ShowEditPlaylistAction extends AbstractEditAction
{
    public const string REQUEST_KEY = 'show_edit_playlist';

    private GuiFactoryInterface $guiFactory;
    private ResponseFactoryInterface $responseFactory;
    private StreamFactoryInterface $streamFactory;

    public function __construct(
        ResponseFactoryInterface $responseFactory,
        StreamFactoryInterface $streamFactory,
        ConfigContainerInterface $configContainer,
        LibraryItemLoaderInterface $libraryItemLoader,
        LoggerInterface $logger,
        ShareRepositoryInterface $shareRepository,
        BrowseFactoryInterface $browseFactory,
        GuiFactoryInterface $guiFactory,
    ) {
        parent::__construct($configContainer, $libraryItemLoader, $logger, $shareRepository, $browseFactory);
        $this->responseFactory = $responseFactory;
        $this->streamFactory   = $streamFactory;
        $this->guiFactory      = $guiFactory;
    }

    protected function handle(
        ServerRequestInterface $request,
        GuiGatekeeperInterface $gatekeeper,
        string $object_type,
        library_item|Share $libitem,
        int $object_id,
        ?Browse $browse = null,
    ): ResponseInterface {
        /**
         * Actually, object_id is not used - this is a design flaw.
         * This action allows to submit multiple ids but the abstract app
         * uses just one for internal checks. So we have to retrieve the object_ids here again
         * @todo FIXME Replace by some smart solution
         */
        // a comma-separated id/type list, round-tripped straight into the dialog's inline onclick JS, so only its own safe charset survives
        $result = $this->guiFactory->createNewPlaylistDialogAdapter(
            $gatekeeper,
            $object_type,
            (string) preg_replace('/[^A-Za-z0-9,_-]/', '', (string) ($request->getQueryParams()['id'] ?? '')),
            // a multi-select spanning types sends every group; the access check above still runs
            // against `object_type`, which carries the first of them
            (string) preg_replace('/[^A-Za-z0-9,_:;-]/', '', (string) ($request->getQueryParams()['groups'] ?? ''))
        )->render();

        return $this->responseFactory->createResponse()
            ->withBody(
                $this->streamFactory->createStream($result)
            );
    }
}
