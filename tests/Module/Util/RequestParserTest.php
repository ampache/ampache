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
 */

namespace Ampache\Module\Util;

use Ampache\Module\System\LegacyLogger;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[RunTestsInSeparateProcesses]
class RequestParserTest extends TestCase
{
    private LoggerInterface $logger;
    private RequestParser $subject;

    // `x[]=` sends a list where a single value is expected
    public function testAFieldSentAsAListReadsAsEmpty(): void
    {
        $_POST['snafu']    = ['a'];
        $_REQUEST['snafu'] = ['a'];

        self::assertSame('', $this->subject->getFromPost('snafu'));
        self::assertSame('', $this->subject->getFromRequest('snafu'));
    }

    /**
     * A token that survives its own use can be replayed, which is the whole point of having one.
     */
    public function testAFormTokenWorksExactlyOnce(): void
    {
        $formName = 'some-form';
        $sid      = 'some-sid';

        $_POST['form_validation'] = $sid;
        $_SESSION['forms'][$sid]  = ['name' => $formName, 'expire' => time() + 3600];

        self::assertTrue($this->subject->verifyForm($formName));
        self::assertFalse($this->subject->verifyForm($formName), 'the second submit must be refused');
        self::assertArrayNotHasKey($sid, $_SESSION['forms']);
    }

    public function testAPeekedQueryTokenIsRefusedForTheWrongFormOrWhenExpiredOrMissing(): void
    {
        $sid = 'some-sid';

        $_GET['form_validation'] = $sid;
        $_SESSION['forms'][$sid] = ['name' => 'grant', 'expire' => time() + 3600];
        self::assertFalse($this->subject->peekFormFromQuery('catalog_worker'), 'a token for another form is no use');

        $_SESSION['forms'][$sid] = ['name' => 'catalog_worker', 'expire' => time() - 1];
        self::assertFalse($this->subject->peekFormFromQuery('catalog_worker'));

        unset($_GET['form_validation']);
        self::assertFalse($this->subject->peekFormFromQuery('catalog_worker'));
    }

    /**
     * A stream the browser reconnects resends the same url, so its token has to outlive being checked.
     */
    public function testAPeekedQueryTokenStaysValid(): void
    {
        $formName = 'catalog_worker';
        $sid      = 'some-sid';

        $_GET['form_validation'] = $sid;
        $_SESSION['forms'][$sid] = ['name' => $formName, 'expire' => time() + 3600];

        self::assertTrue($this->subject->peekFormFromQuery($formName));
        self::assertTrue($this->subject->peekFormFromQuery($formName), 'a reconnect must still pass');
        self::assertArrayHasKey($sid, $_SESSION['forms']);
    }

    /**
     * A third-party authorization brings the visitor back with a GET, so the token has to be readable
     * there -- and consumed just the same.
     */
    public function testATokenCarriedInTheQueryStringIsAcceptedAndConsumed(): void
    {
        $formName = 'grant';
        $sid      = 'some-sid';

        $_GET['form_validation'] = $sid;
        $_SESSION['forms'][$sid] = ['name' => $formName, 'expire' => time() + 3600];

        self::assertTrue($this->subject->verifyFormFromQuery($formName));
        self::assertFalse($this->subject->verifyFormFromQuery($formName));
    }

    public function testATokenPostedIsNotAcceptedFromTheQueryString(): void
    {
        $formName = 'grant';
        $sid      = 'some-sid';

        $_POST['form_validation'] = $sid;
        $_SESSION['forms'][$sid]  = ['name' => $formName, 'expire' => time() + 3600];

        self::assertFalse($this->subject->verifyFormFromQuery($formName), 'each carrier is read on its own');
    }

    public function testGetFromPostReturnsEmptyStringIfNotContained(): void
    {
        self::assertSame(
            '',
            $this->subject->getFromPost('snafu')
        );
    }

    public function testGetFromRequestReturnsEmptyStringIfNotContained(): void
    {
        self::assertSame(
            '',
            $this->subject->getFromRequest('snafu')
        );
    }

    public function testVerifyFormReturnsFalseIfExpired(): void
    {
        $formName = 'some-form';
        $sid      = 'some-sid';

        $_POST['form_validation'] = $sid;
        $_SESSION['forms'][$sid]  = ['name' => $formName, 'expire' => time() - 1];

        $this->logger->expects(static::once())
            ->method('debug')
            ->with(
                sprintf('Verified SID %s for form %s', $sid, $formName),
                [LegacyLogger::CONTEXT_TYPE => $this->subject::class]
            );
        $this->logger->expects(static::once())
            ->method('error')
            ->with(
                sprintf('Form %s is expired, rejecting request', $formName),
                [LegacyLogger::CONTEXT_TYPE => $this->subject::class]
            );

        self::assertFalse(
            $this->subject->verifyForm($formName)
        );
    }

    public function testVerifyFormReturnsFalseIfFormNameDoesNotMatchSessionData(): void
    {
        $formName = 'some-form';
        $sid      = 'some-sid';

        $_POST['form_validation'] = $sid;
        $_SESSION['forms'][$sid]  = ['name' => 'lerl'];

        $this->logger->expects(static::once())
            ->method('error')
            ->with(
                sprintf('form %s failed consistency check, rejecting request', $formName),
                [LegacyLogger::CONTEXT_TYPE => $this->subject::class]
            );

        self::assertFalse(
            $this->subject->verifyForm($formName)
        );
    }

    public function testVerifyFormReturnsFalseIfSidNotKnown(): void
    {
        $formName = 'some-form';

        $this->logger->expects(static::once())
            ->method('error')
            ->with(
                sprintf('Form %s not found in session, rejecting request', $formName),
                [LegacyLogger::CONTEXT_TYPE => $this->subject::class]
            );

        self::assertFalse(
            $this->subject->verifyForm($formName)
        );
    }

    public function testVerifyFormReturnsTrueIfRequestIsOk(): void
    {
        $formName = 'some-form';
        $sid      = 'some-sid';

        $_POST['form_validation'] = $sid;
        $_SESSION['forms'][$sid]  = ['name' => $formName, 'expire' => time() + 1000];

        $this->logger->expects(static::once())
            ->method('debug')
            ->with(
                sprintf('Verified SID %s for form %s', $sid, $formName),
                [LegacyLogger::CONTEXT_TYPE => $this->subject::class]
            );

        self::assertTrue(
            $this->subject->verifyForm($formName)
        );
    }

    protected function setUp(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->subject = new RequestParser(
            $this->logger
        );
    }

    protected function tearDown(): void
    {
        unset($_POST['snafu'], $_REQUEST['snafu']);
    }
}
