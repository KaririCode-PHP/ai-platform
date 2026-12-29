<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Contract;

use KaririCode\AI\Platform\ValueObject\StructuredValue;

/**
 * Trusted host-supplied, side-effect-free predicate over schema-valid data.
 * It is never supplied by or delegated to the model. No authority is granted.
 *
 * Preconditions: the value already fits the schema of the request.
 *
 * Thread-safety: left to the implementation.
 *
 * Side effects: none: the predicate must not change anything.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Platform\Contract\SemanticRule;
 * use KaririCode\AI\Platform\ValueObject\StructuredValue;
 * use KaririCode\Serializer\ValueObject\JsonObject;
 *
 * $semantics = new class implements SemanticRule {
 *     public function accepts(StructuredValue $value): bool
 *     {
 *         return $value->fields['shipped'] <= $value->fields['ordered'];
 *     }
 * };
 *
 * $answer = StructuredValue::fromDecoded(new JsonObject(['ordered' => 3, 'shipped' => 5]));
 * assert(!$semantics->accepts($answer));   // well formed, and still wrong
 * ```
 *
 * References: KC-AI-010-R08; ADR-004.
 *
 * @api
 */
interface SemanticRule
{
    public function accepts(#[\SensitiveParameter] StructuredValue $value): bool;
}
