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

namespace Ampache\Gui\PrivateMessage;

use Ampache\Gui\Form\AbstractFormView;
use Ampache\Repository\Model\PrivateMessageInterface;
use Override;

/**
 * A single private message.
 */
final class PrivateMessageView extends AbstractFormView
{
    public function __construct(
        string $webPath,
        private readonly PrivateMessageInterface $message,
    ) {
        parent::__construct($webPath);
    }

    public function getMessage(): PrivateMessageInterface
    {
        return $this->message;
    }

    /**
     * The message as escaped html with line breaks and http(s) urls turned into links
     */
    public function getMessageHtml(): string
    {
        $html = nl2br($this->e($this->message->getMessage()));

        return (string) preg_replace_callback(
            '#https?://[^\s<]+#i',
            function (array $match): string {
                // sentence punctuation after a url belongs to the sentence
                $url  = rtrim($match[0], '.,;:!?)');
                $tail = substr($match[0], strlen($url));

                return '<a href="' . $url . '" target="_blank" rel="noopener noreferrer">' . $url . '</a>' . $tail;
            },
            $html
        );
    }

    #[Override]
    protected function templateFile(): string
    {
        return $this->findTemplate('private_message.phtml');
    }
}
