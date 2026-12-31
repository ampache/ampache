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

use Ahc\Cli\Application;
use Ahc\Cli\Input\Command;
use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Database\DatabaseCharsetUpdaterInterface;
use Ampache\Module\System\Dba;
use Override;

final class UpdateDbCommand extends Command
{
    public function __construct(
        private readonly ConfigContainerInterface $configContainer,
        private readonly DatabaseCharsetUpdaterInterface $databaseCharsetUpdater,
    ) {
        parent::__construct('run:updateDb', T_('Update the database collation and charset'));

        $this
            ->option('-x|--execute', T_('Disables dry-run'), 'boolval', false)
            ->usage('<bold>  run:updateDb</end> <comment> ## ' . T_('Update the database') . '<eol/>');
    }

    public function execute(): int
    {
        if (!$this->app() instanceof Application) {
            return 1;
        }

        $interactor = $this->io();
        $dryRun     = $this->values()['execute'] === false;

        $translated_charset = Dba::translate_to_mysqlcharset($this->configContainer->get('site_charset'));
        $target_charset     = $translated_charset['charset'];
        $target_collation   = $translated_charset['collation'];
        $table_engine       = $this->configContainer->get('database_engine') ?? 'InnoDB';

        $interactor->info(
            T_('This script makes changes to your database based on your config settings'),
            true
        );
        $interactor->info(
            sprintf(T_('Target charset: %s'), $target_charset),
            true
        );
        $interactor->info(
            sprintf(T_('Target collation: %s'), $target_collation),
            true
        );
        $interactor->info(
            sprintf(T_('Table engine: %s'), $table_engine),
            true
        );
        $interactor->eol();

        $mismatches = $this->databaseCharsetUpdater->findMismatches();

        if ($mismatches === []) {
            $interactor->ok(
                T_('Nothing out of sync. No changes needed'),
                true
            );

            return 0;
        }

        /* HINT: %d is a number of database/table/column entries */
        $interactor->warn(
            sprintf(T_('Found %d entries out of sync with your configured charset:'), count($mismatches)),
            true
        );
        foreach ($mismatches as $mismatch) {
            $interactor->white(
                sprintf(
                    '  [%s] %s: %s -> %s',
                    $mismatch['scope'],
                    $this->describe($mismatch),
                    $mismatch['current'],
                    $mismatch['desired']
                ),
                true
            );
        }

        $interactor->eol();

        if ($dryRun) {
            $interactor->info(
                T_('Running in Test Mode. Use -x to execute'),
                true
            );
            $interactor->ok(
                T_('No changes have been made'),
                true
            );

            return 0;
        }

        $interactor->warn(
            "***" . T_("WARNING") . "*** " . T_("Running in Write Mode. Make sure you've tested first!"),
            true
        );

        $exitCode = 0;
        foreach ($this->databaseCharsetUpdater->update() as $result) {
            if ($result['success']) {
                $interactor->ok(
                    sprintf(T_('Fixed %s'), $this->describe($result)),
                    true
                );
            } else {
                $interactor->error(
                    sprintf(T_('Failed to fix %s'), $this->describe($result)),
                    true
                );
                $exitCode = 1;
            }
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

    /**
     * @param array{table: string, column: ?string} $entry
     */
    private function describe(array $entry): string
    {
        return ($entry['column'] !== null)
            ? sprintf('%s.%s', $entry['table'], $entry['column'])
            : $entry['table'];
    }
}
