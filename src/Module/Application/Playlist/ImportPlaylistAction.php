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

namespace Ampache\Module\Application\Playlist;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Application\ApplicationActionInterface;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Catalog\PlaylistImporter;
use Ampache\Module\System\Core;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class ImportPlaylistAction implements ApplicationActionInterface
{
    public const string REQUEST_KEY = 'import_playlist';

    public function __construct(
        private UiInterface $ui,
        private ConfigContainerInterface $configContainer,
        private RequestParserInterface $requestParser,
    ) {}

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        // A no-auth/demo guest still resolves to a real User instance, so require real account access here, before ever touching the uploaded file.
        if (
            $gatekeeper->mayAccess(AccessTypeEnum::INTERFACE, AccessLevelEnum::USER) === false
            || $this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::DEMO_MODE)
            || !$this->requestParser->verifyForm('import_playlist')
        ) {
            throw new AccessDeniedException();
        }

        $this->ui->showHeader();

        // $_FILES is empty whenever this action is reached without an upload -- a bare GET, or a POST
        // whose file exceeded the upload limit. Leaving $filename empty routes that into the existing
        // "There Was a Problem" branch below instead of erroring on a missing key.
        $upload        = $_FILES['filename'] ?? [];
        $uploadTmpName = (string) ($upload['tmp_name'] ?? '');
        $uploadName    = (string) ($upload['name'] ?? '');
        $filename      = '';
        $importDir     = '';
        if (
            $uploadTmpName !== ''
            && in_array(pathinfo($uploadName, PATHINFO_EXTENSION), ['asx', 'm3u', 'm3u8', 'pls', 'xspf'], true)
        ) {
            // the playlist is named after the file, so keep the name inside a directory nobody else can guess or read
            $importDir = dirname($uploadTmpName) . '/ampache-import-' . bin2hex(random_bytes(16));
            if (mkdir($importDir, 0700)) {
                $filename = $importDir . '/' . basename($uploadName);
                if (!move_uploaded_file($uploadTmpName, $filename)) {
                    $filename = '';
                }
            }
        }

        // allow setting public or private for your imports
        $playlist_type = (string) filter_input(INPUT_POST, 'playlist_visibility', FILTER_SANITIZE_SPECIAL_CHARS);

        $user   = Core::get_global('user');
        $result = ($user instanceof User && $filename !== '')
            ? PlaylistImporter::import_playlist($filename, $user->getId(), $playlist_type)
            : null;

        if ($filename !== '' && is_file($filename)) {
            unlink($filename);
        }
        if ($importDir !== '' && is_dir($importDir)) {
            rmdir($importDir);
        }

        if ($result !== null) {
            $url   = 'show_playlist&playlist_id=' . $result['id'];
            $title = T_('No Problem');
            $body  = scrub_out(basename($uploadName));
            $body .= '<br />'
                /* HINT: Number of songs */
                . sprintf(nT_("Successfully imported playlist with %d song.", "Successfully imported playlist with %d songs.", $result['count']), $result['count']);
            if (!empty($result['results'])) {
                $body .= "<table class=\"tabledata striped-rows\">\n<thead><tr class=\"th-top\">\n<th>" . T_('Track') . "</th><th>" . T_('File') . "</th><th>" . T_('Status') . "</th>\n<tbody>\n";
                foreach ($result['results'] as $file) {
                    if ($file['found']) {
                        $body .= "<tr>\n<td>" . $file['track'] . "</td><td>" . scrub_out($file['file']) . "</td><td>" . T_('Success') . "</td>\n</tr>\n";
                    } else {
                        $body .= "<tr><td></td><td>" . scrub_out($file['file']) . "</td><td>" . T_('Failure') . "</td></tr>\n";
                    }

                    flush();
                }

                // foreach songs
                $body .= "</tbody></table>\n";
            }
        } else {
            $url   = 'show_import_playlist';
            $title = T_('There Was a Problem');
            $body  = T_('The Playlist could not be imported') . ': ' . T_('No valid songs found in playlist file');
        }

        $this->ui->showConfirmation(
            $title,
            $body,
            sprintf(
                '%s/playlist.php?action=%s',
                $this->configContainer->getWebPath('/client'),
                $url
            )
        );

        $this->ui->showQueryStats();
        $this->ui->showFooter();

        return null;
    }
}
