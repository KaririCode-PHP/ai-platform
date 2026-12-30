# P1 bounded chat pipeline

Status: local development, not admitted. The accepted [ADR-004](../adr/ADR-004-p1-bounded-chat.md)
and [KC-AI-010](../spec/KC-AI-010.md) R01, R02, R03, R05 and R08 define the slice.
The declared R01 still includes embedding, which is deliberately outside P1.
The [entry gate](P1-ENTRY-GATE.md) lists the signed dependency revisions and
separate owner-controlled admission requirements.

## Architecture and trust

`Contract/ChatModel` accepts an immutable `ChatRequest` and returns a typed
`ChatResult`. The locally configured `ChatProvider` advertises an immutable
`CapabilitySet`; P1 rejects every feature except structured responses before
calling `complete`. A schema whose required nesting exceeds the configured
response depth is rejected before dispatch. Capability discovery is a trusted local operation, never a
network request. The host configures `ResponsePolicy` independently of the
provider envelope. Neither the provider's JSON body nor a model chooses the
semantic rule, requested feature, accepted revision or response limits.

The ordered boundary in `Chat/BoundedChatModel` is:

1. Require exact provider and revision identity, and enforce the byte/depth
   budget before exposing any terminal outcome. The host must explicitly give
   positive bounds; P1 caps buffered bytes at 1 MiB and JSON container depth at
   512, the Serializer default. These are development response-policy ceilings,
   not Spec performance thresholds. `json_validate` checks depth without
   constructing a tree. Only a depth error is classified here; malformed JSON
   fails at gate three if the outcome is completed. For a refusal, malformed
   text is discarded, not parsed as a structured result.
2. Refused or incomplete outcomes return no result value even when the body
   looks valid. Terminal metadata comes from the trusted adapter, not the body.
3. `StructuredResponseDecoder` reuses the signed Serializer's strict reader
   and closed schema. Native integer syntax, duplicate decoded names, unknown
   fields, array/object distinctions and required members are enforced.
4. `StructuredValue` copies the checked tree into readonly nested values of
   strings and integers, removing aliases. A trusted, side-effect-free host
   `SemanticRule` must accept the value before success can be constructed.
   The synthetic book classification admits only fiction or nonfiction; it is
   never an authorization or tool decision.

Unsupported features, refusal and incompleteness are Results. Transport or
provider faults use Runtime-family AIP_5702; schema faults use AIP_5700;
semantic faults use AIP_5703. Invalid host policy or schema is Configuration
family AIP_5704 or AIP_5701. The fault text is fixed and no raw dependency
exception is chained. Sensitive arguments are marked at the boundary. These
controls do not defend against malicious host code or a compromised provider
adapter; the composition root and its policy are trusted.

The buffered response limit is applied after the local provider returns. It
must not be represented as a network download, memory allocation, cancellation,
deadline or streaming bound. P1 performs no live transport, retries, billing,
side effects or credential operations. Host-supplied semantic code must be pure;
this package cannot enforce the purity of arbitrary PHP code.

## Differential oracle

The pinned Python Draft 2020-12 validator uses exact decimal parsing, rejects
duplicate decoded names and invalid Unicode scalars, and applies the explicit
native-integer and category restrictions. The deterministic generator adds 643
unique cases (129 success, 440 schema rejection, 74 semantic rejection) to the
34 hand-written controls. Both the schema decoder and the full PHP pipeline
exercise all 677 bodies. Cases cover all integers from 0 to 100, boundary
violations, decimal/exponent lexemes including exponents outside the decimal parser range, escaped names, Unicode code-point lengths,
malformed strings, and unknown authority-shaped fields. Regenerate/check with
`python tools/generate-p1-corpus.py --check` in the pinned oracle environment.
This is evidence for the admitted subset, not general JSON Schema equivalence.

## Instruction workload

Specification §13.4 applies to this request-path component. The mixed
`bounded-chat` lane observes 100 successful classifications, 100 refusals and
100 invalid responses per pass. It checks the result, status, validated values
and fixed rejection code, with no external calls. DevKit recorded a proposed
absolute baseline on PHP 8.4.29 in OPcache and JIT modes with the normative
1% tolerance. The baseline needs review, and counts on another PHP build
are not comparable by this absolute baseline. No claim of speed or provider
latency is made.

## Local acceptance traceability

| Criterion | Artifact / oracle | Scope |
| --- | --- | --- |
| P1-C01 | ChatModel and ChatProvider ports | Local synthetic tests; separate consumer exercised on working-tree dependency |
| P1-C02 | BoundedChatModelTest unsupported and discovery fault | Provider complete called zero times |
| P1-C03 | request capture, nested aliases and invalid values | Immutable request/result isolation |
| P1-C04 / C06 | same raw vectors as independent Python draft/lexical oracle | Actual strict parser and schema |
| P1-C05 | transport, bounds, terminal, schema and semantic assertions | First failure prevents valid result |
| P1-C07 | fixture oracle plus PHP actual pipeline | 677 unique raw vectors across schema and complete pipeline |
| P1-C08 | model-proposed authority, fixed fault messages and no chained errors | Local tests; no claim of independent security admission |
| P1-C09 | DevKit exact candidate gates and admission | Pending |

Local unit tests do not close R01 (which includes embedding), nor any deferred
budget, streaming, transport, operational security or measured performance
requirement. The named Examples lab now exercises a real deterministic provider and semantic
predicate on the local working tree, separately from the books HTTP/MCP lab.
It must be locked to an admitted upstream revision before publication.
No ARFA or ASVS level is declared and no release is authorized.
