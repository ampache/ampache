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

namespace Ampache\Module\Application\Image;

use Ampache\Config\AmpConfig;
use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Gui\Art\BigArtView;
use Ampache\Module\Api\Method\ArtVisibilityTrait;
use Ampache\Module\Application\ApplicationActionInterface;
use Ampache\Module\Art\Art;
use Ampache\Module\Art\Generated\GeneratedArtServiceInterface;
use Ampache\Module\Authentication\AuthenticationManagerInterface;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\System\Core;
use Ampache\Module\System\LegacyLogger;
use Ampache\Module\System\Session;
use Ampache\Module\Util\Horde_Browser;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\User;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;

abstract readonly class AbstractShowAction implements ApplicationActionInterface
{
    use ArtVisibilityTrait;

    public function __construct(
        private RequestParserInterface $requestParser,
        private AuthenticationManagerInterface $authenticationManager,
        private ConfigContainerInterface $configContainer,
        private Horde_Browser $horde_browser,
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory,
        private LoggerInterface $logger,
        private GeneratedArtServiceInterface $generatedArt,
        private ModelFactoryInterface $modelFactory,
    ) {}

    public function run(ServerRequestInterface $request, GuiGatekeeperInterface $gatekeeper): ?ResponseInterface
    {
        $response = $this->responseFactory->createResponse();

        // a private list's art is only for who may open it, so those urls are checked even when images are public
        $usesSessions  = $this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::USE_AUTH)
            && $this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::REQUIRE_SESSION);
        $privateImages = $usesSessions && $this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::PUBLIC_IMAGES) === false;
        $viewerName    = ($privateImages) ? $this->findViewerName() : null;
        if ($privateImages && $viewerName === null) {
            $this->logger->warning(
                'Access denied: No valid session found',
                [LegacyLogger::CONTEXT_TYPE => self::class]
            );

            return $response->withStatus(
                403,
                'Access denied: No valid session found'
            );
        }

        // If we aren't resizing just trash thumb
        if ($this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::RESIZE_IMAGES) === false) {
            $_GET['thumb'] = null;
            $_GET['size']  = null;
        }

        $thumb = (int) filter_input(INPUT_GET, 'thumb', FILTER_SANITIZE_NUMBER_INT);
        $size  = ($thumb === 0)
            ? filter_input(INPUT_GET, 'size', FILTER_SANITIZE_SPECIAL_CHARS, FILTER_NULL_ON_FAILURE) ?? 'original'
            : 'original';
        // the image row an Art::url() or Art::display() url was built for; a new image gets a new row
        $requestedId = (int) filter_input(INPUT_GET, 'id', FILTER_SANITIZE_NUMBER_INT);
        $kind        = (array_key_exists('kind', $_GET) && $_GET['kind'] == 'preview')
            ? 'preview'
            : 'default';

        // Naming them in the url gives one link that draws the same tile for everyone who opens it,
        // whatever their own settings are, and makes a tile reproducible while debugging.
        $forceGenerated = (filter_input(INPUT_GET, 'generate', FILTER_SANITIZE_NUMBER_INT) === '1');
        // a caller that renders no svg says so, and a link preview scraper never renders one on its own
        $noSvg           = (filter_input(INPUT_GET, 'nosvg', FILTER_SANITIZE_NUMBER_INT) === '1');
        $previewMotif    = filter_input(INPUT_GET, 'preview', FILTER_SANITIZE_SPECIAL_CHARS, FILTER_NULL_ON_FAILURE);
        $wantedTemplate  = filter_input(INPUT_GET, 'template', FILTER_SANITIZE_SPECIAL_CHARS, FILTER_NULL_ON_FAILURE);
        $wantedTemplate  = is_string($wantedTemplate) ? $wantedTemplate : null;

        // the preferences page shows one of these beside every template, so a listener can see a design
        // before picking it rather than choosing a name out of a list
        if ($forceGenerated && is_string($previewMotif) && $previewMotif !== '') {
            $preview = $this->generatedArt->renderPreview(
                $previewMotif,
                $wantedTemplate,
                Art::fallback_edge(is_string($size) ? $size : null)
            );

            if ($preview !== null) {
                return $this->svgResponse($response, $preview);
            }
        }

        $image       = '';
        $mime        = '';
        $filename    = '';
        $etag        = '';
        $cacheHeader = 'private';
        $typeManaged = false;
        if (array_key_exists('type', $_GET)) {
            switch ($_GET['type']) {
                case 'popup':
                    $typeManaged = true;
                    echo new BigArtView(
                        (string) Art::url((int) Core::get_get('id'), 'album'),
                        str_replace('_', '-', (string) AmpConfig::get('lang', 'en_US')),
                        (string) AmpConfig::get('site_charset', 'UTF-8'),
                        (string) AmpConfig::get('site_title')
                    )->render();
                    break;
                case 'session':
                    Session::check();
                    // If we need to pull the data out of the session
                    if (array_key_exists('form', $_SESSION)) {
                        $filename    = $this->requestParser->getFromRequest('image_index');
                        $object_type = $this->requestParser->getFromRequest('object_type');
                        // a stale/expired session, or an image_index outside the candidate list, leaves no data to draw
                        $imageData   = $_SESSION['form']['images'][$filename] ?? [];
                        $image       = Art::get_from_source($imageData, $object_type);
                        // the type can come from a tag inside the file, so anything a browser would run is served as bytes
                        $mime        = (string) ($imageData['mime'] ?? '');
                        $mime        = (preg_match('#^image/(?!svg)[a-z0-9.+-]+$#i', $mime) === 1) ? $mime : 'application/octet-stream';
                        $typeManaged = true;
                    }

                    break;
            }
        }

        if (!$typeManaged) {
            $itemConfig = $this->getFileName($request);

            if ($itemConfig === null) {
                return $response->withStatus(
                    404,
                    'Bad Request: Invalid URL'
                );
            }

            [$filename, $objectId, $type] = $itemConfig;

            if ($usesSessions && in_array($type, ['playlist', 'search'], true)) {
                $viewerName ??= $this->findViewerName();
                $viewer = ($viewerName === null) ? null : User::get_from_username($viewerName);
                if (!$this->isListVisible($this->modelFactory, $type, $objectId, $viewer)) {
                    return $response->withStatus(403, 'Access denied');
                }
            }

            $art      = new Art($objectId, $type, $kind);
            $has_info = $art->has_db_info($size ?: 'original');
            $has_size = $size && preg_match('/^\d+x\d+$/', $size);
            // a list with no art may be given a mosaic of its covers, saved first so it is served like any other art
            if (!$has_info && $kind === 'default' && !$forceGenerated && $art->store_mosaic()) {
                $has_info = $art->has_db_info($size ?: 'original');
            }

            if (!$has_info) {
                // show a fallback image
                $rootimg = sprintf(
                    '%s/../../../../public/client/images/',
                    __DIR__
                );

                $mime       = 'image/png';
                $defaultimg = ($type === 'folder') ? '' : $this->configContainer->get('custom_blankalbum');

                // A drawn tile at least says which item is missing its cover, where one shared placeholder
                // turns a whole grid into the same picture. Nothing is stored: the svg is rebuilt per request.
                $generated = (
                    !$noSvg
                    && ($forceGenerated || $this->generatedArt->isEnabled())
                    && (empty($defaultimg) || $forceGenerated)
                )
                    ? $this->generatedArt->render(
                        $type,
                        $objectId,
                        $has_size ? Art::fallback_edge($size) : 400,
                        $wantedTemplate,
                        $forceGenerated
                    )
                    : null;

                if ($generated !== null) {
                    return $this->svgResponse($response, $generated);
                }

                if (
                    !empty($defaultimg)
                    && (str_starts_with($defaultimg, "http://") || str_starts_with($defaultimg, "https://"))
                ) {
                    // A remote placeholder was being fetched server side on every miss, then passed through.
                    // Hand the browser the url instead: one image it can cache, rather than one per object.
                    // The redirect carries the same expiry as an image, or every page view would ask again.
                    return $this->responseFactory
                        ->createResponse(302)
                        ->withHeader('Location', $defaultimg)
                        ->withHeader('Expires', gmdate('D, d M Y H:i:s \G\M\T', time() + (60 * 60 * 24 * 7)))
                        ->withHeader('Cache-Control', 'private, max-age=604800');
                }

                // the closest pre-rendered file, so a 200x200 slot is not handed the 1400x1400 original
                $suffix     = ($has_size) ? Art::fallback_size($size) : '';
                $filename   = Art::fallback_image_name($type);
                $defaultimg = $rootimg . $filename . $suffix . ".png";
                $etag       = "EmptyMediaAlbum" . $suffix;
                $image      = file_get_contents($defaultimg);
            } else {
                // show the original image or thumbnail
                $etag       = $type . '_' . $art->id . '_' . $size;
                // a url naming the row it gets changes along with the image, so the browser never has to ask again
                if ($requestedId === $art->id) {
                    $cacheHeader = 'private, max-age=31536000, immutable';
                }

                $thumb_data = [];
                if ($has_size) {
                    if ($art->thumb && $art->thumb_mime) {
                        // found the thumb by looking up the size
                        $art->raw_mime = $art->thumb_mime;
                        $art->raw      = $art->thumb;
                    }
                } elseif (array_key_exists('thumb', $_GET) && $thumb > 0) {
                    // thumbs should be avoided but can still be used
                    $size_array = Art::get_thumb_size($thumb);
                    $thumb_data = $art->get_thumb($size_array);
                    $etag       = $type . '_' . $art->id . '_thumb_' . $thumb;
                }

                $mime = (array_key_exists('thumb_mime', $thumb_data))
                    ? $thumb_data['thumb_mime']
                    : $art->raw_mime;
                $image = (array_key_exists('thumb', $thumb_data))
                    ? $thumb_data['thumb']
                    : $art->raw;
            }
        }

        if (!empty($image)) {
            $extension = Art::extension((string) $mime);
            // a header, not html: getDownloadHeaders() already strips what could break out of it
            $filename  = $filename . '.' . $extension;

            // Send the headers and output the image
            if ($etag !== '') {
                $response = $response->withHeader(
                    'ETag',
                    '"' . $etag . '"'
                )->withHeader(
                    'Expires',
                    gmdate('D, d M Y H:i:s \G\M\T', time() + (60 * 60 * 24 * 7)) // 7 day
                )->withHeader(
                    'Cache-Control',
                    $cacheHeader
                )->withHeader(
                    'Last-Modified',
                    gmdate('D, d M Y H:i:s \G\M\T', time())
                );
            }

            // That means the client has a cached version of the image
            $reqheaders = getallheaders();
            if (
                array_key_exists('If-Modified-Since', $reqheaders)
                && array_key_exists('If-None-Match', $reqheaders)
                && (!array_key_exists('Cache-Control', $reqheaders) || $reqheaders['Cache-Control'] != 'no-cache')
            ) {
                $cetag = str_replace('"', '', $reqheaders['If-None-Match']);
                // Same image than the cached one? Use the cache.
                if (
                    !is_array($cetag)
                    && $cetag === $etag
                ) {
                    return $response->withStatus(304);
                }
            }

            $headers = $this->horde_browser->getDownloadHeaders($filename, $mime, true);

            foreach ($headers as $headerName => $value) {
                $response = $response->withHeader($headerName, $value);
            }

            $response = $response->withHeader(
                'Access-Control-Allow-Origin',
                '*'
            )->withBody(
                $this->streamFactory->createStream($image)
            );
        }

        return $response;
    }

    /**
     * @return null|array{
     *  0: string,
     *  1: int,
     *  2: string
     * }
     */
    abstract protected function getFileName(
        ServerRequestInterface $request,
    ): ?array;

    /**
     * The user behind the request's cookie, api key or subsonic token, or null when it carries no valid one
     */
    private function findViewerName(): ?string
    {
        // regular auth
        $auth = $this->requestParser->getFromRequest('auth');
        // subsonic apiKey auth
        $apiKey = $this->requestParser->getFromRequest('apiKey');
        // subsonic token and salt auth
        $token_check = $this->authenticationManager->tokenLogin(
            $this->requestParser->getFromRequest('u'),
            $this->requestParser->getFromRequest('t'),
            $this->requestParser->getFromRequest('s')
        );

        $cookie = $_COOKIE[$this->configContainer->get('session_name') ?? 'ampache'] ?? null;

        $apiSession = $auth;
        if ($auth === '' || $auth === '0') {
            $apiSession = $apiKey;
        }

        // Check to see if they've got an interface session or a valid API session
        $interfaceSession = (string) ($cookie ?? $auth);
        if (Session::exists(AccessTypeEnum::INTERFACE->value, $interfaceSession)) {
            // image.php loads no session, so the name comes from the session row rather than the global user
            return Session::username($interfaceSession);
        }

        if (Session::exists(AccessTypeEnum::API->value, $apiSession)) {
            return Session::username($apiSession);
        }

        if (isset($token_check['success']) && $token_check['success']) {
            return (string) ($token_check['username'] ?? '');
        }

        return null;
    }

    /**
     * @param array{svg: string, etag: string} $generated
     */
    private function svgResponse(ResponseInterface $response, array $generated): ResponseInterface
    {
        $sent = getallheaders()['If-None-Match'] ?? '';
        if (is_string($sent) && str_replace('"', '', $sent) === $generated['etag']) {
            return $response->withStatus(304);
        }

        return $response
            ->withHeader('Content-Type', 'image/svg+xml')
            ->withHeader('Content-Length', (string) strlen($generated['svg']))
            ->withHeader('ETag', $generated['etag'])
            ->withHeader('Cache-Control', 'private, max-age=86400')
            ->withHeader('Access-Control-Allow-Origin', '*')
            ->withBody($this->streamFactory->createStream($generated['svg']));
    }
}
