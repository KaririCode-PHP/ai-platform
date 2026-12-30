"""Reads tests/fixtures/book-classification.cases.json without any code of the library, and says for each answer which
gate has to refuse it. It uses the JSON reader of Python and a validator for JSON Schema 2020-12, and adds the two rules
that a schema cannot say: a name occurs once, and an integer is written as one and fits into 64 bits."""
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
    # Python accepts half of a surrogate pair. The library asks for valid Unicode, so it is refused here too.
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
        raise AssertionError("There is no case, or two cases have the same id")
    for case in cases:
        actual = verdict(case["body"])
        if actual != case["gate"]:
            raise AssertionError((case["id"], actual, case["gate"]))
    print(f"PASS: {len(cases)} answers get the expected verdict")


if __name__ == "__main__":
    main()
