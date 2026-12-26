# P3 terminal usage development slice

Status: internal development; no provider, receipt, telemetry or durable
settlement admission.

KC-AI-010-R12, KC-AI-009-R04/R05 and NEG-07 distinguish authoritative final
token counts, missing counts and actual monetary settlement. A final
provider-specific report is correlated and identified by the trusted local
adapter, not by model text. This slice accepts exact nonnegative PHP
integers (including real zero and the maximum integer). Missing either
count still produces two null authoritative accounting counts (NEG-07).
Individually reported values are retained separately as internal observations,
not additional usage to sum, not wire accounting fields and not a billing
receipt. Malformed non-null counts are refused, even when the other count
is absent. A reported output overrun is preserved even when input usage is
missing, not clipped or discarded. Output ceiling comparison is three-valued:
a missing observed output or ceiling stays unknown. A known comparison
does not make partial accounting authoritative.

Token counts are not billing receipts. The existing P2 ledger retains an
unknown charge until verified evidence authorizes settlement. The
composition test demonstrates that a held reservation remains against
the same account ceiling even if token counts are zero or partially observed; it
does not yet prove this wiring on a live request path.

| Requirement | Development evidence | Remaining integration evidence |
| --- | --- | --- |
| KC-AI-010-R12/T12 | Missing/malformed and partial final count, valid zero, maximum count and output overrun | Real provider terminal correlation and duplicate final blocks |
| KC-AI-009-R05/T05 | No conversion of an absent count to zero | Interrupted network stream and observability integration |
| KC-AI-010-R09/T09 | Existing ledger composition with held unknown | Actual durable settlement, receipt authorization and recovery |

Tests: `tests/Unit/Streaming/TerminalUsageTest.php`. Full acceptance
oracles remain NOT_RUN. No public contract, exception allocation,
transport, pricing engine or telemetry backend is introduced.
