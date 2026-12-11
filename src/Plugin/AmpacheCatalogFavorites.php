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

namespace Ampache\Plugin;

use Ampache\Config\AmpConfig;
use Ampache\Module\Api\Ajax;
use Ampache\Module\Authorization\Access;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Playback\Stream_Playlist;
use Ampache\Module\Statistics\Rating;
use Ampache\Module\Statistics\StatsListBuilderInterface;
use Ampache\Module\Statistics\Userflag;
use Ampache\Module\System\Plugin\Plugin;
use Ampache\Module\System\Preference;
use Ampache\Module\Util\Ui;
use Ampache\Repository\Model\Share;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Override;

class AmpacheCatalogFavorites extends AmpachePlugin implements PluginDisplayHomeInterface
{
    #[Override]
    public string $categories = 'home';

    #[Override]
    public string $description = 'Catalog favorites on homepage';

    #[Override]
    public string $max_ampache = '999999';

    #[Override]
    public string $min_ampache = '370021';

    #[Override]
    public string $name = 'Catalog Favorites';

    #[Override]
    public string $url = '';

    #[Override]
    public string $version = '000004';

    private bool $compact  = false;
    private bool $gridview = false;

    // These are internal settings used by this class, run this->load to fill them out
    private int $maxitems = 5;
    private int $order    = 0;

    /**
     * Constructor
     */
    public function __construct(
        private readonly StatsListBuilderInterface $statsListBuilder,
    ) {
        $this->description = T_('Catalog favorites on homepage');
    }

