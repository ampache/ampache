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

namespace Ampache\Module\Authorization\Rights;

use Ampache\Gui\Edit\Renderer\LabelEditFormRenderer;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Application\Label\AddLabelAction;
use Ampache\Module\Application\Label\ConfirmDeleteAction;
use Ampache\Module\Application\Label\DeleteAction;
use Ampache\Module\Application\Label\ShowAction;
use Ampache\Module\Application\Label\ShowAddLabelAction;
use Ampache\Module\Label\Deletion\LabelDeleterInterface;
use Ampache\Module\Util\DeletionUrlResolverInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\LabelRepositoryInterface;
use Ampache\Repository\Model\Label;
use Ampache\Repository\Model\User;
use Closure;
use LogicException;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The label rows of the rights matrix against the guards that decide them
 */
class LabelRightsTest extends AbstractRightsProbeTestCase
{
    #[Override]
    protected static function category(): RightCategoryEnum
    {
        return RightCategoryEnum::LABEL;
    }

    #[Override]
    protected static function interfaceUnprobed(): array
    {
        return [
            LabelEditFormRenderer::class . '::mayEditMbid' => 'reads the label of the form, which only renderForm() hands it',
        ];
    }

    #[Override]
    protected static function unprobed(): array
    {
        return [];
    }

    #[Override]
    protected function interfaceProbes(): array
    {
        return [
            ShowAction::class . '::isEditable' => $this->editButtonOnThePage(...),
        ];
    }

    #[Override]
    protected function probes(): array
    {
        return [
            'label.create@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->reachesTheFormToken(
                    fn(RequestParserInterface $requestParser): ?ResponseInterface => new AddLabelAction($this->createStub(UiInterface::class), $this->config, $requestParser)
                        ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
                ),
                fn(): bool => $this->reachesTheAddForm(
                    fn(RequestParserInterface $requestParser): ?ResponseInterface => new ShowAddLabelAction($this->config, $requestParser, $this->createStub(UiInterface::class))
                        ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
                ),
                // the page of a label asked for without an id or a name is the form to add one
                fn(): bool => $this->reachesTheAddForm(
                    fn(RequestParserInterface $requestParser): ?ResponseInterface => $this->build(ShowAction::class, ['requestParser' => $requestParser])
                        ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
                ),
            ),
            'label.edit@web' => $this->editOnTheWeb(...),
            'label.delete@web' => fn(): bool => $this->agreeing(
                $this->deleteOnTheWeb(...),
                $this->confirmDeleteOnTheWeb(...),
            ),
        ];
    }

    /**
     * Whether the page asking to confirm the deletion of a label offered the confirmation
     */
    private function confirmDeleteOnTheWeb(): bool
    {
        $asked = false;
        $ui    = $this->createStub(UiInterface::class);
        $ui->method('showConfirmationWithReturn')->willReturnCallback(static function () use (&$asked): void {
            $asked = true;
        });

        return $this->isLetThrough(
            fn(): ?ResponseInterface => $this->build(DeleteAction::class, ['ui' => $ui])
                ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
        ) && $asked;
    }

    private function deleteOnTheWeb(): bool
    {
        $label = $this->createStub(Label::class);
        $label->method('get_user_owner')->willReturn($this->ownerId());

        $repository = $this->createStub(LabelRepositoryInterface::class);
        $repository->method('findById')->willReturn($label);

        $requestParser = $this->validForm();

        $deleted = false;
        $deleter = $this->createStub(LabelDeleterInterface::class);
        $deleter->method('delete')->willReturnCallback(static function () use (&$deleted): void {
            $deleted = true;
        });

        return $this->isLetThrough(
            fn(): ?ResponseInterface => new ConfirmDeleteAction(
                $this->config,
                $this->createStub(UiInterface::class),
                $requestParser,
                $deleter,
                $repository,
                $this->createStub(DeletionUrlResolverInterface::class)
            )->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
        ) && $deleted;
    }

    /**
     * Whether the page of a label created by the item owner of the role offers to edit it
     */
    private function editButtonOnThePage(): bool
    {
        $label       = $this->createStub(Label::class);
        $label->user = $this->ownerId();

        $userId = 0;
        if ($this->viewer instanceof User) {
            $userId = self::VIEWER;
        }

        return $this->viewAnswers(ShowAction::class . '::isEditable', [], [$userId, $label]);
    }

    /**
     * The label stands for one the item owner of the role created; an allowed account gets the edit saved
     */
    private function editOnTheWeb(): bool
    {
        $label = $this->createStub(Label::class);
        $label->method('get_user_owner')->willReturn($this->ownerId());

        return $this->saveTheEditDialog('label_row', $label);
    }

    /**
     * Whether the action got as far as reading the fields of the form to add a label, where it is stopped
     *
     * @param Closure(RequestParserInterface): mixed $run runs the action with the request parser given
     */
    private function reachesTheAddForm(Closure $run): bool
    {
        $reached       = false;
        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('getFromRequest')->willReturnCallback(static function () use (&$reached): string {
            $reached = true;

            throw new LogicException('stopped at the form');
        });

        // the page tells an account it turns away that there is no label, rather than refusing it
        ob_start();
        try {
            $run($requestParser);
        } catch (AccessDeniedException|LogicException) {
            return $reached;
        } finally {
            ob_end_clean();
        }

        return $reached;
    }
}
