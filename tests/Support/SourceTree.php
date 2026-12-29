<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Support;

use KaririCode\Database\Contract\Connection;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/** The files and the types of this repository, for the conformance tests. */
final readonly class SourceTree
{
    private const string ROOT = __DIR__ . '/../../';
    private const string NAMESPACE = 'KaririCode\AI\Platform\\';

    private function __construct() {}

    public static function read(string $file): string
    {
        return (string) file_get_contents(self::ROOT . $file);
    }

    /** @return array<string, string> the code of every PHP file below a folder, by its path in that folder */
    public static function files(string $folder): array
    {
        $root = (string) realpath(self::ROOT . $folder);
        $files = [];
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

        foreach ($entries as $file) {
            \assert($file instanceof \SplFileInfo);
            if ('php' === $file->getExtension()) {
                $files[substr($file->getPathname(), \strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }

    /** @return array<string, \ReflectionClass<object>> every type of src/, by its name after the namespace of the package */
    public static function types(): array
    {
        $types = [];

        foreach (array_keys(self::files('src')) as $file) {
            $name = strtr(substr($file, 0, -4), '/', '\\');
            $class = self::NAMESPACE . $name;
            \assert(class_exists($class) || interface_exists($class));
            $types[$name] = new \ReflectionClass($class);
        }

        return $types;
    }

    /**
     * Finds the calls of the methods of a connection that take SQL.
     *
     * @return array<string, ?string> the text of each statement in src/ by the place of its call, or null if it is put
     * together there
     */
    public static function sql(): array
    {
        $takesSql = array_filter(
            (new \ReflectionClass(Connection::class))->getMethods(),
            static fn(\ReflectionMethod $method): bool => 'sql' === ($method->getParameters()[0] ?? null)?->getName(),
        );
        $names = array_map(static fn(\ReflectionMethod $method): string => $method->getName(), $takesSql);
        $texts = [];

        foreach (self::files('src') as $file => $code) {
            foreach ((new NodeFinder())->findInstanceOf((new ParserFactory())->createForHostVersion()->parse($code) ?? [], Node\Expr\MethodCall::class) as $call) {
                if ($call->name instanceof Node\Identifier && \in_array($call->name->toString(), $names, true)) {
                    $sql = $call->args[0] ?? null;
                    $texts["{$file}:{$call->getStartLine()}"] = $sql instanceof Node\Arg && $sql->value instanceof Node\Scalar\String_ ? $sql->value->value : null;
                }
            }
        }

        return $texts;
    }

    /**
     * @param \ReflectionClass<covariant object> $type
     *
     * @return array<string, \ReflectionMethod> the methods that a type declares itself, by their names
     */
    public static function methods(\ReflectionClass $type): array
    {
        $methods = [];

        foreach ($type->getMethods() as $method) {
            // PHP itself declares cases() and from() of an enum.
            if ($method->getDeclaringClass()->getName() === $type->getName() && $method->isUserDefined()) {
                $methods[$method->getName()] = $method;
            }
        }

        return $methods;
    }
}
