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
use Ahc\Cli\IO\Interactor;
use Ampache\Config\AmpConfig;
use Ampache\Module\System\AmpError;
use Ampache\Module\System\Dba;
use Ampache\Module\System\InstallationHelperInterface;
use Ampache\Module\System\Preference;
use Ampache\Module\System\Update\Exception\UpdateException;
use Ampache\Module\System\Update\Exception\UpdateFailedException;
use Ampache\Module\System\Update\UpdaterInterface;
use Ampache\Repository\Model\UpdateInfoEnum;
use Ampache\Repository\UpdateInfoRepositoryInterface;
use Override;

final class InstallerCommand extends Command
{
    public function __construct(
        private readonly InstallationHelperInterface $installationHelper,
        private readonly UpdaterInterface $updater,
        private readonly UpdateInfoRepositoryInterface $updateInfoRepository,
    ) {
        parent::__construct('install', T_('Install the database'));

        $this
            ->option('-U|--dbuser', T_('MySQL Administrative Username'), 'strval')
            ->option('-P|--dbpassword', T_('MySQL Administrative Password'), 'strval')
            ->option('-H|--dbhost', T_('MySQL Hostname'), 'strval')
            ->option('-o|--dbport', T_('MySQL Port'), 'intval')
            ->option('-d|--dbname', T_('Desired Database Name'), 'strval')
            ->option('-u|--ampachedbuser', T_('Ampache Database Username'), 'strval')
            ->option('-p|--ampachedbpassword', T_('Ampache Database Password'))
            ->option('-w|--webpath', T_('Web Path'), 'strval')
            ->option('-f|--force', T_('Overwrite if Config Already Exists'), 'boolval', false)
            ->usage('<bold>  install</end> <comment> ## ' . T_('Displays database update information') . '</end><eol/>');
    }

    public function execute(): int
    {
        $interactor = $this->io();
        $configfile = __DIR__ . '/../../../config/ampache.cfg.php';
        $values     = $this->values();

        $force       = $values['force'];
        $db_user     = $values['dbuser'];
        $db_pass     = $values['dbpassword'];
        $db_host     = $values['dbhost'];
        $db_port     = $values['dbport'];
        $db_name     = $values['dbname'];
        $new_db_user = $values['ampachedbuser'];
        $new_db_pass = $values['ampachedbpassword'];
        $web_path    = $values['webpath'];

        // Make sure we have all the required information
        if (!$db_user || !$db_pass || !$db_host || !$db_name) {
            $this->showHelp();

            return 1;
        }

        // Now let's make sure it's not already installed
        if (!$this->installationHelper->install_check_status($configfile)) {
            if ($force) {
                $interactor->error(
                    T_('Existing Ampache installation found'),
                    true
                );
                $interactor->warn(
                    T_('Force specified, proceeding anyway'),
                    true
                );
            } else {
                // Not an error: finishing the job on the database that is already there is the install
                $interactor->info(
                    T_('Existing Ampache installation found'),
                    true
                );

                return $this->updateExistingInstallation($interactor);
            }
        }

        AmpConfig::set_by_array(
            [
                'web_path' => $web_path,
                'database_name' => $db_name,
                'database_username' => $db_user,
                'database_password' => $db_pass,
                'database_hostname' => $db_host,
                'database_port' => $db_port
            ],
            true
        );

        // Install the database
        if (!$this->installationHelper->install_insert_db($new_db_user, $new_db_pass, true, $force)) {
            $interactor->error(
                T_('Database creation failed'),
                true
            );
            $interactor->error(
                AmpError::get('general'),
                true
            );

            return 1;
        }

        AmpConfig::set_by_array(
            [
                'database_username' => $new_db_user ?? $db_user,
                'database_password' => $new_db_pass ?? $db_pass
            ],
            true
        );

        // Write the config file
        /** @noinspection PhpUnhandledExceptionInspection */
        if (!$this->installationHelper->install_create_config()) {
            $interactor->error(
                T_('Config file creation failed'),
                true
            );
            $interactor->error(
                AmpError::get('general'),
                true
            );

            return 1;
        }

        return 0;
    }

    #[Override]
    protected function defaults(): self
    {
        $this->option('-h, --help', T_('Help'))->on($this->showHelp(...));

        $this->onExit(static fn($exitCode = 0) => exit($exitCode));

        return $this;
    }

    /**
     * Bring an already installed database fully up to date, the same way `admin:updateDatabase -e` would,
     * and return the command's exit code
     */
    private function updateExistingInstallation(Interactor $interactor): int
    {
        if (!Dba::check_database_inserted()) {
            $interactor->error(
                T_('Unable to query the database, check your Ampache config'),
                true
            );

            return 1;
        }

        // Recreate any table the schema is missing before the migrations that expect them run
        try {
            $missing = $this->updater->checkTables(
                true,
                (int) $this->updateInfoRepository->getValueByKey(UpdateInfoEnum::DB_VERSION)
            );
            foreach ($missing as $table_name) {
                /* HINT: filename (File path) OR table name (podcast, video, etc) */
                $interactor->info(sprintf(T_('Missing: %s'), $table_name), true);
            }
        } catch (UpdateFailedException $updateFailedException) {
            $interactor->error(sprintf(T_('Update failed! %s'), $updateFailedException->getMessage()), true);

            return 1;
        }

        // A database left behind by a newer Ampache has to come back down before anything else makes sense
        if ($this->updater->hasOverUpdated()) {
            try {
                $this->updater->rollback();
            } catch (UpdateException $error) {
                $interactor->error(sprintf(T_('Update failed! %s'), $error->getMessage()), true);

                return 1;
            }
        }

        if ($this->updater->hasPendingUpdates()) {
            $interactor->info(T_('Update Now!'), true);

            try {
                $this->updater->update($interactor);
            } catch (UpdateException $error) {
                $interactor->error(sprintf(T_('Update failed! %s'), $error->getMessage()), true);

                return 1;
            }

            $interactor->ok(T_('Updated'), true);
        } else {
            $interactor->info(T_('No Update Needed'), true);
        }

        // Preferences live in the application, not the schema, so migrations never fill their rows in
        Preference::set_defaults();
        Preference::translate_db();

        return 0;
    }
}
