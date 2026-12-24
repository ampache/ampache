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

namespace Ampache\Module\Api\Ajax\Handler;

use Ampache\Config\AmpConfig;
use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Authorization\Access;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Playback\Democratic;
use Ampache\Module\System\Core;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Video;

final readonly class DemocraticPlaybackAjaxHandler implements AjaxHandlerInterface
{
    public function __construct(
        private RequestParserInterface $requestParser,
        private BrowseFactoryInterface $browseFactory,
        private ConfigContainerInterface $configContainer,
    ) {}

    public function handle(User $user): void
    {
        $democratic = Democratic::get_current_playlist();
        $democratic->set_parent();

        $show_browse = false;
        $results     = [];
        $action      = $this->requestParser->getFromRequest('action');

        // Votes are gated by webplayer_level so a lowered level also opens voting, not just playback
        $mayVote = Access::check(
            AccessTypeEnum::INTERFACE,
            AccessLevelEnum::fromTextual($this->configContainer->get('webplayer_level') ?? 'user')
        );

        // Switch on the actions
        switch ($action) {
            case 'delete_vote':
                if (!$mayVote) {
                    return;
                }

                $democratic->remove_vote((int) ($_REQUEST['row_id'] ?? 0));
                $show_browse = true;
                break;
            case 'add_vote':
                if (!$mayVote) {
                    return;
                }

                $voteType = Core::get_request('type');
                $voteId   = (int) filter_input(INPUT_GET, 'object_id', FILTER_SANITIZE_NUMBER_INT);
                $voted    = match ($voteType) {
                    'song' => new Song($voteId),
                    'video' => new Video($voteId),
                    'podcast_episode' => new Podcast_Episode($voteId),
                    default => null,
                };
                if ($voted !== null && !$voted->isShownTo($user)) {
                    return;
                }

                $democratic->add_vote([[$voteType, $voteId]]);
                $show_browse = true;
                break;
            case 'delete':
                if (!$user->has_access(AccessLevelEnum::MANAGER)) {
                    return;
                }

                $democratic->delete_votes((int) ($_REQUEST['row_id'] ?? 0));
                $show_browse = true;
                break;
            case 'send_playlist':
                if (!Access::check(AccessTypeEnum::INTERFACE, AccessLevelEnum::MANAGER)) {
                    return;
                }

                $_SESSION['iframe']['target'] = AmpConfig::get_web_path('/client') . '/stream.php?action=democratic&democratic_id=' . scrub_out((string) ($_REQUEST['democratic_id'] ?? ''));
                $results['reloader']          = '<script>' . Core::get_reloadutil() . '("' . $_SESSION['iframe']['target'] . '")</script>';
                break;
            case 'clear_playlist':
                if (!Access::check(AccessTypeEnum::INTERFACE, AccessLevelEnum::ADMIN)) {
                    return;
                }

                $democratic = new Democratic((int) ($_REQUEST['democratic_id'] ?? 0));
                $democratic->set_parent();
                $democratic->clear();

                $show_browse = true;
        } // switch on action;

        if ($show_browse) {
            ob_start();
            $object_ids = $democratic->get_items();
            $browse_id  = (int) ($_REQUEST['browse_id'] ?? 0);
            $browse     = $this->browseFactory->create($browse_id);
            $browse->set_type('democratic');
            $browse->set_static_content(false);
            $browse->show_objects($object_ids);
            $browse->store();
            $results[$browse->get_content_div()] = ob_get_contents();
            ob_end_clean();
        }

        // We always do this
        echo xoutput_from_array($results);
    }
}
