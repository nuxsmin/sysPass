<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View;

use Latte\Engine;
use Latte\Runtime\Html;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\Bootstrap\UriContextInterface;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Domain\Core\UI\ThemeInterface;

/** Request-local selection and presenter inputs. Cloned tab views keep independent arrays. */
final class LatteView implements TemplateInterface
{
    /** @var array<string, string> Template name to area. */
    private array $templates = [];
    /** @var array<string, string> */
    private array $content = [];
    /** @var array<string, mixed> */
    private array $values = [];
    private bool $upgraded = false;
    private readonly string $baseUrl;

    public function __construct(
        private readonly ThemeInterface $theme,
        private readonly ThemeIconsInterface $icons,
        UriContextInterface $uriContext,
        private readonly ConfigDataInterface $configData,
        private readonly string $base,
        private readonly Engine $latte,
    ) {
        $this->baseUrl = ($configData->getApplicationUrl() ?: $uriContext->getWebUri()) . $uriContext->getSubUri();
    }

    public function setLayout(string $name): void
    {
        $this->addTemplate($name, '_layouts');
    }

    public function addPartial(string $name): void
    {
        $this->addTemplate($name, '_partials');
    }

    public function addTemplate(string $name, ?string $base = null): void
    {
        $this->templates[$name] = $base ?? $this->base;
    }

    public function addContentTemplate(string $name, ?string $base = null): void
    {
        $this->content[$name] = $base ?? $this->base;
    }

    public function remove(string $name): void
    {
        unset($this->templates[$name], $this->content[$name]);
    }

    public function reset(): void
    {
        $this->templates = $this->content = [];
    }

    public function upgrade(): void
    {
        if (!$this->upgraded && $this->templates) {
            $this->content = $this->templates;
            $this->templates = [];
        }

        $this->upgraded = true;
    }

    public function assign(string $name, mixed $value): void
    {
        $this->values[$name] = $value;
    }

    public function append(string $name, mixed $value): void
    {
        $this->values[$name][] = $value;
    }

    public function isView(): bool
    {
        return ($this->values['isView'] ?? false) === true;
    }

    public function render(): string
    {
        return (string)$this->renderMarkup();
    }

    public function renderMarkup(): Html
    {
        $renderer = new LatteRenderer(
            $this->latte,
            $this->theme,
            $this->icons,
            [
                'configData' => $this->configData,
                'baseUrl' => $this->baseUrl,
                'upgraded' => $this->upgraded,
            ] + $this->values,
            $this->content,
        );

        return $renderer->renderSelection($this->templates);
    }
}