    /**
     * display_home
     * This display the module in home page
     */
    public function display_home(): void
    {
        if ($this->maxitems < 0) {
            return;
        }

        $userflags = $this->statsListBuilder->flagged('song', null, $this->maxitems);
        Song::build_cache($userflags);
        if (
            AmpConfig::get('ratings')
            && $userflags !== []
        ) {
            $divString = ($this->order > 0)
                ? '<div class="catalogfav" style="--order: ' . $this->order . '">'
                : '<div class="catalogfav">';
            echo $divString;
            Ui::show_box_top(T_('Highlight'));
            if ($this->compact) {
                $showAlbum    = AmpConfig::get('album_group');
                $show_ratings = User::is_registered(); ?>
                <table class="tabledata striped-rows">
                <thead>
                <tr class="th-top">
                    <th class="cel_play"></th>
                    <th class="cel_cover optional"><?php echo T_('Art'); ?></th>
                    <th class="cel_song"><?php echo T_('Song'); ?></th>
                    <th class="cel_add"></th>
                    <th class="cel_artist"><?php echo T_('Song Artist'); ?></th>
                    <th class="cel_album"><?php echo T_('Album'); ?></th>
                    <th class="cel_year"><?php echo T_('Year'); ?></th>
                    <?php if ($show_ratings) { ?>
                        <th class="cel_ratings optional"><?php echo T_('Rating'); ?></th>
                    <?php }
                    ?>
                    <th class="cel_action essential"><?php echo T_('Action'); ?></th>
                </tr>
                </thead>
                <tbody>
                <?php $count = 0;
                foreach ($userflags as $userflag) {
                    $item = new Song($userflag);
                    if ($item->isNew() === false) { ?>
                        <tr>
                            <td class="cel_play">
                                <span class="cel_play_content">&nbsp;</span>
                                <div class="cel_play_hover">
                                    <?php if (AmpConfig::get('directplay')) { ?>
                                        <?php echo Ajax::button('?page=stream&action=directplay&object_type=song&object_id=' . $item->id, 'play_circle', T_('Play'), 'play_song_' . $count . '_' . $item->id); ?>
                                        <?php if (Stream_Playlist::check_autoplay_next()) { ?>
                                            <?php echo Ajax::button('?page=stream&action=directplay&object_type=song&object_id=' . $item->id . '&playnext=true', 'menu_open', T_('Play next'), 'nextplay_song_' . $count . '_' . $item->id); ?>
                                        <?php }
                                        ?>
                                        <?php if (Stream_Playlist::check_autoplay_append()) { ?>
                                            <?php echo Ajax::button('?page=stream&action=directplay&object_type=song&object_id=' . $item->id . '&append=true', 'low_priority', T_('Play last'), 'addplay_song_' . $count . '_' . $item->id); ?>
                                        <?php }
                                        ?>
<?php }
                                    ?>
                                </div>
                            </td>
                            <td class="cel_cover">
                                <div class="art-thumb-80">
                                    <?php $item->display_art(['width' => 80, 'height' => 80]); ?>
                                </div>
                            </td>
                            <td class="cel_song"><?php echo $item->get_f_link(); ?></td>
                            <td class="cel_add">
                                <span class="cel_item_add">
                                    <?php echo Ajax::button('?action=basket&type=song&id=' . $item->id, 'new_window', T_('Add to Temporary Playlist'), 'add_' . $count . '_' . $item->id); ?>
                                    <a id="<?php echo 'add_to_playlist_' . $count . '_' . $item->id; ?>" onclick="showPlaylistDialog(event, 'song', '<?php echo $item->id; ?>')">
                                        <?php echo Ui::get_material_symbol('playlist_add', Ui::get_add_to_list_label()); ?>
                                    </a>
                                </span>
                            </td>
                            <td class="cel_artist"><?php echo $item->get_f_parent_link(); ?></td>
                            <td class="cel_album"><?php echo ($showAlbum) ? $item->get_f_album_link() : $item->get_f_album_disk_link(); ?></td>
                            <td class="cel_year"><?php echo $item->year; ?></td>
                        <?php if ($show_ratings) { ?>
                            <td class="cel_ratings">
                                    <div class="rating">
                <span class="cel_rating" id="rating_<?php echo $item->getId(); ?>_song">
                    <?php echo Rating::show($item->getId(), 'song'); ?>
                </span>
                                        <span class="cel_userflag" id="userflag_<?php echo $item->getId(); ?>_song">
                    <?php echo Userflag::show($item->getId(), 'song'); ?>
                </span>
                                    </div>
                            </td>
                        <?php }
                        ?>
                        <td class="cel_action">
                        <?php if (AmpConfig::get('download')) { ?>
                            <a class="nohtml" href="<?php echo AmpConfig::get_web_path('/client'); ?>/stream.php?action=download&song_id=<?php echo $item->getId(); ?>" rel="nofollow">
                                <?php echo Ui::get_material_symbol('download', T_('Download')); ?>
                            </a>
                            <?php
                        }

                        if (Access::check(AccessTypeEnum::INTERFACE, AccessLevelEnum::USER) && AmpConfig::get('share')) {
                            echo Share::display_ui('song', $item->getId(), false);
                        } else {
                            $link = "&nbsp;" . T_('Link'); ?>
                            <li>
                                <a href="<?php echo $item->get_link(); ?>" target=_blank>
                                    <?php echo Ui::get_material_symbol('open_in_new', $link);
                            echo $link; ?>
                                </a>
                            </li>
                        <?php }
                        ?>
                            </td>
                        </tr>
                        <?php
                        ++$count;
                    }
                }
                ?>
                </tbody>
                <tfoot>
                <tr class="th-bottom">
                    <th class="cel_play"></th>
                    <th class="cel_cover"></th>
                    <th class="cel_song"></th>
                    <th class="cel_add"></th>
                    <th class="cel_artist"></th>
                    <th class="cel_album"></th>
                    <th class="cel_year"></th>
                    <?php if ($show_ratings) { ?>
                        <th class="cel_ratings optional"></th>
                    <?php }
                    ?>
                    <th class="cel_action"></th>
                </tr>
                </tfoot>
                </table>
<?php } else {
    echo '<table class="tabledata striped-rows';
    if ($this->gridview) {
        echo " gridview";
    }

    echo '">';
    foreach ($userflags as $userflag) {
        $item = new Song($userflag);
        if ($item->isNew() === false) {
            echo '<tr id="song_' . $userflag . '" class="libitem_menu" data-object-type="song" data-object-id="' . $userflag . '">';
            if (!$this->gridview) {
                echo '<td class="grid_song"><span class="catalogfav-title">' . $item->get_f_link() . '</span><br> ';
                echo '<span class="catalogfav-actions">';
                if (AmpConfig::get('directplay')) {
                    echo Ajax::button(
                        '?page=stream&action=directplay&object_type=song&object_id=' . $userflag,
                        'play_circle',
                        T_('Play'),
                        'play_song_' . $userflag
                    );
                    if (Stream_Playlist::check_autoplay_next()) {
                        echo Ajax::button(
                            '?page=stream&action=directplay&object_type=song&object_id=' . $userflag . '&playnext=true',
                            'menu_open',
                            T_('Play next'),
                            'nextplay_song_' . $userflag
                        );
                    }

                    if (Stream_Playlist::check_autoplay_append()) {
                        echo Ajax::button(
                            '?page=stream&action=directplay&object_type=song&object_id=' . $userflag . '&append=true',
                            'low_priority',
                            T_('Play last'),
                            'addplay_song_' . $userflag
                        );
                    }
                }

                echo Ajax::button('?action=basket&type=song&id=' . $userflag, 'new_window', T_('Add to Temporary Playlist'), 'play_full_' . $userflag);
                echo '</span></td>';
            }

            echo '<td class="grid_cover">';
            $thumb = ($this->gridview)
                ? ['width' => 150, 'height' => 150]
                : ['width' => 100, 'height' => 100]; // default to 100x100
            $item->display_art($thumb, true);
            echo '</td>';

            if ($this->gridview) {
                echo '<td>' . $item->get_f_link() . '</td>';
            }

            echo '<td class="optional">';
            echo '<div class="catalogfav-description">' . scrub_out($item->get_description()) . '</div>';
            echo '</div>';
            echo '</td></tr>';
        }
    }

    echo '</table>';
}

            Ui::show_box_bottom();
            echo '</div>';
        }
    }

