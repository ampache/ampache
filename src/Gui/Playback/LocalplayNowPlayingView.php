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

namespace Ampache\Gui\Playback;

use Ampache\Gui\View\AbstractView;
use Override;

/**
 * The current localplay song and its timeline, shown under the transport buttons.
 */
final class LocalplayNowPlayingView extends AbstractView
{
    /**
     * @param array<string, mixed> $status The localplay controller status, empty when it cannot be read
     */
    public function __construct(
        private readonly array $status,
    ) {}

    public function formatTime(int $seconds): string
    {
        return sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    // controllers that report no duration get no timeline
    public function getDuration(): int
    {
        return (int) ($this->status['duration'] ?? 0);
    }

    public function getElapsed(): int
    {
        return (int) ($this->status['elapsed'] ?? 0);
    }

    public function getLabel(): string
    {
        $title  = (string) ($this->status['track_title'] ?? '');
        $artist = trim((string) ($this->status['track_artist'] ?? ''));

        return ($title === '' || $artist === '') ? $title : $artist . ' - ' . $title;
    }

    public function isPaused(): bool
    {
        return ($this->status['state'] ?? '') === 'pause';
    }

    public function isStopped(): bool
    {
        return ($this->status['state'] ?? 'stop') === 'stop';
    }

    #[Override]
    protected function templateFile(): string
    {
        return $this->findTemplate('localplay_nowplaying.phtml');
    }
}
