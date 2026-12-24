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
use Ampache\Module\System\Dba;
use Ampache\Module\System\Preference;
use Ampache\Module\System\Update\Exception\UpdateException;
use Ampache\Module\System\Update\Exception\UpdateFailedException;
use Ampache\Module\System\Update\UpdateHelperInterface;
use Ampache\Module\System\Update\UpdaterInterface;
use Ampache\Repository\Model\UpdateInfoEnum;
use Ampache\Repository\UpdateInfoRepositoryInterface;
use Override;

final class AdminUpdateDatabaseCommand extends Command
{
    public function __construct(
        private readonly UpdateInfoRepositoryInterface $updateInfoRepository,
        private readonly UpdateHelperInterface $updateHelper,
        private readonly UpdaterInterface $updater,
    ) {
        parent::__construct('admin:updateDatabase', T_('Update the database to the latest version'));

        $this
            ->option('-e|--execute', T_('Execute the update'), 'boolval', false)
            ->usage(
                '<bold>  admin:updateDatabase</end> <comment> ## '
                . T_('Display database update information') . '</end><eol/><comment>  '
                . T_('Exit codes: 0 up to date, 1 error, 2 updates pending (use -e|--execute)')
                . '</end><eol/>'
            );
    }

    public function execute(): int
    {
        $updated    = false;
        $interactor = $this->io();
        $execute    = $this->values()['execute'] === true;

        /* HINT: Ampache version string (e.g. 5.4.0-release, develop) */
        $interactor->info(
            sprintf(T_('Ampache version: %s'), AmpConfig::get('version')),
            true
        );
        $interactor->info(
            /* HINT: config version string (e.g. 62) */
            sprintf(T_('Config version: %s'), AmpConfig::get('int_config_version')),
            true
        );

        // Check for a valid connection first
        if (!Dba::check_database()) {
            $interactor->info(
                T_('Database Connection') . ": " . T_('Error'),
                true
            );
            $interactor->eol();

            return 1;
        }

        // an empty or partial schema has no version to migrate from, so the installer is the only way forward
        if (!Dba::check_database_inserted()) {
            $interactor->error(
                T_('Unable to query the database, check your Ampache config'),
                true
            );
            $interactor->eol();

            return 1;
        }

        /* HINT: db version string (e.g. 5.2.0 Build: 006) */
        $interactor->info(
            sprintf(T_('Database version: %s'), $this->retrieveVersion()),
            true
        );

        // missing tables or columns left in place by a dry run are pending work, like a pending update
        $exitCode = 0;

        // check tables
        try {
            $build   = (int) $this->updateInfoRepository->getValueByKey(UpdateInfoEnum::DB_VERSION);
            $missing = $this->updater->checkTables($execute, $build);
            if ($missing->valid()) {
                if (!$execute) {
                    $exitCode = 2;
                }

                $message = ($execute)
                    ? T_('Missing database tables have been created')
                    : T_('Your database is missing these tables. Use -e|--execute to recreate them');
                $interactor->info(
                    $message,
                    true
                );
                foreach ($missing as $table_name) {
                    /* HINT: filename (File path) OR table name (podcast, video, etc) */
                    $interactor->info(
                        sprintf(T_('Missing: %s'), $table_name),
                        true
                    );
                }
            }

            $missingSchema = $this->updater->checkSchema($execute, $build);
            if ($missingSchema->valid()) {
                if (!$execute) {
                    $exitCode = 2;
                }

                $interactor->info(
                    ($execute)
                        ? T_('Missing database columns and indexes have been created')
                        : T_('Your database is missing these columns or indexes. Use -e|--execute to recreate them'),
                    true
                );
                foreach ($missingSchema as $schema_name) {
                    $interactor->info(
                        sprintf(T_('Missing: %s'), $schema_name),
                        true
                    );
                }
            }
        } catch (UpdateFailedException $updateFailedException) {
            $interactor->error(
                sprintf(
                    T_('Update failed! %s'),
                    $updateFailedException->getMessage()
                ),
                true
            );

            return 1;
        }

        // Downgrade higher versions to the correct version
        if ($this->updater->hasOverUpdated()) {
            if ($execute) {
                try {
                    $this->updater->rollback();

                    $interactor->ok(
                        "\n" . T_('Updated'),
                        true
                    );
                    /* HINT: db version string (e.g. 5.2.0 Build: 006) */
                    $interactor->info(
                        sprintf(T_('Database version: %s'), $this->retrieveVersion()),
                        true
                    );
                } catch (UpdateFailedException $error) {
                    $interactor->error(
                        sprintf(
                            T_('Update failed! %s'),
                            $error->getMessage()
                        ),
                        true
                    );

                    return 1;
                }
            } else {
                $interactor->error(
                    T_('Your database version is higher than the Ampache version. Use -e|--execute to rollback'),
                    true
                );
                $interactor->eol();

                return 1;
            }
        }

        if ($this->updater->hasPendingUpdates()) {
            if ($execute) {
                $interactor->info(
                    "\n" . T_('Update Now!'),
                    true
                );
                $interactor->eol();
                $updated = true;
                try {
                    $this->updater->update($interactor);
                } catch (UpdateException $error) {
                    $interactor->error(
                        "\n" . sprintf(T_('Update failed! %s'), $error->getMessage()),
                        true
                    );

                    return 1;
                }
            } else {
                $interactor->warn(
                    "\n" . T_('The following updates need to be performed:'),
                    true
                );
            }
        }

        $result = $this->updater->getPendingUpdates();

        if ($result->valid() === false) {
            if ($updated) {
                // tell the user that the database was updated and the version
                $interactor->ok(
                    "\n" . T_('Updated'),
                    true
                );
                /* HINT: db version string (e.g. 5.2.0 Build: 006) */
                $interactor->info(
                    sprintf(T_('Database version: %s'), $this->retrieveVersion()),
                    true
                );
            } else {
                $interactor->info(
                    T_('No Update Needed'),
                    true
                );
            }

            // Make sure all default preferences are set
            Preference::set_defaults();
        } else {
            foreach ($result as $updateInfo) {
                $interactor->cyan(
                    "\n" . $updateInfo['versionFormatted'],
                    true
                );
                foreach ($updateInfo['migration']->getChangelog() as $changelog) {
                    $interactor->white(
                        sprintf('* %s', $changelog),
                        true
                    );
                }
            }

            // a check run by a script tells pending updates apart from a database that is up to date
            return 2;
        }

        return $exitCode;
    }

    #[Override]
    protected function defaults(): self
    {
        $this->option('-h, --help', T_('Help'))->on($this->showHelp(...));

        $this->onExit(static fn($exitCode = 0) => exit($exitCode));

        return $this;
    }

    private function retrieveVersion(): string
    {
        return $this->updateHelper->formatVersion(
            (string) $this->updateInfoRepository->getValueByKey(UpdateInfoEnum::DB_VERSION)
        );
    }
}
