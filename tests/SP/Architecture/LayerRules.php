<?php
// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

declare(strict_types=1);

namespace SP\Tests\Architecture;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Collects layer dependency violations for the architecture test.
 *
 * @see docs/adr/0001-target-architecture-and-dependency-rules.md
 */
final class LayerRules
{
    public const DOMAIN_ONLY = 'domain-only';
    public const INFRASTRUCTURE_ONLY = 'infrastructure-only';
    public const MODULES_INFRASTRUCTURE = 'modules-infrastructure';
    public const MODULES_CONCRETE_SERVICES = 'modules-concrete-services';
    public const LIB_MODULES = 'lib-modules';
    public const DOMAIN_APPLICATION = 'domain-application';
    public const DOMAIN_PRESENTATION_CALLS = 'domain-presentation-calls';
    public const DOMAIN_MARKUP_CALLS = 'domain-markup-calls';
    public const DOMAIN_RENDERED_MARKUP = 'domain-rendered-markup';
    public const MARKUP_PRODUCERS = 'markup-producers';
    public const CORE_INFRASTRUCTURE = 'core-infrastructure';

    public const RULES = [
        self::DOMAIN_ONLY,
        self::INFRASTRUCTURE_ONLY,
        self::MODULES_INFRASTRUCTURE,
        self::MODULES_CONCRETE_SERVICES,
        self::LIB_MODULES,
        self::DOMAIN_APPLICATION,
        self::DOMAIN_PRESENTATION_CALLS,
        self::DOMAIN_MARKUP_CALLS,
        self::DOMAIN_RENDERED_MARKUP,
        self::MARKUP_PRODUCERS,
        self::CORE_INFRASTRUCTURE,
    ];

    private const COMPOSITION_ROOT = 'lib/SP/Core/Definitions/';

    private const LATTE_HTML = \Latte\Runtime\Html::class;
    private const LATTE_STRINGABLE = \Latte\Runtime\HtmlStringable::class;
    private const EMAIL_HTML = \SP\Domain\Common\Providers\Html::class;

    private const MARKUP_CONSTRUCTORS = [
        self::LATTE_HTML => [
            'app/modules/web/Mvc/View/LatteRenderer.php',
        ],
        \SP\Modules\Web\Mvc\View\RenderedMarkup::class => [
            'app/modules/web/Controllers/Account/CopyFragmentController.php',
            'app/modules/web/Controllers/Account/CreateFragmentController.php',
            'app/modules/web/Controllers/Account/DeleteFragmentController.php',
            'app/modules/web/Controllers/Account/EditFragmentController.php',
            'app/modules/web/Controllers/Account/EditPassFragmentController.php',
            'app/modules/web/Controllers/Account/IndexFragmentController.php',
            'app/modules/web/Controllers/Account/RequestAccessFragmentController.php',
            'app/modules/web/Controllers/Account/ViewFragmentController.php',
            'app/modules/web/Controllers/Account/ViewHistoryFragmentController.php',
            'app/modules/web/Controllers/UserSettingsManager/IndexFragmentController.php',
        ],
    ];
    private const EMAIL_ANCHOR_PRODUCERS = [
        'lib/SP/Domain/Notification/Services/Mail.php',
        'lib/SP/Domain/User/Services/UserPassRecover.php',
    ];

    private const DOMAIN_FUNCTIONS = [
        self::DOMAIN_PRESENTATION_CALLS => ['__', 'processException'],
        self::DOMAIN_MARKUP_CALLS => [
            'htmlspecialchars', 'htmlentities', 'nl2br', 'strip_tags',
            'highlight_string', 'highlight_file', 'show_source',
        ],
    ];

    private const OUTER_LAYER_PREFIXES = [
        'SP\\Core\\',
        'SP\\Modules\\',
        'SP\\Util\\',
    ];

    private const OUTER_DOMAIN_PREFIXES = [
        'SP\\Infrastructure\\',
        ...self::OUTER_LAYER_PREFIXES,
    ];

    /**
     * @var array<string, array<string, list<string>>>
     */
    private static array $cache = [];

