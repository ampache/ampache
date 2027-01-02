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

namespace Ampache\Gui\Upload;

use Ampache\Config\AmpConfig;
use Ampache\Gui\View\AbstractView;
use Ampache\Module\Application\Upload\StagedAction;
use Ampache\Module\System\Core;
use Ampache\Module\Util\Ui;
use Ampache\Repository\Model\License;
use JsonException;
use Override;

/**
 * The upload pages: the classic one with its FilePond drop target, the new one where files wait unpublished.
 */
final class UploadView extends AbstractView
{
    public function __construct(
        private readonly string $webPath,
        private readonly string $ajaxFilesystemUrl,
        private readonly int $uploadMax,
        private readonly bool $staged = false,
        /** @var list<License> */
        private readonly array $licenses = [],
    ) {}

    public function getAlbumId(): int
    {
        return (int) Core::get_request('album');
    }

    public function getAllowedTypes(): string
    {
        return str_replace('|', ', ', (string) AmpConfig::get('catalog_file_pattern'));
    }

    public function getArtistId(): int
    {
        return (int) Core::get_request('artist');
    }

    /**
     * @throws JsonException
     */
    public function getDeleteConfirmJs(): string
    {
        return $this->toJs(T_('Do you want to proceed with this action?'));
    }

    /**
     * FilePond's labels as a json literal, so a translation carrying a quote cannot break the script.
     *
     * @throws JsonException
     */
    public function getFilePondLabels(): string
    {
        return $this->toJs([
            'labelIdle' => T_('Drag & Drop your files or <span class="filepond--label-action"> Browse </span>'),
            'labelInvalidField' => T_('Field contains invalid files'),
            'labelFileWaitingForSize' => T_('Waiting for size'),
            'labelFileSizeNotAvailable' => T_('Size not available'),
            'labelFileLoading' => T_('Loading'),
            'labelFileLoadError' => T_('Error during load'),
            'labelFileProcessing' => T_('Uploading'),
            'labelFileProcessingComplete' => T_('Upload complete'),
            'labelFileProcessingAborted' => T_('Upload canceled'),
            'labelFileProcessingError' => T_('Error during upload'),
            'labelFileProcessingRevertError' => T_('Error during revert'),
            'labelFileRemoveError' => T_('Error during remove'),
            'labelTapToCancel' => T_('tap to cancel'),
            'labelTapToRetry' => T_('tap to retry'),
            'labelTapToUndo' => T_('tap to undo'),
            'labelButtonRemoveItem' => T_('Remove'),
            'labelButtonAbortItemLoad' => T_('Abort'),
            'labelButtonRetryItemLoad' => T_('Retry'),
            'labelButtonAbortItemProcessing' => T_('Cancel'),
            'labelButtonUndoItemProcessing' => T_('Undo'),
            'labelButtonRetryItemProcessing' => T_('Retry'),
            'labelButtonProcessItem' => T_('Upload'),
            'labelMaxFileSizeExceeded' => T_('File is too large'),
            'labelMaxFileSize' => T_('Maximum file size is {filesize}'),
            'labelMaxTotalFileSizeExceeded' => T_('Maximum total size exceeded'),
            'labelMaxTotalFileSize' => T_('Maximum total file size is {filesize}'),
            'labelFileTypeNotAllowed' => T_('File of invalid type'),
            'fileValidateTypeLabelExpectedTypes' => T_('Expects {allButLastType} or {lastType}'),
            'imageValidateSizeLabelFormatError' => T_('Image type not supported'),
            'imageValidateSizeLabelImageSizeTooSmall' => T_('Image is too small'),
            'imageValidateSizeLabelImageSizeTooBig' => T_('Image is too big'),
            'imageValidateSizeLabelExpectedMinSize' => T_('Minimum size is {minWidth} × {minHeight}'),
            'imageValidateSizeLabelExpectedMaxSize' => T_('Maximum size is {maxWidth} × {maxHeight}'),
            'imageValidateSizeLabelImageResolutionTooLow' => T_('Resolution is too low'),
            'imageValidateSizeLabelImageResolutionTooHigh' => T_('Resolution is too high'),
            'imageValidateSizeLabelExpectedMinResolution' => T_('Minimum resolution is {minResolution}'),
            'imageValidateSizeLabelExpectedMaxResolution' => T_('Maximum resolution is {maxResolution}'),
        ]);
    }

    public function getFormattedUploadMax(): string
    {
        return Ui::format_bytes($this->uploadMax);
    }

    /**
     * The licenses offered to uploaders, in the admin's order, as a json literal for the page script.
     *
     * @throws JsonException
     */
    public function getLicensesJs(): string
    {
        return $this->toJs(array_map(
            static fn(License $license): array => ['id' => (string) $license->getId(), 'name' => $license->getName(), 'description' => $license->getDescription(), 'link' => $license->getExternalLink()],
            $this->licenses
        ));
    }

    /**
     * @throws JsonException
     */
    public function getLicensingJs(): string
    {
        return $this->toJs($this->showLicensing());
    }

    /**
     * @throws JsonException
     */
    public function getNewFolderLabelJs(): string
    {
        return $this->toJs(T_('New folder'));
    }

    /**
     * The artist and album search of the header box, answering in json, for the fields to offer names.
     *
     * @throws JsonException
     */
    public function getSearchUrlJs(): string
    {
        return $this->toJs($this->webPath . '/server/ajax.server.php?page=search&action=search&xoutput=json');
    }

