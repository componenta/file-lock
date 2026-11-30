#!/usr/bin/env python3
"""Enforce the 90% audit floor without rounding or excluding any source lines/mutants."""
import argparse
import json
from pathlib import Path


MINIMUM_PERCENT = 90


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("kind", choices=("coverage", "mutation"))
    parser.add_argument("report", type=Path)
    args = parser.parse_args()
    document = json.loads(args.report.read_text(encoding="utf-8"))
    if args.kind == "coverage":
        detected, total = document["merged"], document["executable"]
    else:
        summary = document["summary"]
        detected, total = summary["combinedKilled"], summary["total"]
    if type(detected) is not int or type(total) is not int or not 0 <= detected <= total or total == 0:
        raise SystemExit(f"Invalid {args.kind} counts: {detected!r}/{total!r}")
    print(f"{args.kind}: {detected}/{total} ({100 * detected / total:.4f}%), minimum {MINIMUM_PERCENT}%")
    if 100 * detected < MINIMUM_PERCENT * total:
        raise SystemExit(f"{args.kind} is below the required {MINIMUM_PERCENT}% floor.")


if __name__ == "__main__":
    main()
