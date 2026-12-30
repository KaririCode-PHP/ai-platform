# P3 interleaved tool proposal assembly

Status: internal development evidence; not provider integration or admission.
KC-AI-010-R04/R11 and the accounting and streaming invariants require
cumulative bounds and forbid partial tool execution. The internal
`ToolProposalStream` composes the existing `StreamBudget` and
`ToolArgumentBuffer`; it adds neither a transport nor a JSON parser.

A trusted adapter maps correlated provider events to bounded nonnegative
proposal slots, supplies the entire normalized byte count and observes every
event exactly once, including the terminal event. A fragment cannot report
fewer bytes than its actual length. The host owns all limits and clock inputs.
Individual buffers have their own byte ceilings; all events share a single
byte, event and monotonic deadline budget. Any invalid event closes the
stream and discards all buffers. Incomplete or refused completion returns no
arguments; completed output produces an all-or-nothing collection of
strictly parsed objects. No tool callback or execution capability exists.

The slot is an internal bounded adapter index, not a provider ID or tool
identity. The adapter must verify correlation, uniqueness and provider
completion semantics before supplying terminal metadata. The returned
objects remain untrusted; schema, authorization, argument binding and actual
execution are separate admission gates. This slice does not independently
enforce wire byte size, parsed memory, transport cancellation, token usage
or concurrent streams.

Tests: `tests/Unit/Streaming/ToolProposalStreamTest.php` exercises aggregate
and individual limits, interleaving, terminal accounting, malformed sibling
proposals, invalid time across slots and absorbing cancellation.
Full end-to-end KC-AI-010-T04/T11 remains NOT_RUN.
