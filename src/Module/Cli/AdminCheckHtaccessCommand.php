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
use Ampache\Module\System\InstallationHelperInterface;
use Override;

final class AdminCheckHtaccessCommand extends Command
{
    public function __construct(
        private readonly ConfigContainerInterface $configContainer,
        private readonly InstallationHelperInterface $installationHelper,
    ) {
        parent::__construct('admin:checkHtaccess', T_('Check the .htaccess files against their .htaccess.dist'));

        $this
            ->usage('<bold>  admin:checkHtaccess</end> <comment> ## ' . T_('List the .htaccess files that need updating') . '</end><eol/>');
    }

    /**
     * Exits with 1 when a file is out of date, so an upgrade script can stop on it.
     */
    public function execute(): int
    {
        $interactor = $this->io();
        $outdated   = $this->installationHelper->getOutdatedHtaccessFiles($this->configContainer->getWebPath());
        if ($outdated === []) {
            $interactor->ok(
                T_('The .htaccess files are up to date'),
                true
            );

            return 0;
        }

        $interactor->warn(
            T_('These .htaccess files differ from the .htaccess.dist shipped with this version, update them:'),
            true
        );
        foreach ($outdated as $file) {
            $interactor->warn(
                sprintf('* %s', $file),
                true
            );
        }

        return 1;
    }

    #[Override]
    protected function defaults(): self
    {
        $this->option('-h, --help', T_('Help'))->on($this->showHelp(...));

        $this->onExit(static fn($exitCode = 0) => exit($exitCode));

        return $this;
    }
}
