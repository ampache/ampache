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

namespace Ampache\Gui\Browse\ListRenderer;

use Ampache\Gui\View\AbstractView;
use Ampache\Module\Database\Query\Browse;
use Ampache\Module\Database\Query\Search;
use Ampache\Repository\Model\Collection;
use Ampache\Repository\Model\displayable_item;
use Ampache\Repository\Model\Folder;
use Ampache\Repository\Model\library_item;
use Ampache\Repository\Model\Playlist;
use Ampache\Repository\Model\PlaylistFolder;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\VisibleItemInterface;
use LogicException;
use Override;

/**
 * Shared plumbing for a browse list renderer.
 *
 * Renderers are shared services, so the previous context is put back after each render: a template that
 * renders a second browse of the same type would otherwise leave this one pointing at the wrong data.
 */
abstract class AbstractBrowseListRenderer extends AbstractView implements BrowseListRendererInterface
{
    private ?BrowseListContext $context = null;

    /** @var array<string, mixed> Values a subclass builds once per render, dropped when that render ends */
    private array $renderCache = [];

    /**
     * The list header appends this to its paging and alpha links, so a filtered browse keeps its filter.
     */
    final public function getArgumentParam(): string
    {
        return $this->getContext()->argumentParam;
    }

    final public function getBrowse(): Browse
    {
        return $this->getContext()->browse;
    }

    /**
     * The grid layout swaps a handful of cell classes, so the two spellings are resolved in one place.
     */
    final public function getCellClass(string $tableClass, string $gridClass): string
    {
        return $this->getBrowse()->is_grid_view() ? $gridClass : $tableClass;
    }

    /**
     * Grid view and the narrow row layout are exclusive, so a list that offers both names the one it is in.
     */
    final public function getLayoutClass(): string
    {
        return $this->getBrowse()->is_grid_view() ? ' gridview' : ' rowlist';
    }

    /**
     * @return list<int>
     */
    final public function getObjectIds(): array
    {
        return array_map(intval(...), array_values($this->getContext()->objectIds));
    }

    /**
     * The container a browse was opened from, e.g. the folder being walked into or the playlist being listed.
     */
    final public function getSupplementalObject(string $name): Collection|Folder|Playlist|PlaylistFolder|Search|null
    {
        return $this->getContext()->supplementalObjects[$name] ?? null;
    }

    final public function getTableClass(): string
    {
        return $this->getBrowse()->is_grid_view() ? ' gridview' : '';
    }

    /**
     * A browse opened from a container passes it as the argument, which is what makes the list orderable.
     */
    final public function hasArgument(): bool
    {
        return !empty($this->getContext()->argument);
    }

    /**
     * A drag-to-reorder list emits the re-init script; the browse decides, not the renderer.
     */
    final public function isReorderable(): bool
    {
        $argument = $this->getContext()->argument;

        return !is_array($argument) && $argument;
    }

    /**
     * An opt-in column: off unless the page asked for it.
     */
    final public function isShown(string $column): bool
    {
        return in_array($column, $this->getBrowse()->get_show_columns(), true);
    }

    #[Override]
    final public function renderList(BrowseListContext $context): string
    {
        $previous          = $this->context;
        $previousCache     = $this->renderCache;
        $this->context     = $context;
        $this->renderCache = [];

        try {
            return $this->render();
        } finally {
            $this->context     = $previous;
            $this->renderCache = $previousCache;
        }
    }

    /**
     * Build a value once for the current render only, so a second browse of the same type rebuilds its own.
     *
     * @param callable(): mixed $builder
     */
    final protected function cachePerRender(string $key, callable $builder): mixed
    {
        if (!array_key_exists($key, $this->renderCache)) {
            $this->renderCache[$key] = $builder();
        }

        return $this->renderCache[$key];
    }

    final protected function getContext(): BrowseListContext
    {
        if (!$this->context instanceof BrowseListContext) {
            throw new LogicException(static::class . ' was rendered outside renderList()');
        }

        return $this->context;
    }

    /**
     * A media the viewer may not see is left out of the list, so a disabled song shows to managers only
     *
     * @phpstan-assert-if-true displayable_item $item
     */
    final protected function isListed(?library_item $item, ?User $viewer): bool
    {
        return $item instanceof displayable_item
            && (!$item instanceof VisibleItemInterface || $item->isVisible($viewer));
    }
}
