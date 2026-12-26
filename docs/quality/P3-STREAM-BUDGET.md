# P3 cumulative stream budget development slice

Status: internal development, not a transport or an admission.
KC-AI-010-R04/R11 and the accounting and streaming invariants require the
adapter to bound the entire stream, rather than reset a limit on each
fragment or proposal. The host declares positive byte and event ceilings
and a deadline on its trusted monotonic clock. The tracker consumes an event
even if its byte count is zero and uses remaining capacity, not additions
which can overflow. An invalid observation, cancellation or completion
closes the tracker permanently. The exact bound is accepted, but a new
observation beyond the bound fails.

The adapter must observe every normalized event and supply its complete
byte count; provider-controlled text cannot set the host limits or clock.
The terminal event must be observed as an event before the caller finishes.
This does not bound the size of an already received network frame, parsing
memory, provider token consumption, a blocked read or concurrent streams.
It does not authorize the release or execution of tool proposals. Separate
transport, adapter correlation, tool assembly, token accounting and actual
network cancellation remain required.

Tests: `tests/Unit/Streaming/StreamBudgetTest.php`. Full KC-AI-010-T04/T11
acceptance remains NOT_RUN. No new public API, dependency, transport or
exception allocation is introduced.
