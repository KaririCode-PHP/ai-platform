<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Conformance;

use KaririCode\AI\Platform\Tests\Support\SourceTree;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Where a class belongs, and which other package it may know: Specification §31, ADR-002 and ADR-008. */
final class StructureTest extends TestCase
{
    /** Of the folders that the Specification names, the ones that this package needs. */
    private const array FOLDERS = ['Contract', 'Core', 'Enum', 'Event', 'Exception', 'Integration', 'ValueObject'];

    /** What every class may use besides PHP. */
    private const array REQUIRED = ['KaririCode\AI\Platform\\', 'KaririCode\Exception\\', 'KaririCode\Serializer\\'];

    /** An optional package is known in one folder only. */
    private const array OPTIONAL = [
        'Integration/Database/' => 'KaririCode\Database\\',
        'Integration/ServiceClient/' => 'KaririCode\ServiceClient\\',
    ];

    #[Test]
    public function everyFolderHasARoleOfTheSpecification(): void
    {
        $folders = array_map(static fn(string $file): string => explode('/', $file)[0], array_keys(SourceTree::files('src')));

        self::assertSame(self::FOLDERS, array_values(array_unique($folders)));
    }

    #[Test]
    public function onlyItsAdapterKnowsAnOptionalPackage(): void
    {
        $foreign = [];

        foreach (SourceTree::files('src') as $file => $code) {
            $allowed = [...self::REQUIRED, ...array_filter(self::OPTIONAL, static fn(string $folder): bool => str_starts_with($file, $folder), \ARRAY_FILTER_USE_KEY)];
            foreach (self::names($code) as $name) {
                if (str_contains($name, '\\') && !array_any($allowed, static fn(string $package): bool => str_starts_with($name, $package))) {
                    $foreign[] = "{$file}: {$name}";
                }
            }
        }

        self::assertSame([], $foreign);
    }

    #[Test]
    public function nothingElseKnowsAnAdapter(): void
    {
        $known = [];

        foreach (SourceTree::files('src') as $file => $code) {
            $adapters = array_filter(self::names($code), static fn(string $name): bool => str_starts_with($name, 'KaririCode\AI\Platform\Integration\\'));
            if (!str_starts_with($file, 'Integration/') && [] !== $adapters) {
                $known[$file] = $adapters;
            }
        }

        self::assertSame([], $known);
    }

    /** The answers are checked without a database and without an HTTP client. */
    #[Test]
    public function anApplicationInstallsAnAdapterOnlyWhenItWantsOne(): void
    {
        /** @var array{require: array<string, string>, suggest: array<string, string>} $manifest */
        $manifest = json_decode(SourceTree::read('composer.json'), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame(['php', 'ext-mbstring', 'kariricode/exception', 'kariricode/serializer'], array_keys($manifest['require']));
        self::assertSame(['ext-openssl', 'ext-sodium', 'kariricode/database', 'kariricode/service-client'], array_keys($manifest['suggest']));
    }

    /** @return list<string> every class, function and constant that a file names, in full */
    private static function names(string $code): array
    {
        $statements = (new ParserFactory())->createForHostVersion()->parse($code) ?? [];
        $names = (new NodeFinder())->findInstanceOf((new NodeTraverser(new NameResolver()))->traverse($statements), Name\FullyQualified::class);

        return array_values(array_unique(array_map(static fn(Name $name): string => $name->toString(), $names)));
    }
}
