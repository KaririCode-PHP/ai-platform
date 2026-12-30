<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Conformance;

use KaririCode\AI\Platform\Tests\Support\SourceTree;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The specification KC-AI-010, tests/traceability.csv, the security policy, the guides and the code say the same. */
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

    /** Specification §22 and §24.5: a requirement without a test is not claimed. */
    #[Test]
    public function theSecurityPolicyClaimsOnlyWhatATestShows(): void
    {
        $policy = self::read('SECURITY.md');
        preg_match_all('/^\| \w.* \| (V\d[^|]*) \|$/m', $policy, $threats);
        preg_match_all('/^\| (V\d[^|]*) \| .* \| (.+) \|$/m', $policy, $claims);
        self::assertNotSame([], $claims[1]);
        self::assertEqualsCanonicalizing(self::requirements($threats[1]), self::requirements($claims[1]));

        $code = [];
        foreach (SourceTree::files('tests') as $file => $text) {
            $code[basename($file, '.php')] = $text;
        }
        foreach ($claims[2] as $proofs) {
            self::assertGreaterThan(0, preg_match_all('/`(\w+Test)::(\w+)`/', $proofs, $tests, \PREG_SET_ORDER), $proofs);
            foreach ($tests as [$name, $class, $method]) {
                self::assertStringContainsString("    public function {$method}(", $code[$class] ?? '', $name);
            }
        }
    }

    /**
     * @param list<string> $cells
     *
     * @return list<string> each requirement that they name, once
     */
    private static function requirements(array $cells): array
    {
        return array_values(array_unique(explode(', ', implode(', ', $cells))));
    }

    /** Too few rights would stop the library, and too many would let a stolen login do more than it has to. */
    #[Test]
    public function theGuideNamesTheRightsThatTheStatementsNeed(): void
    {
        $needed = [];
        foreach (SourceTree::sql() as $place => $statement) {
            self::assertSame(1, preg_match('/^\s*([A-Z]+)\s.*?(kc_ai_\w+)(?:\s+SET\s(.+)\sWHERE\s)?/s', (string) $statement, $parts), $place);
            preg_match_all('/(\w+) = /', $parts[3] ?? '', $changed);
            foreach ([] === $changed[1] ? [''] : $changed[1] as $column) {
                $needed[] = "{$parts[1]} {$parts[2]} {$column}";
            }
        }

        $granted = [];
        preg_match_all('/^GRANT ([A-Z, ]+?) (?:\((.+)\) )?ON (\w+) TO \w+;$/m', self::read('docs/how-to/run-the-budget.md'), $grants, \PREG_SET_ORDER);
        foreach ($grants as [, $rights, $columns, $table]) {
            foreach (explode(', ', $rights) as $right) {
                foreach (explode(', ', $columns) as $column) {
                    $granted[] = "{$right} {$table} {$column}";
                }
            }
        }

        self::assertEqualsCanonicalizing(array_values(array_unique($needed)), array_values(array_unique($granted)));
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
