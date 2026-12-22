# Research decisions and acceptance boundaries

Status: normative draft supplement; runtime admission remains NOT_RUN.

## Accounting and provider variability

A reservation is a conservative exposure bound, not a bill. Include all supported billable dimensions (input, output, cached tokens, reasoning, media and tool charges) using a pinned tariff; reject hard-budget execution when no defensible upper bound exists. Unknown usage retains the hold. Authoritative token counts and billed cost are independent. Never silently clamp an overrun. Use integer micro-units and checked arithmetic.

Provider adapters MUST distinguish transport acceptance, terminal completion, strict parsing and semantic validation. Buffer only bounded tool arguments, not necessarily user-visible text. No partial tool proposal may cross the execution gate. Cancellation after dispatch does not establish absence of cost.

## Acceptance

Exercise missing final usage, partial counts, real reported zero, tariff changes, overflow, concurrent reservation, duplicate settlement and provider overrun. Require zero unauthorized tool dispatches and zero ledger invariant violations in deterministic fault tests. Measure time-to-first-token and peak buffer memory separately. No universal latency target is asserted before a baseline exists.

## Sources

- [OpenAI API reference](https://platform.openai.com/docs/api-reference/chat)
- [Anthropic streaming documentation](https://docs.anthropic.com/en/api/messages-streaming)
- [Stripe idempotent requests](https://docs.stripe.com/api/idempotent_requests)

Provider-specific behavior must be verified against pinned adapter versions before admission.
