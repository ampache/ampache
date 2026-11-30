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

namespace Ampache\Gui\Asset;

use Ampache\Config\AmpConfig;
use Ampache\Gui\View\AbstractView;
use Ampache\Module\Util\Ui;
use Override;

/**
 * The stylesheet links every page carries.
 *
 * Each url carries its file's mtime (`?v=`), so an edit loads immediately and the web server can let
 * browsers keep the file for a year.
 */
final class StylesheetsView extends AbstractView
{
    private const array LIBRARIES = [
        '/templates/jquery-ui.custom.css',
        '/templates/jquery-editdialog.css',
        '/lib/modules/jquery-ui-ampache/jquery-ui.min.css',
        '/lib/components/tag-it/css/jquery.tagit.css',
        '/lib/components/jquery-contextmenu/jquery.contextMenu.min.css',
        '/lib/components/filepond/filepond.min.css',
    ];

    public function __construct(
        private readonly string $webPath,
    ) {}

    public function getBaseUrl(): string
    {
        return $this->webPath . '/templates/base.css?v=' . Ui::asset_version('/templates/base.css');
    }

    public function getColourUrl(): string
    {
        $file = $this->getThemeColor() . '.css';

        return $this->webPath . $this->getThemePath() . '/' . $file . '?v=' . Ui::asset_version($this->getThemePath() . '/' . $file);
    }

    public function getCustomStyle(): string
    {
        ob_start();
        Ui::show_custom_style();

        return (string) ob_get_clean();
    }

    public function getCustomUrl(): string
    {
        return $this->webPath . '/templates/custom.css?v=' . Ui::asset_version('/templates/custom.css');
    }

    /**
     * @return list<string>
     */
    public function getLibraries(): array
    {
        $libraries = [];
        foreach (self::LIBRARIES as $path) {
            $libraries[] = $this->webPath . $path . '?v=' . Ui::asset_version($path);
        }

        return $libraries;
    }

    public function getPrintUrl(): string
    {
        return $this->webPath . '/templates/print.css?v=' . Ui::asset_version('/templates/print.css');
    }

    public function getRtlUrl(): string
    {
        return $this->webPath . $this->getThemePath() . '/rtl.css?v=' . Ui::asset_version($this->getThemePath() . '/rtl.css');
    }

    /**
     * The theme's own sheets, each with the media it applies to.
     *
     * @return list<array{url: string, media: string}>
     */
    public function getThemeSheets(): array
    {
        $base = AmpConfig::get('theme_css_base', ['default.css', 'screen']);
        $base ??= ['default.css', 'screen'];

        if (is_string($base)) {
            $base = [$base];
        }

        $sheets = [];
        foreach ((array) $base as $entry) {
            $file  = (string) $entry[0];
            $media = (string) ($entry[1] ?? 'screen');
            $url   = $this->webPath . $this->getThemePath() . '/' . $file;
            if (str_ends_with($file, '.css')) {
                $url .= '?v=' . Ui::asset_version($this->getThemePath() . '/' . $file);
            }

            $sheets[] = ['url' => $url, 'media' => $media];
        }

        return $sheets;
    }

    public function hasCustomStylesheet(): bool
    {
        return file_exists(__DIR__ . '/../../../public/templates/custom.css');
    }

    public function showRtl(): bool
    {
        return is_rtl((string) AmpConfig::get('lang', 'en_US'))
            && is_file($this->getThemeFsPath() . '/rtl.css');
    }

    #[Override]
    protected function templateFile(): string
    {
        return $this->findTemplate('asset/stylesheets.phtml');
    }

    private function getThemeColor(): string
    {
        return (string) AmpConfig::get('theme_color', 'dark');
    }

    private function getThemeFsPath(): string
    {
        return __DIR__ . '/../../../public' . $this->getThemePath();
    }

    private function getThemePath(): string
    {
        return AmpConfig::get('theme_path', '/themes/reborn') . '/templates';
    }
}
