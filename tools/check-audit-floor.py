#!/usr/bin/env python3
"""Enforce each audit floor against the exact, full count."""
import argparse
import json
from pathlib import Path


MINIMUM_PERCENT = {"coverage": 95, "mutation": 90}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("kind", choices=MINIMUM_PERCENT)
    parser.add_argument("report", type=Path)
    args = parser.parse_args()
    minimum = MINIMUM_PERCENT[args.kind]
    document = json.loads(args.report.read_text(encoding="utf-8"))
    if args.kind == "coverage":
        detected, total = document["merged"], document["executable"]
    else:
        summary = document["summary"]
        detected, total = summary["combinedKilled"], summary["total"]
    if type(detected) is not int or type(total) is not int or not 0 <= detected <= total or total == 0:
        raise SystemExit(f"Invalid {args.kind} counts: {detected!r}/{total!r}")
    print(f"{args.kind}: {detected}/{total} ({100 * detected / total:.4f}%), minimum {minimum}%")
    if 100 * detected < minimum * total:
        raise SystemExit(f"{args.kind} is below the required {minimum}% floor.")


if __name__ == "__main__":
    main()
