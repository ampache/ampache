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

namespace Ampache\Gui\Browse\ListRenderer;

use Ampache\Module\Authorization\Access;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Statistics\PlayHistoryLoaderInterface;
use Ampache\Module\System\Core;
use Ampache\Module\Util\ObjectTypeToClassNameMapper;
use Ampache\Repository\Model\Live_Stream;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Video;
use Override;

/**
 * The play history browse: one row per play, of any media type.
 */
final class PlayHistoryListRenderer extends AbstractBrowseListRenderer
{
    public function __construct(
        private readonly PlayHistoryLoaderInterface $playHistoryLoader,
    ) {}

    /**
     * @return list<array{class: string, label: string}>
     */
    public function getColumns(): array
    {
        $columns = [
            ['class' => 'cel_song', 'label' => T_('Title')],
            ['class' => 'cel_type', 'label' => T_('Type')],
            ['class' => 'cel_artist', 'label' => T_('Artist')],
            ['class' => 'cel_username', 'label' => T_('Username')],
            ['class' => 'cel_lastplayed', 'label' => T_('Date')],
        ];

        if ($this->isAdmin()) {
            $columns[] = ['class' => 'cel_agent', 'label' => T_('Agent')];
        }

        return $columns;
    }

    /**
     * A play whose media is gone is skipped, and a listener who hides their plays is shown to no one but themselves.
     *
     * @return list<array{media: Live_Stream|Podcast_Episode|Song|Video, type: string, agent: string, time: string, userId: int, username: string}>
     */
    public function getRows(): array
    {
        /** @var list<array{media: Live_Stream|Podcast_Episode|Song|Video, type: string, agent: string, time: string, userId: int, username: string}> */
        return $this->cachePerRender('rows', function (): array {
            $viewer  = Core::get_global('user');
            $viewId  = ($viewer instanceof User) ? $viewer->getId() : -1;
            $isAdmin = $this->isAdmin();
            $rows    = [];
            foreach ($this->playHistoryLoader->load($this->getObjectIds()) as $play) {
                $className = ObjectTypeToClassNameMapper::map($play['object_type']);
                /** @var Live_Stream|Podcast_Episode|Song|Video $media */
                $media = new $className($play['object_id']);
                if ($media->isNew()) {
                    continue;
                }

                $rowUserId = ($play['user'] > 0) ? $play['user'] : -1;
                $isOwn     = $isAdmin || $viewId === $rowUserId;
                if (!$isOwn && $play['user_recent'] === 0) {
                    continue;
                }

                $rows[] = [
                    'media' => $media,
                    'type' => $play['object_type'],
                    'agent' => ($isAdmin) ? $play['agent'] : '',
                    'time' => ($isOwn || $play['user_time'] !== 0) ? get_datetime($play['date']) : '-',
                    'userId' => $rowUserId,
                    'username' => (string) new User($rowUserId)->fullname,
                ];
            }

            return $rows;
        });
    }

    public function isAdmin(): bool
    {
        return Access::check(AccessTypeEnum::INTERFACE, AccessLevelEnum::ADMIN);
    }

    #[Override]
    protected function templateFile(): string
    {
        return $this->findTemplate('browse/play_history.phtml');
    }
}
