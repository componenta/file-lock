#!/usr/bin/env python3
"""Merge real child-process Xdebug hits with Pest's executable-line denominator."""
import json
import os
import pathlib
import shutil
import subprocess
import xml.etree.ElementTree as ET

ROOT = pathlib.Path(__file__).resolve().parents[1]
OUT = ROOT / ".coverage"
CHILDREN = OUT / "children"


def main():
    if OUT.exists():
        shutil.rmtree(OUT)
    CHILDREN.mkdir(parents=True)
    env = dict(os.environ, XDEBUG_MODE="coverage", COMPONENTA_FILE_LOCK_COVERAGE_DIR=str(CHILDREN))
    report = OUT / "parent.xml"
    subprocess.run(
        [os.environ.get("PHP_BINARY", "php"), "vendor/bin/pest", "tests/FileLockTest.php",
         "--coverage", "--coverage-clover", str(report)],
        cwd=ROOT, env=env, check=True,
    )
    files = {}
    for node in ET.parse(report).iter("file"):
        path = pathlib.Path(node.attrib["name"]).resolve()
        relative = path.relative_to(ROOT)
        if relative.parts[0] != "src":
            continue
        lines = files.setdefault(str(relative), {})
        for line in node.findall("line"):
            if line.attrib.get("type") == "stmt":
                number = int(line.attrib["num"])
                lines[number] = lines.get(number, False) or int(line.attrib["count"]) > 0
    if not files or not any(files.values()):
        raise SystemExit("Parent coverage did not report executable source lines.")
    parent = {path: set(n for n, hit in lines.items() if hit) for path, lines in files.items()}
    merged = {path: set(lines) for path, lines in parent.items()}
    reports = list(CHILDREN.glob("*.json"))
    if not reports:
        raise SystemExit("No child-process coverage files were collected.")
    for report in reports:
        for path, hits in json.loads(report.read_text()).items():
            relative = str(pathlib.Path(path).resolve().relative_to(ROOT))
            if relative in files:
                # The denominator is fixed by PHPUnit's source/line analysis.
                # Do not inflate coverage by adding non-statement Xdebug hits.
                merged[relative].update(int(line) for line, count in hits.items()
                                        if count > 0 and int(line) in files[relative])
    rows = []
    for path, lines in sorted(files.items()):
        row = dict(file=path, executable=len(lines), parent=len(parent[path]), merged=len(merged[path]),
                   uncovered=sorted(set(lines) - merged[path]))
        rows.append(row)
        print(f"{path}: {row['merged']}/{row['executable']} (parent {row['parent']})")
    total = sum(row["executable"] for row in rows)
    hit = sum(row["merged"] for row in rows)
    parent_hit = sum(row["parent"] for row in rows)
    result = dict(executable=total, parent=parent_hit, merged=hit,
                  parentPercent=100 * parent_hit / total, mergedPercent=100 * hit / total,
                  childReports=len(reports), files=rows)
    (OUT / "merged.json").write_text(json.dumps(result, indent=2))
    print("PROCESS COVERAGE " + json.dumps({k: v for k, v in result.items() if k != "files"}, sort_keys=True))


if __name__ == "__main__":
    main()
