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

namespace Ampache\Gui\User;

use Ampache\Gui\View\AbstractView;
use Ampache\Module\System\Core;
use Ampache\Module\Util\ObjectTypeLabel;
use Ampache\Repository\Model\Broadcast;
use Ampache\Repository\Model\displayable_item;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\Live_Stream;
use Ampache\Repository\Model\Podcast_Episode;
use Ampache\Repository\Model\ShownItemInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Video;
use Ampache\Repository\UserPlaylistRepositoryInterface;
use Override;

/**
 * The saved play queues of one user, each with its items and the actions to play, rename and edit it.
 */
final class PlayQueuesView extends AbstractView
{
    public function __construct(
        private readonly UserPlaylistRepositoryInterface $userPlaylistRepository,
        private readonly LibraryItemLoaderInterface $libraryItemLoader,
        private readonly int $userId,
    ) {}

    /**
     * The link to a queued item, built and escaped by the item's own model.
     *
     * @param array<string, mixed> $row
     */
    public function getItemLink(array $row): string
    {
        $type = (string) $row['object_type'];
        if ($type === 'random') {
            return $this->e(T_('Random') . ' (' . ObjectTypeLabel::get((string) $row['random_type']) . ')');
        }

        if ($type === 'democratic') {
            return $this->e(T_('Democratic'));
        }

        $enum = LibraryItemEnum::tryFrom($type);
        $item = ($enum !== null)
            ? $this->libraryItemLoader->load($enum, (int) $row['object_id'], [Live_Stream::class, Podcast_Episode::class, Song::class, Video::class, Broadcast::class])
            : null;

        $viewer = Core::get_global('user');
        $hidden = $item instanceof ShownItemInterface && !$item->isShownTo(($viewer instanceof User) ? $viewer : null);

        return ($item instanceof displayable_item && !$hidden) ? $item->get_f_link() : $this->e($type . ' ' . $row['object_id']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getItems(string $client): array
    {
        return $this->userPlaylistRepository->getQueueItems($this->userId, $client);
    }

    /**
     * @return list<array{client: string, name: ?string, time: int, count: int}>
     */
    public function getQueues(): array
    {
        return $this->userPlaylistRepository->getQueues($this->userId, true);
    }

    public function getTimeText(int $time): string
    {
        return get_datetime($time);
    }

    #[Override]
    protected function templateFile(): string
    {
        return $this->findTemplate('user/play_queues.phtml');
    }
}
