<?php
/**
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 *
 * This file is part of sysPass.
 *
 * sysPass is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * sysPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with sysPass.  If not, see <http://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace SP\Domain\Notification;

use SP\Domain\Core\Exceptions\SPException;
use Throwable;

/**
 * Class MailerException
 */
final class MailerException extends SPException
{
    public const SUBMISSION_FAILED = 71601;
    public const AUDIT_FAILED = 71602;

    private ?string $diagnosticDetail = null;

    public static function submissionFailed(?int $transportCode = null): self
    {
        return self::deliveryFailure(
            self::SUBMISSION_FAILED,
            $transportCode === null ? 'Transport returned failure' : sprintf('transport code %d', $transportCode)
        );
    }

    public static function auditFailed(Throwable $failure): self
    {
        return self::deliveryFailure(
            self::AUDIT_FAILED,
            sprintf('Mail audit receiver failed (%s, code %s)', $failure::class, $failure->getCode())
        );
    }

    public function getDiagnosticDetail(): ?string
    {
        return $this->diagnosticDetail;
    }

    private static function deliveryFailure(int $code, string $diagnosticDetail): self
    {
        // The inherited hint is serialized by Web actions. Keep diagnostics separate.
        $failure = self::error('Error while sending the email', code: $code);
        $failure->diagnosticDetail = $diagnosticDetail;

        return $failure;
    }
}
