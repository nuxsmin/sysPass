<?php
// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

declare(strict_types=1);

namespace SP\Tests\Architecture;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

#[Group('unitary')]
final class LayerRulesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/syspass-layer-rules-' . uniqid('', true);
        mkdir($this->root . '/app/modules/web', 0777, true);
        mkdir($this->root . '/lib', 0777, true);
        mkdir($this->root . '/lib/SP/Domain', 0777, true);
        mkdir($this->root . '/lib/SP/Core/Definitions', 0777, true);
    }

    protected function tearDown(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($this->root);
    }

    #[Test]
    public function testOnlyListedFragmentControllersCanProduceRenderedMarkup(): void
    {
        $controllers = $this->root . '/app/modules/web/Controllers/Account';
        mkdir($controllers, 0777, true);
        $fragment = <<<'PHP'
<?php
use SP\Modules\Web\Mvc\View\{RenderedMarkup as Payload};
new Payload('example');
PHP;
        file_put_contents($controllers . '/ViewFragmentController.php', $fragment);
        file_put_contents($controllers . '/OtherFragmentController.php', $fragment);

        $views = $this->root . '/app/modules/web/Mvc/View';
        mkdir($views, 0777, true);
        file_put_contents($views . '/LatteRenderer.php', <<<'PHP'
<?php
new \SP\Modules\Web\Mvc\View\RenderedMarkup('example');
new \Latte\Runtime\Html('example');
new \Unrelated\RenderedMarkup();
function consume(\SP\Modules\Web\Mvc\View\RenderedMarkup $value): void {}
PHP);

        self::assertSame([
            'app/modules/web/Controllers/Account/OtherFragmentController.php:3'
                . ' => new SP\Modules\Web\Mvc\View\RenderedMarkup',
            'app/modules/web/Mvc/View/LatteRenderer.php:2 => new SP\Modules\Web\Mvc\View\RenderedMarkup',
        ], LayerRules::collect($this->root)[LayerRules::MARKUP_PRODUCERS]);
    }

    #[Test]
    public function testDomainCannotReferenceLatteMarkupEvenWithoutConstructingIt(): void
    {
        file_put_contents($this->root . '/lib/SP/Domain/Import.php', <<<'PHP'
<?php
use Latte\Runtime\{Html as Trusted};
PHP);
        file_put_contents($this->root . '/lib/SP/Domain/Type.php', <<<'PHP'
<?php
use Latte\Runtime as Renderer;
function format(Renderer\Html $value): \Latte\Runtime\Html { return $value; }
PHP);

        self::assertSame([
            'lib/SP/Domain/Import.php => Latte\Runtime\Html',
            'lib/SP/Domain/Type.php => Latte\Runtime\Html',
        ], LayerRules::collect($this->root)[LayerRules::DOMAIN_RENDERED_MARKUP]);
    }

    #[Test]
    public function testOnlyNamedProducersCanBypassEscaping(): void
    {
        file_put_contents($this->root . '/app/modules/web/View.php', <<<'PHP'
<?php
use Latte\Runtime\{Html as Trusted, HtmlStringable};
use SP\Domain\Common\Providers\Html as Email;
new Trusted('example');
new \Latte\Runtime\Html('example');
Email::anchorText('example');
\SP\Domain\Common\Providers\Html::anchorText('example');
class Other extends Trusted {}
class Custom implements HtmlStringable {}
PHP);
        file_put_contents($this->root . '/app/modules/web/View.inc', '<?php new \Latte\Runtime\Html("example");');

        self::assertSame([
            'app/modules/web/View.inc:1 => new Latte\Runtime\Html',
            'app/modules/web/View.php:4 => new Latte\Runtime\Html',
            'app/modules/web/View.php:5 => new Latte\Runtime\Html',
            'app/modules/web/View.php:6 => SP\Domain\Common\Providers\Html::anchorText()',
            'app/modules/web/View.php:7 => SP\Domain\Common\Providers\Html::anchorText()',
            'app/modules/web/View.php:8 => extends Latte\Runtime\Html',
            'app/modules/web/View.php:9 => implements Latte\Runtime\HtmlStringable',
        ], LayerRules::collect($this->root)[LayerRules::MARKUP_PRODUCERS]);
    }

    #[Test]
    public function testEmailExceptionAllowsOnlyTheDomainAnchorHelper(): void
    {
        $directory = '/lib/SP/Domain/Notification/Services';
        mkdir($this->root . $directory, 0777, true);
        file_put_contents($this->root . $directory . '/Mail.php', <<<'PHP'
<?php
use SP\Domain\Common\Providers\Html;
Html::anchorText('example');
new \Latte\Runtime\Html('example');
PHP);
        file_put_contents($this->root . '/index.php', <<<'PHP'
<?php
use Unrelated\Html;
new Html();
Html::anchorText('example');
// new \Latte\Runtime\Html('example');
function consume(\Latte\Runtime\Html $value): void {}
PHP);

        $violations = LayerRules::collect($this->root);
        self::assertSame([
            'lib/SP/Domain/Notification/Services/Mail.php:4 => new Latte\Runtime\Html',
        ], $violations[LayerRules::MARKUP_PRODUCERS]);
        self::assertSame([
            'lib/SP/Domain/Notification/Services/Mail.php => Latte\Runtime\Html',
        ], $violations[LayerRules::DOMAIN_RENDERED_MARKUP]);
    }

    #[Test]
    public function testStaticCallOnDomainServiceIsAViolation(): void
    {
        file_put_contents(
            $this->root . '/app/modules/web/Foo.php',
            <<<'PHP'
<?php
namespace SP\Modules\Web;

use SP\Domain\Tag\Services\Tag;
use SP\Domain\User\Services\UpdatedMasterPassException;

final class Foo
{
    public function run(): void
    {
        Tag::build();
        UpdatedMasterPassException::info('message');
    }
}
PHP
        );

        $violations = LayerRules::collect($this->root)[LayerRules::MODULES_CONCRETE_SERVICES];

        self::assertContains(
            'app/modules/web/Foo.php => SP\Domain\Tag\Services\Tag::build()',
            $violations
        );
        self::assertNotContains(
            'app/modules/web/Foo.php => SP\Domain\User\Services\UpdatedMasterPassException::info()',
            $violations
        );
    }

    #[Test]
    public function testInfrastructureImportOutsideTheCompositionRootIsAViolation(): void
    {
        file_put_contents(
            $this->root . '/lib/SP/Core/Foo.php',
            <<<'PHP'
<?php
namespace SP\Core;

use SP\Infrastructure\File\FileSystem;

final class Foo
{
}
PHP
        );

        $violations = LayerRules::collect($this->root)[LayerRules::CORE_INFRASTRUCTURE];

        self::assertContains(
            'lib/SP/Core/Foo.php => SP\Infrastructure\File\FileSystem',
            $violations
        );
    }

    #[Test]
    public function testInfrastructureImportInTheCompositionRootIsAllowed(): void
    {
        file_put_contents(
            $this->root . '/lib/SP/Core/Definitions/Foo.php',
            <<<'PHP'
<?php
namespace SP\Core\Definitions;

use SP\Infrastructure\File\FileSystem;

final class Foo
{
}
PHP
        );

        $violations = LayerRules::collect($this->root)[LayerRules::CORE_INFRASTRUCTURE];

        self::assertSame([], $violations);
    }

    #[Test]
    public function testModuleImportOutsideTheCompositionRootIsAViolation(): void
    {
        file_put_contents(
            $this->root . '/lib/SP/Core/Foo.php',
            <<<'PHP'
<?php
namespace SP\Core;

use SP\Modules\Web\Mvc\View\LatteRenderer;

final class Foo
{
}
PHP
        );

        $violations = LayerRules::collect($this->root)[LayerRules::LIB_MODULES];

        self::assertContains('lib/SP/Core/Foo.php => SP\Modules', $violations);
    }

    #[Test]
    public function testModuleImportInTheCompositionRootIsAllowed(): void
    {
        file_put_contents(
            $this->root . '/lib/SP/Core/Definitions/Foo.php',
            <<<'PHP'
<?php
namespace SP\Core\Definitions;

use SP\Modules\Web\Mvc\View\LatteRenderer;

final class Foo
{
}
PHP
        );

        $violations = LayerRules::collect($this->root)[LayerRules::LIB_MODULES];

        self::assertSame([], $violations);
    }

    #[Test]
    public function testStaticCallThroughImportAliasIsAViolation(): void
    {
        file_put_contents(
            $this->root . '/app/modules/web/Foo.php',
            <<<'PHP'
<?php
namespace SP\Modules\Web;

use SP\Domain\Tag\Services\Tag as TagService;

final class Foo
{
    public function run(): void
    {
        TagService::build();
    }
}
PHP
        );

        $violations = LayerRules::collect($this->root)[LayerRules::MODULES_CONCRETE_SERVICES];

        self::assertContains(
            'app/modules/web/Foo.php => SP\Domain\Tag\Services\Tag::build()',
            $violations
        );
    }

    #[Test]
    public function testDomainMarkupCallsIncludeHelpersAndFunctionAliases(): void
    {
        file_put_contents($this->root . '/lib/SP/Domain/Html.php', <<<'PHP'
<?php
namespace SP\Domain;

use function htmlspecialchars as escape;

echo \NL2BR(escape(strip_tags($text)));
echo htmlspecialchars($text);
echo htmlentities($text);
Html::anchorText($text);
$formatter->strip_tags($text);
PHP
        );
        file_put_contents($this->root . '/app/modules/web/View.php', '<?php echo nl2br($text);');

        self::assertContains('domain-markup-calls', LayerRules::RULES);
        self::assertSame([
            'lib/SP/Domain/Html.php => htmlentities() x1',
            'lib/SP/Domain/Html.php => htmlspecialchars() x2',
            'lib/SP/Domain/Html.php => nl2br() x1',
            'lib/SP/Domain/Html.php => strip_tags() x1',
        ], LayerRules::collect($this->root)['domain-markup-calls']);
    }

    #[Test]
    public function testTranslationMarkerInDomainIsAllowed(): void
    {
        file_put_contents(
            $this->root . '/lib/SP/Domain/Foo.php',
            <<<'PHP'
<?php
namespace SP\Domain;

use function SP\__u;

final class Foo
{
    public function run(): string
    {
        return __u('Untranslated key');
    }
}
PHP
        );

        $violations = LayerRules::collect($this->root)[LayerRules::DOMAIN_PRESENTATION_CALLS];

        self::assertSame([], $violations);
    }

    #[Test]
    public function testTranslationCallInDomainIsAViolation(): void
    {
        file_put_contents(
            $this->root . '/lib/SP/Domain/Foo.php',
            <<<'PHP'
<?php
namespace SP\Domain;

use function SP\__;

final class Foo
{
    public function run(): string
    {
        return __('Translated text');
    }
}
PHP
        );

        $violations = LayerRules::collect($this->root)[LayerRules::DOMAIN_PRESENTATION_CALLS];

        self::assertContains('lib/SP/Domain/Foo.php => __() x1', $violations);
    }
}