    /**
     * install
     * Inserts plugin preferences into Ampache
     */
    public function install(): bool
    {
        if (!Preference::insert('catalogfav_max_items', T_('Catalog favorites max items'), 5, AccessLevelEnum::USER->value, 'integer', 'plugins', $this->name)) {
            return false;
        }

        if (!Preference::insert('catalogfav_gridview', T_('Catalog favorites grid view display'), '0', AccessLevelEnum::USER->value, 'boolean', 'plugins', $this->name)) {
            return false;
        }

        if (!Preference::insert('catalogfav_order', T_('Plugin CSS order'), '5', AccessLevelEnum::USER->value, 'integer', 'plugins', $this->name)) {
            return false;
        }

        return Preference::insert('catalogfav_compact', T_('Catalog favorites media row display'), '1', AccessLevelEnum::USER->value, 'boolean', 'plugins', $this->name);
    }

    /**
     * load
     * This loads up the data we need into this object, this stuff comes from the preferences.
     */
    public function load(User $user): bool
    {
        $user->set_preferences();
        $data = $user->prefs;

        $this->maxitems = (int) ($data['catalogfav_max_items']);
        if ($this->maxitems === 0) {
            $this->maxitems = 5;
        }

        $this->gridview = ($data['catalogfav_gridview'] == '1');
        $this->compact  = ($data['catalogfav_compact'] == '1');
        $this->order    = (int) ($data['catalogfav_order'] ?? 0);

        return true;
    }

    /**
     * uninstall
     * Removes our preferences from the database returning it to its original form
     */
    public function uninstall(): bool
    {
        return (
            Preference::delete('catalogfav_max_items')
            && Preference::delete('catalogfav_gridview')
            && Preference::delete('catalogfav_order')
            && Preference::delete('catalogfav_compact')
        );
    }

    /**
     * upgrade
     * This is a recommended plugin function
     */
    public function upgrade(): bool
    {
        $from_version = Plugin::get_plugin_version($this->name);
        if ($from_version === 0) {
            return false;
        }

        if ($from_version < 3) {
            Preference::insert('catalogfav_gridview', T_('Catalog favorites grid view display'), '0', AccessLevelEnum::USER->value, 'boolean', 'plugins', $this->name);
            Preference::insert('catalogfav_order', T_('Plugin CSS order'), '0', AccessLevelEnum::USER->value, 'integer', 'plugins', $this->name);
        }

        if ($from_version < (int) $this->version) {
            Preference::insert('catalogfav_compact', T_('Catalog favorites media row display'), '0', AccessLevelEnum::USER->value, 'boolean', 'plugins', $this->name);
        }

        return true;
    }
}
