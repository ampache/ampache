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
use Ampache\Module\Album\Export\AlbumArtExporterInterface;
use Ampache\Module\Album\Export\Exception\AlbumArtExportException;
use Ampache\Module\Album\Export\Writer\MetadataWriterTypeEnum;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\System\Dba;
use Ampache\Module\System\LegacyLogger;
use Override;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

final class ExportAlbumArtCommand extends Command
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly AlbumArtExporterInterface $albumArtExporter,
        private readonly ContainerInterface $dic,
    ) {
        parent::__construct('export:albumArt', T_('Export album art'));

        $this
            ->argument('[type]', T_('Metadata write mode (`linux` or `windows`)'), 'linux')
            ->argument('[catalogName]', T_('Name of Catalog (optional)'))
            ->usage('<bold>  export:albumArt</end> <comment>linux some-catalog</end> ## ' . T_('Export album art for Linux from `some-catalog`') . '<eol/>');
    }

    public function execute(
        string $type,
        ?string $catalogName,
    ): int {
        $interactor         = $this->io();
        $metadataWriterType = MetadataWriterTypeEnum::MAP[$type] ?? MetadataWriterTypeEnum::EXPORT_DRIVER_LINUX;

        $interactor->info(
            T_('Start Album Art Dump'),
            true
        );

        $exitCode = 0;
        $catalogs = [];
        if (in_array($catalogName, [null, '', '0'], true)) {
            $catalogs = Catalog::get_all_catalogs();
        } else {
            $db_results = Dba::read('SELECT `id` FROM `catalog` WHERE `name` = ?', [$catalogName]);
            while ($row = Dba::fetch_assoc($db_results)) {
                $catalogs[] = (int) $row['id'];
            }
        }

        foreach ($catalogs as $catalog_id) {
            $catalog = Catalog::create_from_id($catalog_id);
            if (!$catalog instanceof Catalog) {
                break;
            }

            try {
                $this->albumArtExporter->export(
                    $interactor,
                    $catalog,
                    $this->dic->get($metadataWriterType)
                );
            } catch (AlbumArtExportException $error) {
                $this->logger->error(
                    $error->getMessage(),
                    [LegacyLogger::CONTEXT_TYPE => self::class]
                );

                $interactor->error(
                    $error->getMessage(),
                    true
                );

                $exitCode = 1;
            }

            $interactor->info(
                T_('Album Art Dump Complete'),
                true
            );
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
}
