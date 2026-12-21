<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View;

use Latte\Runtime\Html;
use SP\Modules\Web\Html\DataGrid\DataGridTab;
use SP\Modules\Web\Mvc\View\Components\DataTab;

/** D20: only buffered output from legacy view files may enter the shell. Remove in #2111. */
final readonly class LegacyMarkupBridge
{
    /** @param \Closure(string, ?DataGridTab, int): void $include */
    public function __construct(
        private OutputHandlerInterface $output,
        private \Closure $include,
    ) {
    }

    public function renderTab(DataTab $tab): Html
    {
        return new Html($tab->render());
    }

    public function render(string $file, ?DataGridTab $data = null, int $index = 0): Html
    {
        if (!str_ends_with($file, '.inc')) {
            throw new \LogicException('Only legacy templates may enter the bridge.');
        }

        return new Html($this->output->bufferedContent(function () use ($file, $data, $index): void {
            ($this->include)($file, $data, $index);
        }));
    }
}
