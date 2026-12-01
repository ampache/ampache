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

use Ampache\Gui\Song\LyricsLinesView;
use Ampache\Module\Api\Ajax;
use Ampache\Module\Authorization\Access;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\System\Core;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;

final readonly class SongAjaxHandler implements AjaxHandlerInterface
{
    public function __construct(
        private RequestParserInterface $requestParser,
    ) {}

    public function handle(User $user): void
    {
        $results = [];
        $action  = $this->requestParser->getFromRequest('action');

        // Switch on the actions
        switch ($action) {
            case 'flip_state':
                if (!Access::check(AccessTypeEnum::INTERFACE, AccessLevelEnum::MANAGER)) {
                    debug_event('song.ajax', (Core::get_global('user')->username ?? T_('Unknown')) . ' attempted to change the state of a song', 1);

                    return;
                }

                $song        = new Song((int) ($_REQUEST['song_id'] ?? 0));
                $new_enabled = !$song->enabled;
                Song::update_enabled($new_enabled, $song->id);
                $song->enabled = $new_enabled;

                // Return the new Ajax::button
                $id = 'button_flip_state_' . $song->id;
                if ($new_enabled) {
                    $button     = 'unpublished';
                    $buttontext = T_('Disable');
                } else {
                    $button     = 'check_circle';
                    $buttontext = T_('Enable');
                }

                $results[$id] = Ajax::button('?page=song&action=flip_state&song_id=' . $song->id, $button, $buttontext, 'flip_state_' . $song->id);
                break;
            case 'lyrics':
                // stored lyrics only: the player asks on every track change, which is no time to call out to a lyrics site
                $song = new Song((int) $this->requestParser->getFromRequest('song_id'));
                $text = ($song->isNew() || !$song->isShownTo($user))
                    ? ''
                    : ($song->get_lyrics(true)['text'] ?? '');

                $results['lyrics_panel_body'] = new LyricsLinesView($song->getId(), $text)->render();
                break;
        } // switch on action;

        // We always do this
        echo xoutput_from_array($results);
    }
}
