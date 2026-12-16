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

namespace Ampache\Module\Api\Method\Exception;

use Ampache\Module\Api\Exception\ErrorCodeEnum;

final class RequestParamMissingException extends ApiMethodException
{
    /** @var int $code */
    protected $code = ErrorCodeEnum::BAD_REQUEST;

    protected string $type = 'system';

    /**
     * The parameter the message names, which API8 reports as the error type
     */
    public function getParameter(): string
    {
        $position = strrpos($this->getMessage(), ': ');

        return ($position === false) ? $this->type : substr($this->getMessage(), $position + 2);
    }
}
