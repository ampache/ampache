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

use Ampache\Module\Util\FileSystem\FileNameConverter;
use Ampache\Module\Util\FileSystem\FileNameConverterInterface;
use Ampache\Module\Util\Rss\RssFeedTypeFactory;
use Ampache\Module\Util\Rss\RssFeedTypeFactoryInterface;
use Ampache\Module\Util\WebFetcher\CurlClient;
use Ampache\Module\Util\WebFetcher\CurlClientInterface;
use Ampache\Module\Util\WebFetcher\WebFetcher;
use Ampache\Module\Util\WebFetcher\WebFetcherInterface;

use function DI\autowire;

return [
    Horde_Browser::class => autowire(Horde_Browser::class),
    FileNameConverterInterface::class => autowire(FileNameConverter::class),
    RequestParserInterface::class => autowire(RequestParser::class),
    AjaxUriRetrieverInterface::class => autowire(AjaxUriRetriever::class),
    DeletionUrlResolverInterface::class => autowire(DeletionUrlResolver::class),
    EnvironmentInterface::class => autowire(Environment::class),
    ZipHandlerInterface::class => autowire(ZipHandler::class),
    SlideshowInterface::class => autowire(Slideshow::class),
    UiInterface::class => autowire(Ui::class),
    Mailer::class => autowire(),
    MailerInterface::class => autowire(Mailer::class),
    BulkMailerInterface::class => autowire(BulkMailer::class),
    UrlValidatorInterface::class => autowire(UrlValidator::class),
    UtilityFactoryInterface::class => autowire(UtilityFactory::class),
    CurlClientInterface::class => autowire(CurlClient::class),
    WebFetcherInterface::class => autowire(WebFetcher::class),
    RssFeedTypeFactoryInterface::class => autowire(RssFeedTypeFactory::class),
    Waveform::class => autowire(),
    Graph::class => autowire(),
];
