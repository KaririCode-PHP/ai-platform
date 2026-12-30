<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Contract;

use KaririCode\AI\Platform\Chat\StructuredValue;

/**
 * Trusted host-supplied, side-effect-free predicate over schema-valid data.
 * It is never supplied by or delegated to the model. No authority is granted.
 * @api
 */
interface SemanticRule
{
    public function accepts(#[\SensitiveParameter] StructuredValue $value): bool;
}