    /**
     * @return array<string, list<string>>
     */
    public static function collect(string $root): array
    {
        $root = realpath($root) ?: $root;

        if (isset(self::$cache[$root])) {
            return self::$cache[$root];
        }

        $violations = array_fill_keys(self::RULES, []);
        $parser = (new ParserFactory())->createForNewestSupportedVersion();

        foreach (self::phpFiles($root) as $relativePath => $absolutePath) {
            $layer = self::layerFor($relativePath);

            $code = file_get_contents($absolutePath);

            if ($code === false) {
                continue;
            }

            if ($layer === 'lib'
                && !str_starts_with($relativePath, self::COMPOSITION_ROOT)
                && str_contains($code, 'SP\\Modules')
            ) {
                $violations[self::LIB_MODULES][] = sprintf('%s => SP\\Modules', $relativePath);
            }

            $statements = $parser->parse($code);

            if ($statements === null) {
                continue;
            }

            $imports = self::imports($statements);
            if ($layer !== null) {
                foreach ($imports as $import) {
                    self::checkImport($layer, $relativePath, $import, $violations);
                }
            }

            if ($layer === 'module') {
                $staticCalls = self::staticCalls($statements, self::importAliases($statements));
                self::checkStaticCalls($relativePath, $staticCalls, $violations);
            }

            // Resolve aliases after checking imports and static calls.
            $statements = (new NodeTraverser(new NameResolver()))->traverse($statements);
            self::checkMarkupProducers($relativePath, $statements, $violations);
            if ($layer === 'domain') {
                // NameResolver leaves unused imports untouched, including grouped imports.
                $references = $imports;
                foreach ((new NodeFinder())->findInstanceOf($statements, Name\FullyQualified::class) as $name) {
                    $references[] = $name->toString();
                }
                $references = array_map('strtolower', $references);
                foreach ([self::LATTE_HTML, self::LATTE_STRINGABLE] as $type) {
                    if (in_array(strtolower($type), $references, true)) {
                        $violations[self::DOMAIN_RENDERED_MARKUP][] = "$relativePath => $type";
                    }
                }

                $counts = array_count_values(self::functionCalls($statements));
                foreach (self::DOMAIN_FUNCTIONS as $rule => $functions) {
                    foreach ($functions as $function) {
                        $count = $counts[strtolower($function)] ?? 0;
                        if ($count > 0) {
                            $violations[$rule][] = sprintf('%s => %s() x%d', $relativePath, $function, $count);
                        }
                    }
                }
            }
        }

        foreach ($violations as $rule => $ruleViolations) {
            $violations[$rule] = array_values(array_unique($ruleViolations));
            sort($violations[$rule]);
        }

        return self::$cache[$root] = $violations;
    }

    /**
     * @param Node[] $statements
     * @param array<string, list<string>> $violations
     */
    private static function checkMarkupProducers(
        string $path,
        array $statements,
        array &$violations
    ): void {
        $nodes = (new NodeFinder())->find(
            $statements,
            static fn(Node $node): bool => $node instanceof New_
                || $node instanceof StaticCall || $node instanceof ClassLike
        );
        foreach ($nodes as $node) {
            $location = "$path:{$node->getStartLine()} => ";
            if ($node instanceof New_ && $node->class instanceof Name) {
                foreach (self::MARKUP_CONSTRUCTORS as $type => $producers) {
                    if (strcasecmp($node->class->toString(), $type) === 0 && !in_array($path, $producers, true)) {
                        $violations[self::MARKUP_PRODUCERS][] = $location . 'new ' . $type;
                    }
                }
            }
            if ($node instanceof StaticCall && $node->class instanceof Name && $node->name instanceof Identifier
                && strcasecmp($node->class->toString(), self::EMAIL_HTML) === 0
                && strcasecmp($node->name->toString(), 'anchorText') === 0
                && !in_array($path, self::EMAIL_ANCHOR_PRODUCERS, true)
            ) {
                $violations[self::MARKUP_PRODUCERS][] = $location . self::EMAIL_HTML . '::anchorText()';
            }
            // A subclass or a second marker implementation would bypass the constructor check.
            if ($node instanceof Class_ && $node->extends !== null
                && strcasecmp($node->extends->toString(), self::LATTE_HTML) === 0
            ) {
                $violations[self::MARKUP_PRODUCERS][] = $location . 'extends ' . self::LATTE_HTML;
            }
            if ($node instanceof ClassLike) {
                foreach ($node->implements ?? $node->extends ?? [] as $interface) {
                    if (strcasecmp($interface->toString(), self::LATTE_STRINGABLE) === 0) {
                        $violations[self::MARKUP_PRODUCERS][] = $location . 'implements ' . self::LATTE_STRINGABLE;
                    }
                }
            }
        }
    }

