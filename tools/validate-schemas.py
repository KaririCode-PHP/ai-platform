#!/usr/bin/env python3
"""Validate the AI Platform draft wire contracts, never runtime conformance."""
from __future__ import annotations

from copy import deepcopy
from importlib.metadata import version
import json
from decimal import Decimal, InvalidOperation
from math import isfinite
from pathlib import Path

from jsonschema import Draft202012Validator, FormatChecker
from jsonschema.exceptions import ValidationError

ROOT = Path(__file__).resolve().parent.parent
NAMES = ("budget", "usage", "engineering-evidence")


def unique_object(pairs: list[tuple[str, object]]) -> dict[str, object]:
    result: dict[str, object] = {}
    for key, value in pairs:
        if key in result:
            raise ValueError(f"Duplicate JSON key: {key}")
        result[key] = value
    return result


def reject_constant(value: str) -> None:
    raise ValueError(f"Invalid JSON constant: {value}")


def finite_number(value: str) -> int | Decimal:
    # Preserve exact numeric values until schema validation; do not let binary
    # rounding move a fraction onto a valid integer or conceal a range violation.
    try:
        number = Decimal(value)
    except InvalidOperation as error:
        raise ValueError("JSON number outside supported decimal representation") from error
    if not isfinite(float(number)):
        raise ValueError("JSON number outside supported finite representation")
    # Draft 2020-12 accepts mathematically integral decimal/exponent values.
    return int(number) if number == number.to_integral_value() else number


def require_utf8_strings(payload: object) -> None:
    # JSON decoders may preserve isolated UTF-16 surrogate escapes.
    # Such strings cannot participate in canonical UTF-8 JSON.
    pending = [payload]
    while pending:
        item = pending.pop()
        if isinstance(item, str):
            try:
                item.encode("utf-8")
            except UnicodeEncodeError as error:
                raise ValueError("Invalid Unicode scalar in JSON string") from error
        elif isinstance(item, dict):
            pending.extend(item.keys())
            pending.extend(item.values())
        elif isinstance(item, list):
            pending.extend(item)


def strict_json(text: str) -> object:
    payload = json.loads(
        text, object_pairs_hook=unique_object, parse_constant=reject_constant,
        parse_float=finite_number
    )
    require_utf8_strings(payload)
    return payload


def load(relative: str) -> object:
    return strict_json((ROOT / relative).read_text(encoding="utf-8"))


def main() -> None:
    checker = FormatChecker()
    if "date-time" not in checker.checkers:
        raise RuntimeError("RFC 3339 date-time validator missing; install tools/requirements.txt")
    validators = {}
    examples = {}
    for name in NAMES:
        schema = load(f"schemas/{name}.json")
        Draft202012Validator.check_schema(schema)
        validators[name] = Draft202012Validator(
            schema, format_checker=checker
        )
        examples[name] = load(f"tests/fixtures/{name}.example.json")
        validators[name].validate(examples[name])

    cases = load("tests/schema-cases.json")
    seen: set[tuple[str, str]] = set()
    for case in cases:
        name = case["schema"]
        identifier = (name, case["id"])
        if identifier in seen:
            raise ValueError(f"Duplicate test identifier: {identifier}")
        seen.add(identifier)
        payload = deepcopy(examples[name])
        payload.update(case.get("patch", {}))
        for key in case.get("remove", []):
            del payload[key]
        try:
            validators[name].validate(payload)
        except ValidationError:
            if case["valid"]:
                raise
        else:
            if not case["valid"]:
                raise AssertionError(f"Invalid fixture accepted: {identifier}")
        print(f"PASS {name}/{case['id']}")

    # Insert the exact source token before parsing; a float literal would
    # already round these counterexamples to a valid integer.
    numeric_cases = (
        ("budget", "reservation_ceiling_micros", "15.0000000000000001"),
        ("budget", "spent_micros", "-1e-999"),
        ("budget", "reserved_micros", "1e-999"),
        ("usage", "cost_micros", "29999.999999999999999999"),
        ("usage", "input_tokens", "1199.999999999999999999"),
        ("usage", "output_tokens", "350.000000000000000001"),
    )
    for name, field, token in numeric_cases:
        raw = json.dumps(dict(examples[name], **{field: "__numeric_token__"}))
        payload = strict_json(raw.replace('"__numeric_token__"', token))
        try:
            validators[name].validate(payload)
        except ValidationError:
            print(f"PASS {name}/{field}/{token}")
        else:
            raise AssertionError(f"Invalid exact numeric fixture accepted: {name} {field} {token}")

    for token in ("15.0", "15e0"):
        raw = json.dumps(dict(examples["budget"], reservation_ceiling_micros="__numeric_token__"))
        validators["budget"].validate(strict_json(raw.replace('"__numeric_token__"', token)))
        print(f"PASS budget/exact-integral/{token}")

    for label, payload in (
        ("duplicate-key", '{"tenant_id":"alpha","tenant_id":"beta"}'),
        ("non-json-number", '{"cost_micros":NaN}'),
        ("positive-overflow", '{"cost_micros":1e999}'),
        ("negative-overflow", '{"cost_micros":-1e999}'),
    ):
        try:
            strict_json(payload)
        except ValueError:
            print(f"PASS strict-json/{label}")
        else:
            raise AssertionError(f"Invalid JSON accepted: {label}")

    unicode_cases = [
        ("root-string", r'"\ud800"'),
        ("object-key", r'{"\ud800":1}'),
        ("array-string", r'["\udfff"]'),
        ("nested-string", r'{"nested":{"x":["\udfff"]}}'),
    ]
    unicode_fields = {
        'budget': ('tenant_id', 'invocation_id'),
        'usage': ('tenant_id', 'provider', 'model'),
        'engineering-evidence': ('scope', 'verifier', 'requirement'),
    }
    for name, names in unicode_fields.items():
        for field in names:
            for token in (r"\ud800", r"\udfff", r"x\ud800y"):
                raw = json.dumps(dict(examples[name], **{field: "__unicode_token__"}))
                unicode_cases.append((
                    f"{name}/{field}/{token}",
                    raw.replace("__unicode_token__", token),
                ))
    for label, raw in unicode_cases:
        try:
            strict_json(raw)
        except ValueError:
            continue
        raise AssertionError(f"PLATFORM-NEG-08-UNICODE malformed Unicode accepted: {label}")
    # A valid supplementary code point must survive both representations.
    for raw, expected in (
        ('"𝄞"', "𝄞"),
        (r'"\ud834\udd1e"', "𝄞"),
        (r'{"\ud834\udd1e":"𝄞"}', {"𝄞": "𝄞"}),
    ):
        if strict_json(raw) != expected:
            raise AssertionError("Valid supplementary code point did not survive")
    print(f"PASS: {len(unicode_cases)} Unicode counterexamples, 3 valid controls")

    print(
        f"PASS {len(NAMES)} schemas, {len(cases)} fixture cases and "
        f"6 exact numeric counterexamples, 2 integral controls, 4 strict parser cases; jsonschema {version('jsonschema')}"
    )
    print("Runtime semantics and release admission: NOT_RUN.")


if __name__ == "__main__":
    main()
