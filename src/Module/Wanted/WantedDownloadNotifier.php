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

namespace Ampache\Module\Wanted;

use Ampache\Gui\Wanted\WantedPageUrlBuilderInterface;
use Ampache\Module\User\Notification\UserNotifierInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\WantedDownloadRepositoryInterface;
use Override;

/**
 * Tells a user how a wanted album ended, naming where it was fetched from and how the user wants to hear
 *
 * @phpstan-import-type DownloadRow from WantedDownloadRepositoryInterface
 */
final readonly class WantedDownloadNotifier implements WantedDownloadNotifierInterface
{
    public function __construct(
        private UserNotifierInterface $userNotifier,
        private WantedPageUrlBuilderInterface $urlBuilder,
    ) {}

    #[Override]
    public function downloaded(User $user, string $source, array $download, array $extensions, bool $clean, bool $inLibrary): void
    {
        $lines = [sprintf(T_('%1$s by %2$s finished downloading from %3$s.'), $download['name'], $download['artist_name'], $source)];

        if (!$clean) {
            $lines[] = sprintf(
                /* HINT: list of audio formats, e.g. "FLAC, MP3" */
                T_('Warning: the files are not all FLAC or all MP3 (%s). They may play badly, so you may want to download it again.'),
                strtoupper(implode(', ', $extensions))
            );
        }

        if (!$inLibrary) {
            $lines[] = T_('The album will be in your library after the next catalog update, and leaves your wanted list then.');
        }

        $lines[] = $this->readdLine($download);

        $this->userNotifier->notify($user, sprintf(T_('Wanted album downloaded: %s'), $download['name']), implode("\n\n", $lines), 'wanted_notify');
    }

    #[Override]
    public function failed(User $user, string $source, array $download, string $reason): void
    {
        $lines = [
            sprintf(T_('The %3$s download of %1$s by %2$s did not finish.'), $download['name'], $download['artist_name'], $source),
            $reason,
            $this->readdLine($download),
        ];

        $this->userNotifier->notify($user, sprintf(T_('Wanted album download failed: %s'), $download['name']), implode("\n\n", $lines), 'wanted_notify');
    }

    #[Override]
    public function notFound(User $user, string $source, array $download): void
    {
        $lines = [
            sprintf(T_('No complete copy of %1$s by %2$s was found on %3$s.'), $download['name'], $download['artist_name'], $source),
        ];

        if ($download['detail'] !== null) {
            $lines[] = $download['detail'];
        }

        $lines[] = $this->readdLine($download);

        $this->userNotifier->notify($user, sprintf(T_('Wanted album not found: %s'), $download['name']), implode("\n\n", $lines), 'wanted_notify');
    }

    /**
     * @param DownloadRow $download
     */
    private function readdLine(array $download): string
    {
        return sprintf(
            T_('To add it to the wanted list again, open: %s'),
            $this->urlBuilder->build($download['mbid'], $download['artist'])
        );
    }
}
