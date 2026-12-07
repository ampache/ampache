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

namespace Ampache\Module\Util;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Database\Search\WithdrawnFilter;
use Ampache\Module\System\Core;
use Ampache\Module\System\LegacyLogger;
use Ampache\Repository\Model\CatalogItemInterface;
use Ampache\Repository\Model\container_item;
use Ampache\Repository\Model\library_item;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\WithdrawableInterface;
use Exception;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use ZipArchive;

final class ZipHandler implements ZipHandlerInterface
{
    /** @var int an archive this old is a dead worker's leftover, not a slow download still running */
    private const int STALE_ZIP_AGE = 86400;

    private ?string $zipFile = null;

    public function __construct(
        private readonly ConfigContainerInterface $configContainer,
        private readonly StreamFactoryInterface $streamFactory,
        private readonly LoggerInterface $logger,
        private readonly LibraryItemLoaderInterface $libraryItemLoader,
    ) {}

    /**
     * Clean up the generated zip file
     */
    public static function destroyZip(?string $zipFile): void
    {
        if ($zipFile && is_file($zipFile)) {
            @unlink($zipFile);
        }
    }

    public function __destruct()
    {
        self::destroyZip($this->zipFile);
    }

    public function getMediaFiles(iterable $medias, int $userId): array
    {
        // a manager still gets the disabled songs in the zip, to check them before turning them back on
        $withDisabled = WithdrawnFilter::seesWithdrawn($userId);
        $media_files  = [];
        $total_size   = 0;
        foreach ($medias as $element) {
            $media       = null;
            $object_type = $element['object_type'];
            if (is_string($object_type)) {
                $object_type = LibraryItemEnum::tryFrom($object_type);
            }

            if ($object_type instanceof LibraryItemEnum) {
                $media = $this->libraryItemLoader->load(
                    $object_type,
                    $element['object_id']
                );
            }

            if (!$media instanceof library_item || $media->isNew()) {
                continue;
            }

            if (
                !$media instanceof container_item
                || !property_exists($media, 'enabled')
                || (!$media->enabled && (!$withDisabled || !$media instanceof WithdrawableInterface))
                || empty($media->file)
                || ($media instanceof CatalogItemInterface && !Catalog::has_access($media->getCatalogId(), $userId))
            ) {
                continue;
            }

            $total_size += $media->size ?? 0;
            $dirname = '';
            $parent  = $media->get_parent();
            if ($parent != null) {
                $className = ObjectTypeToClassNameMapper::map($parent['object_type']->value);
                /** @var class-string<library_item> $className */
                $pobj    = new $className($parent['object_id']);
                $dirname = (string) $pobj->get_fullname();
            }

            if ($dirname !== '' && $dirname !== '0' && !array_key_exists($dirname, $media_files)) {
                $media_files[$dirname] = [];
            }

            $media_files[$dirname][] = Core::conv_lc_file($media->file);
        }

        return [
            'files' => $media_files,
            'total_size' => $total_size,
        ];
    }

    /**
     * Check that an object type is allowed to be zipped.
     */
    public function isZipable(string $object_type): bool
    {
        return in_array(
            $object_type,
            $this->configContainer->getTypesAllowedForZip()
        );
    }

    /**
     * takes array of full paths to medias
     * zips them, adds art and m3u, and sends them
     *
     * @param string $name name of the zip file to be created
     * @param array{total_size: int, files: iterable<iterable<string>>} $files array of full paths to medias to zip create w/ call to get_media_files
     * @param bool $flat_path put the files into a single folder
     */
    public function zip(
        ResponseInterface $response,
        string $name,
        array $files,
        bool $flat_path,
    ): ResponseInterface {
        $art_name    = $this->configContainer->get(ConfigurationKeyEnum::ALBUM_ART_PREFERRED_FILENAME);
        $addart      = $this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::ART_ZIP_ADD);
        $archiveName = (string) preg_replace('/[^a-zA-Z0-9. -]/', '', $name);
        $comment     = (string) $this->configContainer->get(ConfigurationKeyEnum::FILE_ZIP_COMMENT);

