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
use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\System\AmpError;
use Ampache\Module\System\InstallationHelperInterface;
use Override;

final class HtaccessCommand extends Command
{
    public function __construct(
        private readonly ConfigContainerInterface $configContainer,
        private readonly InstallationHelperInterface $installationHelper,
    ) {
        parent::__construct('htaccess', T_('Create .htaccess files'));

        $this
            ->option('-e|--execute', T_('Execute the update'), 'boolval', false)
            ->option('-p|--public', T_('Include the optional web root .htaccess'), 'boolval', false)
            ->usage(
                '<bold>  htaccess -e</end> <comment> ## ' . T_('Recreate Ampache .htaccess files') . '</end><eol/>'
                . '<bold>  htaccess -e -p</end> <comment> ## ' . T_('Include the optional web root .htaccess') . '</end><eol/>'
            );
    }

    public function execute(): int
    {
        $interactor = $this->io();
        $execute    = $this->values()['execute'] === true;
        $public     = $this->values()['public'] === true;

        // Make sure we have all the required information
        if (!$execute) {
            $this->showHelp();

            return 0;
        }

        $public_dir = __DIR__ . '/../../../public';
        $files      = [
            $public_dir . '/client/play/.htaccess',
            $public_dir . '/rest/.htaccess',
            $public_dir . '/jellyfin/.htaccess',
            $public_dir . '/rss/.htaccess',
        ];
        // the web root file is optional hardening, so it is only touched when asked for
        if ($public) {
            $files[] = $public_dir . '/.htaccess';
        }

        // every permission is checked before the first write, so a refusal leaves all the files as they were
        foreach ($files as $file) {
            if (!check_htaccess_writable($file)) {
                $interactor->error(
                    T_('Permission Denied') . ": " . $file,
                    true
                );
                $interactor->error(
                    AmpError::get('general'),
                    true
                );

                return 1;
            }
        }

        foreach ($files as $file) {
            // a fresh install, or one older than the jellyfin and rss rules, does not have every file yet
            if (file_exists($file)) {
                unlink($file);
            }

            if (!$this->installationHelper->install_rewrite_rules($file, $this->configContainer->getWebPath(), false)) {
                $interactor->error(
                    T_('Failed to write config file') . ": " . $file,
                    true
                );
                $interactor->error(
                    AmpError::get('general'),
                    true
                );

                return 1;
            }
        }

        // successfully created htaccess files
        $interactor->white(
            T_('Success'),
            true
        );

        return 0;
    }

    #[Override]
    protected function defaults(): self
    {
        $this->option('-h, --help', T_('Help'))->on($this->showHelp(...));

        $this->onExit(static fn($exitCode = 0) => exit($exitCode));

        return $this;
    }
}
