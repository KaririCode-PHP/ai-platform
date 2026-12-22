# KC-AI-004 — Development MCP

Status: proposed normative draft v0.3.0 | Owner: `devkit` | Priority: P0

## Scope and baseline
McpCommand, McpProtocol, ToolCatalog. This baseline is structural or documentary evidence, not runtime certification.

## Normative requirements
- **KC-AI-004-R01** MUST preserve stdio and dependency-free launcher.
- **KC-AI-004-R02** MUST enforce allowlist and argument schema.
- **KC-AI-004-R03** MUST bound execution and output.
- **KC-AI-004-R04** MUST report cancellation or unsupported capability.

## Threat model
Arbitrary command; malicious project; oversized output. Treat model output and retrieved content as untrusted.

## Acceptance
Protocol fixtures; command injection negative tests; timeout tests. Each requirement MUST have a traceable test or explicit independent review record.

## Admission
Apply Specification 4.9.0 and ARFA 1.3 at the claimed conformance level; verify current DevKit gates without weakening them. Test PHP 8.4 and 8.5. Record commit SHA, tool versions, test results, limitations and artifact digests. No release on missing mandatory evidence.

## Verification protocol

| Requirement | Test ID | Acceptance oracle |
|---|---|---|
| KC-AI-004-R01 | KC-AI-004-T01 | stdio handshake fixture; stdout contains protocol only |
| KC-AI-004-R02 | KC-AI-004-T02 | Unknown tool and shell metacharacters rejected without child execution |
| KC-AI-004-R03 | KC-AI-004-T03 | Deadline and byte limit terminate child and mark truncated |
| KC-AI-004-R04 | KC-AI-004-T04 | Cancellation yields explicit terminal status or unsupported capability |

All tests MUST run against a pinned candidate revision. Missing evidence is NOT_RUN and blocks admission. Test fixtures MUST be synthetic and contain no production secrets.
