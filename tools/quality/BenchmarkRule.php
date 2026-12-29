<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Quality;

use KaririCode\AI\Platform\Contract\SemanticRule;
use KaririCode\AI\Platform\ValueObject\StructuredValue;

final readonly class BenchmarkRule implements SemanticRule
{
    #[\Override]
    public function accepts(#[\SensitiveParameter] StructuredValue $value): bool
    {
        $classification = $value->fields['classification'] ?? null;

        return $classification instanceof StructuredValue
            && \in_array($classification->fields['category'] ?? null, ['fiction', 'nonfiction'], true);
    }
}
