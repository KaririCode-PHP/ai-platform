<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Conformance;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The specification, tests/traceability.csv and the tests that it names say the same (KC-AI-010). */
final class TraceabilityTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../';

    #[Test]
    public function everyRequirementHasAnAcceptanceCriterion(): void
    {
        preg_match_all('/^- \*\*(KC-AI-010-R\d{2})\*\* /m', self::specification(), $matches);

        self::assertNotSame([], $matches[1]);
        self::assertSame($matches[1], array_values(array_unique(array_column(self::criteria(), 0))));
    }

    #[Test]
    public function theTableRepeatsTheAcceptanceCriteriaOfTheSpecification(): void
    {
        $table = array_map(static fn(array $row): array => \array_slice($row, 0, 3), self::table());

        self::assertSame(self::criteria(), $table);
    }

    #[Test]
    public function everyCriterionHasAProofThatExists(): void
    {
        foreach (self::table() as [$requirement, $test, , $evidence]) {
            self::assertNotSame('', $evidence, "{$requirement}: {$test}");
            foreach (explode(' ', $evidence) as $proof) {
                $parts = explode('::', $proof);
                self::assertFileExists(self::ROOT . $parts[0], $requirement);
                if (isset($parts[1])) {
                    self::assertStringContainsString("function {$parts[1]}(", self::read($parts[0]), "{$requirement}: {$proof}");
                }
            }
        }
    }

    /** @return list<array{string,string,string}> requirement, test ID and what the test shows */
    private static function criteria(): array
    {
        preg_match_all('/^\| (KC-AI-010-R\d{2}) \| (KC-AI-010-T\d{2}) \| (.+) \|$/m', self::specification(), $matches, PREG_SET_ORDER);

        return array_map(static fn(array $row): array => [$row[1], $row[2], $row[3]], $matches);
    }

    /** @return list<array{string,string,string,string}> requirement, test ID, what the test shows, proofs */
    private static function table(): array
    {
        $rows = [];
        foreach (\array_slice(explode("\n", trim(self::read('tests/traceability.csv'))), 1) as $line) {
            $row = str_getcsv($line, escape: '');
            self::assertCount(4, $row, $line);
            $rows[] = [(string) $row[0], (string) $row[1], (string) $row[2], (string) $row[3]];
        }

        return $rows;
    }

    private static function specification(): string
    {
        return self::read('docs/spec/KC-AI-010.md');
    }

    private static function read(string $file): string
    {
        return (string) file_get_contents(self::ROOT . $file);
    }
}
