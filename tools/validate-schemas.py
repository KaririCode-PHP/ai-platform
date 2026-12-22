#!/usr/bin/env python3
"""Validate the AI Platform draft wire contracts, never runtime conformance."""
from __future__ import annotations

from copy import deepcopy
from importlib.metadata import version
import json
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


def strict_json(text: str) -> object:
    return json.loads(
        text, object_pairs_hook=unique_object, parse_constant=reject_constant
    )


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

    for label, payload in (
        ("duplicate-key", '{"tenant_id":"alpha","tenant_id":"beta"}'),
        ("non-json-number", '{"cost_micros":NaN}'),
    ):
        try:
            strict_json(payload)
        except ValueError:
            print(f"PASS strict-json/{label}")
        else:
            raise AssertionError(f"Invalid JSON accepted: {label}")

    print(
        f"PASS {len(NAMES)} schemas, {len(cases)} fixture cases and "
        f"2 strict parser cases; jsonschema {version('jsonschema')}"
    )
    print("Runtime semantics and release admission: NOT_RUN.")


if __name__ == "__main__":
    main()
