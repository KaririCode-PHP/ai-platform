<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Contract;

use KaririCode\AI\Platform\ValueObject\StructuredValue;

/**
 * Your own check of what an answer means, after its form is right.
 *
 * A schema cannot know that nobody ships more than was ordered, or that the number
 * in the answer is the one of the invoice that you asked about. Your application
 * writes the rule, and no part of it comes from a model.
 *
 * A yes makes the answer usable. It allows nothing: whether somebody may do what
 * an answer proposes is a question for your authorization.
 *
 * Preconditions: the value already fits the schema of the request.
 *
 * Thread-safety: left to the implementation.
 *
 * Side effects: none. The rule looks at the answer and changes nothing.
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
 * @experimental
 */
interface SemanticRule
{
    public function accepts(#[\SensitiveParameter] StructuredValue $value): bool;
}