    /**
     * @param Node\Stmt[] $statements
     * @return list<string>
     */
    private static function imports(array $statements): array
    {
        $imports = [];
        $finder = new NodeFinder();

        foreach ($finder->findInstanceOf($statements, Use_::class) as $statement) {
            foreach ($statement->uses as $use) {
                $imports[] = $use->name->toString();
            }
        }

        foreach ($finder->findInstanceOf($statements, GroupUse::class) as $statement) {
            foreach ($statement->uses as $use) {
                $imports[] = $statement->prefix->toString() . '\\' . $use->name->toString();
            }
        }

        return $imports;
    }

    /**
     * @param Node\Stmt[] $statements
     * @return array<string, string> Lowercase alias => fully qualified name
     */
    private static function importAliases(array $statements): array
    {
        $aliases = [];
        $finder = new NodeFinder();

        foreach ($finder->findInstanceOf($statements, Use_::class) as $statement) {
            foreach ($statement->uses as $use) {
                $name = $use->name->toString();
                $alias = $use->alias?->toString() ?? self::lastSegment($name);
                $aliases[strtolower($alias)] = $name;
            }
        }

        foreach ($finder->findInstanceOf($statements, GroupUse::class) as $statement) {
            foreach ($statement->uses as $use) {
                $name = $statement->prefix->toString() . '\\' . $use->name->toString();
                $alias = $use->alias?->toString() ?? self::lastSegment($use->name->toString());
                $aliases[strtolower($alias)] = $name;
            }
        }

        return $aliases;
    }

    private static function lastSegment(string $name): string
    {
        $parts = explode('\\', $name);

        return (string)end($parts);
    }

    /**
     * Resolve static calls to a class name.
     *
     * @param Node\Stmt[] $statements
     * @param array<string, string> $aliases
     * @return list<string>
     */
    private static function staticCalls(array $statements, array $aliases): array
    {
        $calls = [];

        foreach ((new NodeFinder())->findInstanceOf($statements, StaticCall::class) as $call) {
            if (!$call->class instanceof Name) {
                continue;
            }

            $name = $call->class->toString();

            if (in_array(strtolower($name), ['self', 'static', 'parent'], true)) {
                continue;
            }

            $resolved = self::resolveName($name, $aliases, $call->class->isFullyQualified());
            $method = $call->name instanceof Identifier ? $call->name->toString() : '?';

            $calls[] = sprintf('%s::%s()', $resolved, $method);
        }

        return $calls;
    }

    /**
     * @param array<string, string> $aliases
     */
    private static function resolveName(string $name, array $aliases, bool $fullyQualified): string
    {
        if ($fullyQualified) {
            return ltrim($name, '\\');
        }

        $parts = explode('\\', $name);
        $alias = strtolower($parts[0]);

        if (isset($aliases[$alias])) {
            $parts[0] = $aliases[$alias];

            return implode('\\', $parts);
        }

        return $name;
    }