        $tmpDir = Core::get_tmp_dir();
        // swept here and not from cron: this is apache's own tmp, which systemd's PrivateTmp hides from cron
        $this->removeStaleZips($tmpDir);
        $this->zipFile = $tmpDir . DIRECTORY_SEPARATOR . uniqid('ampache-zip-');

        ob_end_clean();

        /* Drop the normal Time limit constraints, this can take a while */
        set_time_limit(0);

        // Write/close session data to release session lock for this script.
        // This to allow other pages from the same session to be processed
        // Do NOT change any session variable after this call
        session_write_close();

        // Take whatever we've got and send the zip
        set_memory_limit($files['total_size'] + 32);

        $arc = new ZipArchive();
        $arc->open($this->zipFile, ZipArchive::CREATE);
        if ($comment !== '' && $comment !== '0') {
            $arc->setArchiveComment($comment);
        }

        $playlist = '';
        $folder   = '';
        $artpath  = '';
        foreach ($files['files'] as $file_list) {
            foreach ($file_list as $file) {
                if (!is_file($file)) {
                    continue;
                }

                $dirname = ($flat_path)
                    ? $archiveName
                    : dirname($file);
                $artpath = $dirname . DIRECTORY_SEPARATOR . $art_name;
                $folder  = explode(DIRECTORY_SEPARATOR, $dirname)[substr_count($dirname, DIRECTORY_SEPARATOR)];
                $playlist .= $folder . DIRECTORY_SEPARATOR . basename($file) . "\n";

                $arc->addEmptyDir($folder, ZipArchive::CREATE);
                $arc->addFile($file, $folder . DIRECTORY_SEPARATOR . basename($file));
            }
        }

        if (
            $addart
            && $folder !== ''
            && is_file($artpath)
        ) {
            $arc->addFile($artpath, $folder . DIRECTORY_SEPARATOR . $art_name);
        }

        if ($playlist !== '' && $folder !== '') {
            $arc->addEmptyDir($folder, ZipArchive::CREATE);
            $arc->addFromString($archiveName . ".m3u", $playlist);
        }

        $arc->close();

        // an archive nothing was added to is never written, so streaming it would open a file that is not there
        if (!is_file($this->zipFile)) {
            $this->logger->warning(
                'Nothing left to zip for ' . $archiveName,
                [LegacyLogger::CONTEXT_TYPE => self::class]
            );

            return $response->withStatus(404);
        }

        $this->logger->debug(
            'Sending Zip ' . $archiveName,
            [LegacyLogger::CONTEXT_TYPE => self::class]
        );

        // Various different browsers dislike various characters here. Strip them all for safety.
        $normalizedArchiveName = trim(str_replace(['"', "'", '\\', ';', "\n", "\r"], '', $archiveName . '.zip'));

        $body    = $this->streamFactory->createStreamFromFile($this->zipFile);
        $zipPath = $this->zipFile;

        register_shutdown_function(static function () use ($body, $zipPath): void {
            try {
                // close stream resource first (helps on Windows)
                $body->close();
            } catch (Exception $exception) {
                debug_event(self::class, 'zip error: ' . $exception->getMessage(), 5);
            }

            self::destroyZip($zipPath);
        });

        return $response
            ->withHeader('Content-Type', 'application/zip')
            ->withHeader('Content-Disposition', sprintf("attachment; filename*=UTF-8''%s", rawurlencode($normalizedArchiveName)))
            ->withHeader('Pragma', 'public')
            ->withHeader('Cache-Control', 'public, must-revalidate')
            ->withHeader('Content-Transfer-Encoding', 'binary')
            ->withBody($body);
    }

    /**
     * A worker killed mid download never runs its shutdown function, leaving its zip or libzip's .part behind
     */
    private function removeStaleZips(string $tmpDir): void
    {
        $limit = time() - self::STALE_ZIP_AGE;
        foreach (glob($tmpDir . DIRECTORY_SEPARATOR . 'ampache-zip-*') ?: [] as $file) {
            // another request may have removed it since the glob
            if ((int) @filemtime($file) < $limit) {
                self::destroyZip($file);
            }
        }
    }
}
