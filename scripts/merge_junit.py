#!/usr/bin/env python3
"""Merge JUnit XML files into one report and print a single pass/fail summary."""

import sys
from pathlib import Path
import xml.etree.ElementTree as ET


def main() -> int:
    if len(sys.argv) != 3:
        print("Usage: merge_junit.py <artifacts-dir> <output-xml>", file=sys.stderr)
        return 2

    source = Path(sys.argv[1])
    output = Path(sys.argv[2])
    files = sorted(source.rglob("junit_*.xml")) if source.is_dir() else []

    merged = ET.Element("testsuites")
    suite = ET.SubElement(merged, "testsuite", name="proars_regression")
    total = failures = errors = skipped = 0
    parse_errors = 0
    failed_names = []

    for path in files:
        try:
            root = ET.parse(path).getroot()
        except ET.ParseError as exc:
            parse_errors += 1
            failed_names.append(f"{path.name} (parse error: {exc})")
            continue
        for case in root.iter("testcase"):
            total += 1
            name = case.get("name") or path.name
            failure = case.find("failure")
            error = case.find("error")
            skip = case.find("skipped")
            if failure is not None:
                failures += 1
                failed_names.append(name)
            if error is not None:
                errors += 1
                failed_names.append(name)
            if skip is not None:
                skipped += 1
            suite.append(case)

    suite.set("tests", str(total))
    suite.set("failures", str(failures + errors))
    suite.set("errors", str(errors))
    suite.set("skipped", str(skipped))
    output.parent.mkdir(parents=True, exist_ok=True)
    ET.ElementTree(merged).write(output, encoding="utf-8", xml_declaration=True)

    passed = total - failures - errors - skipped
    print(f"JUnit files: {len(files)}")
    print(f"Tests: {total} Passed: {passed} Failed: {failures + errors} Skipped: {skipped}")
    if failed_names:
        print("Failed tests: " + ", ".join(failed_names))
    ok = bool(files) and parse_errors == 0 and failures == 0 and errors == 0
    print("RESULT: " + ("PASS" if ok else "FAIL"))
    return 0 if ok else 1


if __name__ == "__main__":
    sys.exit(main())
