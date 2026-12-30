"""Writes tests/fixtures/book-classification.differential.json: many answers that differ in one place, each with the
verdict of verify-fixtures.py. The test of the library has to come to the same verdicts. With --check it writes nothing
and fails when the file holds something else."""
import argparse
import json
from pathlib import Path
from runpy import run_path

verdict = run_path(str(Path(__file__).with_name("verify-fixtures.py")))["verdict"]

ROOT = Path(__file__).resolve().parents[1] / "tests" / "fixtures"
TARGET = ROOT / "book-classification.differential.json"


def generate():
    existing = {case["body"] for case in json.loads(
        (ROOT / "book-classification.cases.json").read_text())}
    cases = []

    def add(family, body):
        if body in existing:
            return
        if len(body.encode("utf-8")) > 256:
            raise AssertionError("An answer is longer than 256 bytes")
        existing.add(body)
        cases.append({"id": f"{family}-{len(cases):04d}",
                      "body": body, "gate": verdict(body)})

    def record(category, confidence):
        return '{"classification":{"category":' + category + ',"confidence":' + confidence + '}}'

    # Every integer in the range and some beside it, and texts that only look like one.
    for number in range(-5, 106):
        for token in (str(number), f"{number}.0", f"{number}e0", f'"{number}"'):
            add("integer", record('"fiction"', token))
    for token in ("01", "+1", "-01", "1.", ".1", "1e", "NaN", "Infinity",
                  "-Infinity", "1e-9999", "9223372036854775807",
                  "-9223372036854775808", "9999999999999999999999999999999",
                  "100.0000000000000001", "-0.0000000000000001", "false",
                  "[]", "{}", '{"n":1}'):
        add("lexical", record('"nonfiction"', token))

    for sample in ("a", "é", "𐐀", "😀", "界", "e\u0301", "\n", "\x00"):
        for length in (0, 1, 2, 15, 16, 31, 32, 33):
            value = sample * length
            for escaped in (False, True):
                raw = record(json.dumps(value, ensure_ascii=escaped), "42")
                if len(raw.encode("utf-8")) <= 256:
                    add("unicode", raw)

    for token in ('"\\ud800"', '"\\udfff"', '"\\ud800a"', '"\\udc00\\ud800"',
                  '"\\ud83d\\ude00"', '"\\u0066iction"', '"fiction\\u0000"',
                  '"Fiction"', '"fiction "', '"\\nfiction"', '"\\q"', '"\\u00xx"',
                  '"unescaped\nnewline"', 'true', '3', 'null', '{}', '[]'):
        add("category", record(token, "42"))

    for name in ('"confidence"', '"\\u0063onfidence"', '"confidenc\\u0065"',
                 '"category"', '"\\u0063ategory"', '"tenant_id"', '"role"',
                 '"tool_calls"', '"__proto__"', '"0"', '"\\u0000"'):
        for value in ('0', '"fiction"', 'null', '[]'):
            add("extra", '{"classification":{"category":"fiction","confidence":42,'
                + name + ':' + value + '}}')
    for confidence in ("0", "15", "100"):
        for field in ('"classification"', '"\\u0063lassification"'):
            add("escaped-name", '{' + field + ':{"\\u0063ategory":"fiction",'
                '"confidenc\\u0065":' + confidence + '}}')
            add("duplicate-root", '{"classification":{},' + field
                + ':{"category":"fiction","confidence":' + confidence + '}}')
        for separator in ("", " ", "\t", "\r\n"):
            add("whitespace", separator + record('"nonfiction"', confidence) + separator)
            add("reordered", '{"classification":{"confidence":' + confidence
                + ',' + separator + '"category":"fiction"}}')
    for suffix in ("x", " null", " []", "{}", ",", "\x00", "\ufeff", "\x0c"):
        add("trailing", record('"fiction"', "42") + suffix)

    return cases


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--check", action="store_true")
    args = parser.parse_args()
    cases = generate()
    content = json.dumps(cases, ensure_ascii=True, indent=2) + "\n"
    if args.check:
        if TARGET.read_text() != content:
            raise AssertionError(f"{TARGET.name} holds something else. Run this without --check and read the change")
    else:
        TARGET.write_text(content)
    counts = {name: sum(case["gate"] == name for case in cases)
              for name in ("success", "schema", "semantic")}
    print(f"PASS: {len(cases)} answers, with these verdicts: {counts}")


if __name__ == "__main__":
    main()
