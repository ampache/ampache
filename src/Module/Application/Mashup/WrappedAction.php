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

namespace Ampache\Module\Application\Mashup;

use Ampache\Config\AmpConfig;
use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Gui\Stats\WrappedView;
use Ampache\Module\Application\ApplicationActionInterface;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Application\Exception\ObjectNotFoundException;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Statistics\Stats;
use Ampache\Module\Statistics\StatsListBuilderInterface;
use Ampache\Module\System\Preference;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\ShownItemInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class WrappedAction implements ApplicationActionInterface
{
    public const string REQUEST_KEY = 'wrapped';

    public function __construct(
        private ConfigContainerInterface $configContainer,
        private RequestParserInterface $requestParser,
        private UiInterface $ui,
        private UserRepositoryInterface $userRepository,
        private BrowseFactoryInterface $browseFactory,
        private StatsListBuilderInterface $statsListBuilder,
        private LibraryItemLoaderInterface $libraryItemLoader,
    ) {}

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        if (!$this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::SHOW_WRAPPED)) {
            throw new AccessDeniedException('Access Denied');
        }

        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }

        $userId = (int) $this->requestParser->getFromRequest('user_id');

        $user = $this->userRepository->findById($userId);
        if (!$user instanceof User) {
            throw new ObjectNotFoundException('user_id');
        }

        // someone else's year stays private unless they share their recent activity, as in the api stats
        $viewer = $gatekeeper->getUser();
        if ($user->getId() !== $viewer?->getId() && !Preference::get_by_user($user->getId(), 'allow_personal_info_recent')) {
            throw new AccessDeniedException('Access Denied');
        }

        $year = $this->requestParser->getFromRequest('year');
        if ($year === '') {
            $year = 'Y';
        }

        $startTime = strtotime(date($year . '-01-01'));
        if ($startTime === false) {
            throw new ObjectNotFoundException('year');
        }

        $endTime = strtotime(date($year . '-12-31')) ?: time();

        $this->ui->showHeader();
        $threshold = AmpConfig::get_int('stats_threshold', 7);
        $limit     = AmpConfig::get_int('popular_threshold', 10);

        // the Ratings box has always rendered as a plain list rather than a mashup, and stored its browse
        $sections = [
            ['title' => T_('Artists'), 'type' => 'artist', 'grid' => true, 'mashup' => true, 'store' => false,
                'objectIds' => $this->statsListBuilder->top('artist', $limit, $threshold, 0, $user, false, $startTime, $endTime)],
            ['title' => T_('Albums'), 'type' => 'album', 'grid' => true, 'mashup' => true, 'store' => false,
                'objectIds' => $this->statsListBuilder->top('album', $limit, $threshold, 0, $user, false, $startTime, $endTime)],
            ['title' => T_('Songs'), 'type' => 'song', 'grid' => false, 'mashup' => true, 'store' => false,
                'objectIds' => $this->statsListBuilder->top('song', $limit, $threshold, 0, $user, false, $startTime, $endTime)],
            ['title' => T_('Favorites'), 'type' => 'song', 'grid' => false, 'mashup' => true, 'store' => false,
                'objectIds' => $this->statsListBuilder->flagged('song', $user, -1, 0, $startTime, $endTime, true)],
            ['title' => T_('Ratings'), 'type' => 'song', 'grid' => false, 'mashup' => false, 'store' => true,
                'objectIds' => $this->statsListBuilder->rated('song', $user, -1, 0, $startTime, $endTime)],
        ];

        // the figures are another listener's, so only the items the reader may see are named
        foreach ($sections as &$section) {
            $section['objectIds'] = array_values(array_filter($section['objectIds'], function (int $objectId) use ($section, $viewer): bool {
                $item = $this->libraryItemLoader->load(LibraryItemEnum::from($section['type']), $objectId);

                return !$item instanceof ShownItemInterface || $item->isShownTo($viewer);
            }));
        }
        unset($section);

        echo new WrappedView(
            $this->browseFactory,
            date($year),
            (int) Stats::get_object_data('song_count', $startTime, $endTime, $user),
            Stats::get_object_data('song_minutes', $startTime, $endTime, $user),
            $sections
        )->render();
        $this->ui->showQueryStats();
        $this->ui->showFooter();

        return null;
    }
}