    /**
     * The icons the new upload page draws, as a json literal of svg markup.
     *
     * @throws JsonException
     */
    public function getStagedIconsJs(): string
    {
        return $this->toJs([
            'grip' => Ui::get_material_symbol('drag_indicator', T_('Drag to reorder or move to another album')),
            'image' => Ui::get_material_symbol('image', T_('Cover')),
            'upload' => Ui::get_material_symbol('upload', T_('Change the cover')),
            'trash' => Ui::get_material_symbol('delete', T_('Delete')),
            'reset' => Ui::get_material_symbol('undo', T_('Back to what the tags say')),
            'warning' => Ui::get_material_symbol('warning'),
        ]);
    }

    /**
     * The words of the new upload page, as a json literal for the script that draws it.
     *
     * @throws JsonException
     */
    public function getStagedLabelsJs(): string
    {
        return $this->toJs([
            'album' => T_('Album'),
            'album_artist' => T_('Album Artist'),
            'artist' => T_('Artist'),
            'title' => T_('Title'),
            'track' => T_('Track'),
            'year' => T_('Year'),
            'genre' => T_('Genre'),
            'album_artist_of_album' => T_('Same as the album'),
            'file' => T_('File'),
            'license' => T_('Music License'),
            'no_license' => T_('No license'),
            'view_license' => T_('View License'),
            'license_filter' => T_('Type to search the licenses'),
            'drag' => T_('Drag to reorder or move to another album'),
            'existing' => T_('existing'),
            'open_page' => T_('Open its page in a new tab'),
            'license_why' => T_('The license tells listeners what they may do with this music: share it, remix it, use it commercially. Pick one to publish this album.'),
            'license_optional' => T_('A license is optional: it tells listeners what they may do with this music, such as sharing or remixing it.'),
            'will_create' => T_('Will be created when published'),
            'new' => T_('new'),
            'no_album' => T_('No album in the tags'),
            'no_artist' => T_('No artist in the tags'),
            'publish_album' => T_('Publish this album'),
            'publish_all' => T_('Publish everything'),
            'need_license' => T_('Choose a license before publishing'),
            'cover' => T_('Cover'),
            'cover_drop' => T_('Click or drop an image'),
            'cover_change' => T_('Change the cover'),
            'cover_reset' => T_('Back to the cover in the files, or none'),
            'cover_remove' => T_('No cover for this album'),
            'cover_small' => T_('A small cover: a larger image would look sharper'),
            'cover_not_kept' => T_('Outside the image sizes this server keeps: the album would be published without it'),
            'new_album' => T_('Drag a track here to put it in a new album'),
            'new_album_option' => T_('A new album'),
            'quality' => T_('Format'),
            'tracks_size' => T_('%d tracks, %s'),
            'track_size' => T_('1 track, %s'),
            'receiving' => T_('Receiving'),
            'refused' => T_('Refused'),
            'published' => T_('Published'),
            'selected' => T_('%d selected'),
            'multiple' => T_('multiple values'),
            'move_to' => T_('Move to album'),
            'apply' => T_('Apply'),
            'close' => T_('Close'),
            'read_tags' => T_('Read from the tags'),
            'remove' => T_('Delete'),
            'remove_album' => T_('Delete this album'),
            'remove_file' => T_('Delete this file'),
            'remove_file_confirm' => T_('Delete this file? It was never published.'),
            'reset' => T_('Back to what the tags say'),
            'reset_confirm' => T_('Undo every change made to this album and its tracks? The license and the cover are kept.'),
            'discard' => T_('Delete everything waiting'),
            'discard_confirm' => T_('Delete every file waiting to be published? They were never published and cannot be recovered.'),
            'remove_album_confirm' => T_('Delete the %d files of this album? They were never published.'),
            'remove_confirm' => T_('Delete the selected files? They were never published.'),
            'nothing' => T_('Nothing waiting: drop your files above.'),
            'server_error' => T_('The server did not answer as expected, reload the page: nothing waiting is lost'),
            'not_received' => T_('not received, reload the page and send it again'),
        ]);
    }

    public function getStagedUrl(): string
    {
        return $this->webPath . '/upload.php?action=' . StagedAction::REQUEST_KEY;
    }

    /**
     * @throws JsonException
     */
    public function getStagedUrlJs(): string
    {
        return $this->toJs($this->getStagedUrl());
    }

    /**
     * The filesystem ajax endpoint, as a json literal for the script that builds urls from it.
     *
     * @throws JsonException
     */
    public function getTreeSourceJs(): string
    {
        return $this->toJs($this->ajaxFilesystemUrl);
    }

    /**
     * The shared folder tree, for a page template to require.
     */
    public function getTreeTemplate(): string
    {
        return $this->findTemplate('upload/tree.phtml');
    }

    /**
     * @throws JsonException
     */
    public function getUploadUrlJs(): string
    {
        return $this->toJs($this->webPath . '/upload.php');
    }

    public function getWebPath(): string
    {
        return $this->webPath;
    }

    /**
     * @throws JsonException
     */
    public function getWebPathJs(): string
    {
        return $this->toJs($this->webPath);
    }

    public function hasUploadMax(): bool
    {
        return $this->uploadMax > 0;
    }

    public function showLicensing(): bool
    {
        return (bool) AmpConfig::get('licensing');
    }

    #[Override]
    protected function templateFile(): string
    {
        $template = 'upload/upload.phtml';
        if ($this->staged) {
            $template = 'upload/staged.phtml';
        }

        return $this->findTemplate($template);
    }

    /**
     * @throws JsonException
     */
    private function toJs(mixed $value): string
    {
        return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
    }
}
