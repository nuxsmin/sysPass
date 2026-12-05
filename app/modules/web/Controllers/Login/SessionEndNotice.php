<?php
/*
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 */

declare(strict_types=1);

namespace SP\Modules\Web\Controllers\Login;

use SP\Core\Context\SessionLifecycleHandler;
use Throwable;

use function SP\logger;

enum SessionEndNotice: string
{
    case SignedOut = 'signed-out';
    case Inactive = 'inactive';
    case Ended = 'ended';

    private const SESSION_KEY = 'webSessionEndNotice';

    public function store(): void
    {
        $_SESSION[self::SESSION_KEY] = $this->value;
    }

    public function storeAfterInvalidation(): void
    {
        try {
            SessionLifecycleHandler::startFresh();
            $this->store();
            if (SessionLifecycleHandler::commitChecked()) {
                return;
            }
        } catch (Throwable) {
            // Invalidation has already completed. Feedback is best effort.
        }

        logger('Unable to save session-end feedback', 'WARNING');
    }

    public static function read(): ?self
    {
        $notice = $_SESSION[self::SESSION_KEY] ?? null;

        return is_string($notice) ? self::tryFrom($notice) : null;
    }
}