    /**
     * @param list<string> $staticCalls
     * @param array<string, list<string>> $violations
     */
    private static function checkStaticCalls(
        string $relativePath,
        array $staticCalls,
        array &$violations
    ): void {
        foreach ($staticCalls as $call) {
            $class = strstr($call, '::', true);

            if ($class === false
                || !str_starts_with($class, 'SP\\Domain\\')
                || !str_contains($class, '\\Services\\')
                || str_ends_with($class, 'Exception')
            ) {
                continue;
            }

            $violations[self::MODULES_CONCRETE_SERVICES][] = sprintf('%s => %s', $relativePath, $call);
        }
    }

    /**
     * @param Node[] $statements
     * @return list<string>
     */
    private static function functionCalls(array $statements): array
    {
        $calls = [];

        foreach ((new NodeFinder())->findInstanceOf($statements, FuncCall::class) as $call) {
            if ($call->name instanceof Name) {
                $calls[] = strtolower($call->name->getLast());
            }
        }

        return $calls;
    }

    /**
     * @param array<string, list<string>> $violations
     */
    private static function checkImport(
        string $layer,
        string $relativePath,
        string $import,
        array &$violations
    ): void {
        if ($layer === 'lib'
            && str_starts_with($relativePath, 'lib/SP/Core/')
            && !str_starts_with($relativePath, self::COMPOSITION_ROOT)
            && str_starts_with($import, 'SP\\Infrastructure\\')
        ) {
            $violations[self::CORE_INFRASTRUCTURE][] = sprintf('%s => %s', $relativePath, $import);
        }

        if ($layer === 'domain') {
            if ($import === 'SP\\Core\\Application') {
                $violations[self::DOMAIN_APPLICATION][] = sprintf('%s => %s', $relativePath, $import);
            }

            foreach (self::OUTER_DOMAIN_PREFIXES as $prefix) {
                if (str_starts_with($import, $prefix)) {
                    $violations[self::DOMAIN_ONLY][] = sprintf('%s => %s', $relativePath, $import);
                    break;
                }
            }
        }

        if ($layer === 'infrastructure') {
            foreach (self::OUTER_LAYER_PREFIXES as $prefix) {
                if (str_starts_with($import, $prefix)) {
                    $violations[self::INFRASTRUCTURE_ONLY][] = sprintf('%s => %s', $relativePath, $import);
                    break;
                }
            }
        }

        if ($layer === 'module') {
            // Module bootstrap files are composition roots: they wire the module's
            // adapters and ports and are allowed to reference infrastructure.
            if (!str_ends_with($relativePath, '/module.php')
                && str_starts_with($import, 'SP\\Infrastructure\\')
            ) {
                $violations[self::MODULES_INFRASTRUCTURE][] = sprintf('%s => %s', $relativePath, $import);
            }

            if (str_starts_with($import, 'SP\\Domain\\')
                && str_contains($import, '\\Services\\')
                && !str_ends_with($import, 'Exception')
            ) {
                $violations[self::MODULES_CONCRETE_SERVICES][] = sprintf('%s => %s', $relativePath, $import);
            }
        }
    }

    private static function layerFor(string $relativePath): ?string
    {
        if (str_starts_with($relativePath, 'app/modules/')) {
            return 'module';
        }

        if (!str_starts_with($relativePath, 'lib/')) {
            return null;
        }

        if (str_starts_with($relativePath, 'lib/SP/Domain/')) {
            return 'domain';
        }

        if (str_starts_with($relativePath, 'lib/SP/Infrastructure/')) {
            return 'infrastructure';
        }

        return 'lib';
    }

    /**
     * @return array<string, string> Relative path => absolute path
     */
    private static function phpFiles(string $root): array
    {
        $files = [];

        foreach (['index.php', 'api.php', 'cli.php'] as $entry) {
            if (is_file("$root/$entry")) {
                $files[$entry] = "$root/$entry";
            }
        }

        foreach (['lib', 'app/modules'] as $directory) {
            $path = $root . '/' . $directory;

            if (!is_dir($path)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS)
            );

            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if (!in_array($file->getExtension(), ['php', 'inc'], true)) {
                    continue;
                }

                $relative = str_replace($root . '/', '', $file->getPathname());
                $files[$relative] = $file->getPathname();
            }
        }

        ksort($files);

        return $files;
    }
}
