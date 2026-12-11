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

namespace Ampache\Module\Cli;

use Ahc\Cli\Input\Command;
use Ampache\Config\AmpConfig;
use Ampache\Module\Wanted\WantedScannerInterface;
use Ampache\Repository\Model\User;
use Ampache\Repository\UserRepositoryInterface;
use Ampache\Repository\WantedDownloadRepositoryInterface;
use Override;

/**
 * Shared output of the wanted list commands
 */
abstract class AbstractWantedCommand extends Command
{
    #[Override]
    protected function defaults(): self
    {
        $this->option('-h, --help', T_('Help'))->on($this->showHelp(...));

        $this->onExit(static fn($exitCode = 0) => exit($exitCode));

        return $this;
    }

    protected function printCleaned(int $skipped): void
    {
        $this->io()->green(
            sprintf(
                /* HINT: count of wanted albums */
                nT_('%d wanted album the library already holds was skipped', '%d wanted albums the library already holds were skipped', $skipped),
                $skipped
            ),
            true
        );
    }

    protected function printReport(WantedDownloadRepositoryInterface $downloads): void
    {
        $attempts = $downloads->findRecent(20);
        if ($attempts === []) {
            $this->io()->white(T_('There are no download attempts yet'), true);

            return;
        }

        $rows = [];
        foreach ($attempts as $attempt) {
            $rows[] = [
                T_('ID') => (string) $attempt['id'],
                T_('Artist') => $attempt['artist_name'],
                T_('Album') => $attempt['name'],
                T_('Status') => $attempt['state']->label(),
                T_('Detail') => mb_strimwidth($attempt['detail'] ?? '', 0, 60, '...'),
            ];
        }

        $this->io()->table($rows, ['head' => 'boldGreen']);
    }

    protected function scanFavorites(
        WantedScannerInterface $scanner,
        UserRepositoryInterface $userRepository,
        string $username,
    ): bool {
        if (!AmpConfig::get_bool('wanted')) {
            $this->io()->error(T_('Enable `wanted` in the config to scan'), true);

            return false;
        }

        $user = ($username !== '') ? $userRepository->findByUsername($username) : null;
        if ($username !== '' && !$user instanceof User) {
            $this->io()->error(sprintf(T_('User %s was not found'), $username), true);

            return false;
        }

        $scanned = $scanner->scan($user, function (string $name): void {
            $this->io()->white($name, true);
        });

        $this->io()->green(sprintf(T_('Artists scanned: %d'), $scanned['artists']), true);
        $this->io()->green(sprintf(T_('Albums added: %d'), $scanned['added']), true);

        return true;
    }
}
