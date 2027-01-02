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

namespace Ampache\Module\Application\Upload;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Gui\Upload\UploadView;
use Ampache\Module\Application\ApplicationActionInterface;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Art\Art;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Catalog\Catalog_local;
use Ampache\Module\System\Core;
use Ampache\Module\Util\AjaxUriRetrieverInterface;
use Ampache\Module\Util\Ui;
use Ampache\Module\Util\UiInterface;
use Ampache\Module\Util\Upload;
use Ampache\Module\Util\UploadStaging;
use Ampache\Module\Util\UtilityFactoryInterface;
use Ampache\Repository\LicenseRepositoryInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\License;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * The new upload page: a drop is received at once but waits unpublished, in albums the user can fix.
 */
final readonly class StagedAction implements ApplicationActionInterface
{
    public const string REQUEST_KEY = 'staged';

    public function __construct(
        private ConfigContainerInterface $configContainer,
        private ResponseFactoryInterface $responseFactory,
        private UiInterface $ui,
        private AjaxUriRetrieverInterface $ajaxUriRetriever,
        private UtilityFactoryInterface $utilityFactory,
        private LicenseRepositoryInterface $licenseRepository,
    ) {}

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        $user = $gatekeeper->getUser();
        if (!$user instanceof User || !$gatekeeper->mayUpload()) {
            throw new AccessDeniedException();
        }

        $catalog   = Catalog::create_from_id($this->configContainer->getInt(ConfigurationKeyEnum::UPLOAD_CATALOG));
        $staging   = UploadStaging::forUser($user);
        $operation = (string) ($request->getQueryParams()['op'] ?? '');
        if ($operation === '') {
            $this->showPage($catalog, $staging);

            return null;
        }

        if (!$catalog instanceof Catalog_local || !$staging instanceof UploadStaging) {
            return $this->json(['error' => sprintf(T_('Not Found: %s'), 'upload_catalog')], 404);
        }

        // Catalog_local::add_file flushes its progress unless CLI is set, which would break the json answer
        if (!defined('CLI')) {
            define('CLI', true);
        }

        ob_start();
        try {
            return $this->operate($operation, $request, $gatekeeper, $catalog, $user, $staging);
        } finally {
            ob_end_clean();
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data, int $status = 200): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', 'application/json');
        $response->getBody()->write((string) json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE));

        return $response;
    }

    private function operate(
        string $operation,
        ServerRequestInterface $request,
        GuiGatekeeperInterface $gatekeeper,
        Catalog_local $catalog,
        User $user,
        UploadStaging $staging,
    ): ResponseInterface {
        if ($operation === 'cover') {
            $cover = $staging->cover((string) ($request->getQueryParams()['group'] ?? ''));
            if ($cover === null) {
                return $this->responseFactory->createResponse(404);
            }

            $response = $this->responseFactory->createResponse()
                ->withHeader('Content-Type', $cover['mime'])
                ->withHeader('X-Content-Type-Options', 'nosniff')
                ->withHeader('Cache-Control', 'no-store');
            $response->getBody()->write($cover['raw']);

            return $response;
        }

        if ($operation === 'state') {
            return $this->json(['state' => $staging->read($catalog)]);
        }

        // every other operation changes files, and a cross-site form cannot send this header
        if (
            $request->getMethod() !== 'POST'
            || $request->getHeaderLine('X-Requested-With') !== 'XMLHttpRequest'
            || $gatekeeper->isDemoMode()
        ) {
            throw new AccessDeniedException();
        }

        $body   = (array) $request->getParsedBody();
        $result = [];
        switch ($operation) {
            case 'stage':
                if (!Upload::check($catalog->getId()) instanceof Catalog) {
                    return $this->json(['error' => T_('This file was refused: check its type and size')], 400);
                }

                if (!$staging->stage($catalog, $this->utilityFactory, (string) $_FILES['upl']['tmp_name'], (string) $_FILES['upl']['name'])) {
                    return $this->json(['error' => T_('The file could not be stored')], 500);
                }

                // the page asks for the state in turn, as the answers of two files sent side by side cross
                return $this->json([]);
            case 'save':
                $license_ids = array_map(static fn(License $license): int => $license->getId(), $this->licenseRepository->findOffered());
                $staging->save((array) json_decode((string) ($body['layout'] ?? ''), true), $license_ids);
                break;
            case 'setcover':
                $group = (string) ($body['group'] ?? '');
                $file  = $request->getUploadedFiles()['cover'] ?? null;
                $raw   = '';
                $error = UPLOAD_ERR_NO_FILE;
                $sent  = '';
                if ($file instanceof UploadedFileInterface) {
                    $error = $file->getError();
                    $sent  = $file->getClientMediaType() ?? '';
                    if ($error === UPLOAD_ERR_OK) {
                        $raw = (string) $file->getStream();
                    }
                }

                // outside the server's art size limits the album would be published without it
                if (Core::image_mime($raw) !== null && !Art::check_dimensions(Core::image_dimensions($raw))) {
                    return $this->json(['error' => T_('This image was refused: its size is outside the limits set on this server')], 400);
                }

                if (!$staging->setCover($group, $raw)) {
                    // the same answer covers a lost upload, an unreadable image and an album the server lacks
                    $reason = sprintf(
                        'Cover refused: upload error %d, %d bytes, sent as "%s", read as "%s", album %s',
                        $error,
                        strlen($raw),
                        $sent,
                        Core::image_mime($raw) ?? '',
                        $group
                    );
                    debug_event(self::class, $reason, 2);

                    return $this->json(['error' => T_('This image was refused: only JPEG, PNG, GIF and WebP are taken')], 400);
                }

                break;
            case 'resetcover':
                $staging->resetCover((string) ($body['group'] ?? ''));
                break;
            case 'removecover':
                $staging->removeCover((string) ($body['group'] ?? ''));
                break;
            case 'remove':
                $staging->remove(array_map(strval(...), (array) ($body['items'] ?? [])));
                break;
            case 'publish':
                $outcome = $staging->publish($catalog, $this->utilityFactory, $user, (string) ($body['group'] ?? ''), (string) ($body['folder'] ?? ''));
                $stored  = [];
                foreach ($outcome['published'] as $item_id => $song_id) {
                    $stored[$item_id] = $this->stored($song_id);
                }

                $result = ['errors' => $outcome['errors'], 'stored' => $stored];
                break;
            default:
                return $this->json(['error' => 'unknown operation'], 400);
        }

        return $this->json($result + ['state' => $staging->read($catalog)]);
    }

    /**
     * The page itself, or why it cannot be used on this server.
     */
    private function showPage(?Catalog $catalog, ?UploadStaging $staging): void
    {
        // also run from the session cleanup, but a quiet server may seldom get there
        UploadStaging::garbage_collection();

        $web_path = $this->configContainer->getWebPath();
        $this->ui->showHeader();
        if (!$catalog instanceof Catalog_local) {
            /* HINT: Requested object string/id/type ("album", "myusername", "some song title", 1298376) */
            echo sprintf(T_('Not Found: %s'), 'upload_catalog') . '<br>' . '<a href="https://ampache.org/docs/help/upload-catalogs" target="_blank">' . T_('Help') . " " . Ui::get_material_symbol('open_in_new', T_('Link')) . "</a>";
        } elseif (!$staging instanceof UploadStaging) {
            echo T_('The new upload page keeps files waiting in local_metadata_dir: ask an administrator to set it.') . '<br>' . '<a href="' . $web_path . '/upload.php">' . T_('Upload') . '</a>';
        } else {
            echo new UploadView($web_path, $this->ajaxUriRetriever->getAjaxServerUri() . '/fs.ajax.php', Upload::max_upload_bytes(), true, $this->licenseRepository->findOffered())->render();
        }

        $this->ui->showQueryStats();
        $this->ui->showFooter();
    }

    /**
     * The song, license, album and artist a published file became, as links for the page.
     *
     * @return array{song?: array{name: string, url: string}, license?: string, album?: array{name: string, url: string}, artist?: array{name: string, url: string}}
     */
    private function stored(int $song_id): array
    {
        if ($song_id === 0) {
            return [];
        }

        $song   = new Song($song_id);
        $stored = [];
        $items  = ['song' => $song, 'album' => new Album($song->album), 'artist' => new Artist((int) $song->artist)];
        foreach ($items as $key => $item) {
            if (!$item->isNew()) {
                $stored[$key] = ['name' => (string) $item->get_fullname(), 'url' => $item->get_link()];
            }
        }

        $license = $song->getLicense();
        if ($license instanceof License) {
            $stored['license'] = $license->getName();
        }

        return $stored;
    }
}
