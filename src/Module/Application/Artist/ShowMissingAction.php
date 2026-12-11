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

use Ampache\Config\AmpConfig;
use Ampache\Gui\Artist\MissingArtistView;
use Ampache\Module\Application\ApplicationActionInterface;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Module\Util\VaInfo;
use Ampache\Module\Wanted\MissingArtistRetrieverInterface;
use Ampache\Repository\ArtistRepositoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class ShowMissingAction implements ApplicationActionInterface
{
    public const string REQUEST_KEY = 'show_missing';

    public function __construct(
        private UiInterface $ui,
        private MissingArtistRetrieverInterface $missingArtistRetriever,
        private ArtistRepositoryInterface $artistRepository,
        private ResponseFactoryInterface $responseFactory,
    ) {}

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        $musicBrainzId = VaInfo::parse_mbid($_REQUEST['mbid'] ?? '');

        // an artist the library holds has a page of its own
        $artistId = ($musicBrainzId !== null) ? $this->artistRepository->findIdByMbid($musicBrainzId) : null;
        if ($artistId !== null) {
            return $this->responseFactory->createResponse(302)
                ->withHeader('Location', sprintf('%s/artists.php?action=show&artist=%d', AmpConfig::get_web_path('/client'), $artistId));
        }

        $this->ui->showHeader();

        $wartist = $musicBrainzId === null ? [] : $this->missingArtistRetriever->retrieve($musicBrainzId);

        echo new MissingArtistView(
            (string) ($wartist['name'] ?? ''),
            (string) ($wartist['mbid'] ?? ''),
            (bool) AmpConfig::get('lastfm_api_key'),
            (bool) AmpConfig::get('wanted')
        )->render();

        $this->ui->showQueryStats();
        $this->ui->showFooter();

        return null;
    }
}
