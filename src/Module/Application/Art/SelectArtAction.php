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

use Ampache\Config\AmpConfig;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Art\Art;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\System\Core;
use Ampache\Module\Util\DeletionUrlResolverInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\library_item;
use Ampache\Repository\Model\ModelFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class SelectArtAction extends AbstractArtAction
{
    public const string REQUEST_KEY = 'select_art';

    public function __construct(
        private readonly ModelFactoryInterface $modelFactory,
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly UiInterface $ui,
        private readonly DeletionUrlResolverInterface $deletionUrlResolver,
    ) {}

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        if (!check_http_referer()) {
            throw new AccessDeniedException();
        }

        /* Check to see if we have the image url still */
        $image_id    = $_REQUEST['image'] ?? null;
        $object_type = (string) filter_input(INPUT_GET, 'object_type', FILTER_SANITIZE_SPECIAL_CHARS);

        $item = $this->getItem($gatekeeper);
        if (!$item instanceof library_item) {
            throw new AccessDeniedException();
        }

        $burl = $this->deletionUrlResolver->resolveBurl(Core::get_get('burl'));

        if ($image_id === null || !isset($_SESSION['form']['images'][$image_id])) {
            $this->ui->showHeader();

            $this->ui->showContinue(
                T_('There Was a Problem'),
                T_('Missing mandatory parameter'),
                $burl
            );

            $this->ui->showQueryStats();
            $this->ui->showFooter();

            return null;
        }

        // Prevent the script from timing out
        set_time_limit(0);

        if ($object_type === 'album') {
            $art_type = (AmpConfig::get('show_song_art')) ? 'song' : 'album';
        } else {
            $art_type = $object_type;
        }

        $image      = Art::get_from_source($_SESSION['form']['images'][$image_id], $art_type);
        $dimensions = Core::image_dimensions($image);
        $mime       = $_SESSION['form']['images'][$image_id]['mime'];
        if (!Art::check_dimensions($dimensions, $art_type)) {
            $this->ui->showHeader();

            $this->ui->showContinue(
                T_('There Was a Problem'),
                T_('Art file failed size check'),
                $burl
            );

            $this->ui->showQueryStats();
            $this->ui->showFooter();

            return null;
        }

        $art = $this->modelFactory->createArt($item->getId(), $object_type);
        $art->insert($image, $mime);

        return $this->responseFactory
            ->createResponse(302)
            ->withHeader(
                'Location',
                $burl
            );
    }
}
