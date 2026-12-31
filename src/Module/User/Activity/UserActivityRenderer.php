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

namespace Ampache\Module\User\Activity;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Repository\Model\displayable_item;
use Ampache\Repository\Model\LibraryItemEnum;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\ShownItemInterface;
use Ampache\Repository\Model\User;

final readonly class UserActivityRenderer implements UserActivityRendererInterface
{
    public function __construct(
        private ConfigContainerInterface $configContainer,
        private ModelFactoryInterface $modelFactory,
        private LibraryItemLoaderInterface $libraryItemLoader,
        private UserActivityAccessCheckerInterface $userActivityAccessChecker,
    ) {}

    /**
     * Show the activity entry, or an empty string when the viewer's own catalogs don't cover its object.
     */
    public function show(
        Useractivity $useractivity,
        User $viewer,
    ): string {
        // If user flags aren't enabled don't do anything
        if (!$this->configContainer->get('ratings') || !$useractivity->id) {
            return '';
        }

        if (!$this->userActivityAccessChecker->isVisibleTo($useractivity, $viewer)) {
            return '';
        }

        $user = $this->modelFactory->createUser($useractivity->user);

        $link = $this->getObjectLink($useractivity, $viewer);
        if ($link === null) {
            return '';
        }

        $descr = $user->get_f_link() . ' ';
        $descr .= match ($useractivity->action) {
            'shout' => T_('commented on'),
            'upload' => T_('uploaded'),
            'play' => T_('played'),
            'userflag' => T_('favorited'),
            'follow' => T_('started to follow'),
            'rating' => T_('rated'),
            default => T_('did something on'),
        };

        return sprintf(
            '<div>%s %s %s</div>',
            get_datetime($useractivity->activity_date),
            $descr,
            $link
        );
    }

    /**
     * Build the link to the object the activity was recorded against, or null when it can't be displayed.
     */
    private function getObjectLink(Useractivity $useractivity, User $viewer): ?string
    {
        // a follow records another user, which is not a library item and cannot go through the loader
        if ($useractivity->object_type === 'user') {
            $followed = $this->modelFactory->createUser($useractivity->object_id);

            return ($followed->isNew())
                ? null
                : $followed->get_f_link();
        }

        $objectType = LibraryItemEnum::tryFrom($useractivity->object_type);
        if ($objectType === null) {
            return null;
        }

        $libitem = $this->libraryItemLoader->load($objectType, $useractivity->object_id);
        if (!$libitem instanceof displayable_item || ($libitem instanceof ShownItemInterface && !$libitem->isShownTo($viewer))) {
            return null;
        }

        return (in_array($libitem->get_f_parent_link(), [null, '', '0'], true))
            ? $libitem->get_f_link()
            : $libitem->get_f_link() . '&nbsp;-&nbsp;' . $libitem->get_f_parent_link();
    }
}
