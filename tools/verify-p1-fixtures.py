"""Draft 2020-12 plus native integer restrictions; never execute model output."""
from decimal import Decimal, InvalidOperation
import json
from pathlib import Path
from jsonschema import Draft202012Validator

ROOT = Path(__file__).resolve().parents[1] / "tests" / "fixtures"
schema = json.loads((ROOT / "book-classification.schema.json").read_text())
Draft202012Validator.check_schema(schema)
validator = Draft202012Validator(schema)

def object_without_duplicates(pairs):
    result = {}
    for key, value in pairs:
        if key in result:
            raise ValueError("duplicate decoded name")
        result[key] = value
    return result

def reject_constant(_value):
    raise ValueError("non-JSON constant")

def verdict(raw):
    try:
        value = json.loads(raw, object_pairs_hook=object_without_duplicates,
                           parse_float=Decimal, parse_constant=reject_constant)
    except (ValueError, RecursionError, InvalidOperation):
        return "schema"
    # Python accepts unpaired UTF-16 surrogate escapes; the strict reader
    # requires valid Unicode scalar values. Reject these independently.
    try:
        json.dumps(value, ensure_ascii=False, default=str).encode("utf-8", errors="strict")
    except UnicodeEncodeError:
        return "schema"
    if not validator.is_valid(value):
        return "schema"
    classification = value["classification"]
    integer = classification["confidence"]
    if type(integer) is not int or not -(2**63) <= integer < 2**63:
        return "schema"
    if classification["category"] not in {"fiction", "nonfiction"}:
        return "semantic"
    return "success"

def main():
    cases = json.loads((ROOT / "book-classification.cases.json").read_text())
    if not cases or len({case["id"] for case in cases}) != len(cases):
        raise AssertionError("Empty corpus or duplicate identifiers")
    for case in cases:
        actual = verdict(case["body"])
        if actual != case["gate"]:
            raise AssertionError((case["id"], actual, case["gate"]))
    print(f"PASS: {len(cases)} independent synthetic schema/lexical/semantic vectors; PHP comparison is a separate test")


if __name__ == "__main__":
    main()
