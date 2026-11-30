#!/usr/bin/env python3
"""Generate Infection's default-profile AST mutants, then run each on real files.

PHP process-local include interception does not propagate to our workers.
Physical isolated copies make every worker, including disabled-function and
fork tests, execute the same mutant. The dry-run generator's MSI is not used.
Linux/POSIX only; no third-party Python packages.
"""
import collections
import concurrent.futures
import json
import os
import pathlib
import re
import shutil
import signal
import subprocess
import tempfile

ROOT = pathlib.Path(__file__).resolve().parents[1]
REPORT = ROOT / ".mutation"
PHP = os.environ.get("PHP_BINARY", "php")
CLOCK = ROOT / "vendor/componenta/clock/src"
ENV = dict(os.environ, XDEBUG_MODE="off", COMPONENTA_CLOCK_SRC=str(CLOCK))
SUMMARY = re.compile(r"^(\d+)/(\d+) contract scenarios passed\.$", re.M)


def run_contracts(work, timeout=12):
    env = dict(ENV, TMPDIR=str(work / "tmp"))
    (work / "tmp").mkdir(exist_ok=True)
    with subprocess.Popen(
        [PHP, "tests/run.php", "--fail-fast"], cwd=work, env=env, text=True,
        stdout=subprocess.PIPE, stderr=subprocess.STDOUT, start_new_session=True,
    ) as process:
        try:
            output, _ = process.communicate(timeout=timeout)
            return process.returncode, output
        except subprocess.TimeoutExpired:
            os.killpg(process.pid, signal.SIGKILL)
            output, _ = process.communicate()
            return None, output


def copy_suite(work):
    shutil.copytree(ROOT / "src", work / "src")
    shutil.copytree(ROOT / "tests", work / "tests")


def evaluate(record, expected):
    info = record["mutator"]
    relative = pathlib.Path(info["originalFilePath"]).resolve().relative_to(ROOT)
    assert relative.parts[0] == "src", relative
    original = (ROOT / relative).read_text()
    mutated = info["mutatedSourceCode"]
    # Reject corrupt/incomplete generator data rather than scoring it as a kill.
    if not mutated.startswith("<?php") or original.strip() == mutated.strip():
        raise ValueError(f"Invalid or unchanged mutation: {record['id']} ({relative})")
    result = {
        "id": record["id"], "mutator": info["mutatorName"],
        "file": str(relative), "line": info["originalStartLine"],
        "diff": record["diff"],
    }
    with tempfile.TemporaryDirectory(prefix="file-lock-mut-") as directory:
        work = pathlib.Path(directory)
        copy_suite(work)
        target = work / relative
        target.write_text(mutated)
        lint = subprocess.run([PHP, "-l", str(target)], env=ENV, capture_output=True, text=True)
        if lint.returncode:
            return dict(result, status="invalid", output=lint.stdout + lint.stderr)
        code, output = run_contracts(work)
        if code is None:
            status = "timeout"
        elif code == 0 and SUMMARY.findall(output) == [(str(expected), str(expected))]:
            status = "survived"
        elif code != 0 and re.search(r"^FAIL ", output, re.M):
            status = "killed"
        else:
            status = "execution-error"
        return dict(result, status=status, output=output[-4000:])


def main():
    if os.name != "posix" or not CLOCK.is_dir():
        raise SystemExit("Install Composer dependencies and run mutation audit on Linux/POSIX.")
    REPORT.mkdir(exist_ok=True)
    # First verify the exact isolated runner, not just PHPUnit's baseline.
    with tempfile.TemporaryDirectory(prefix="file-lock-control-") as directory:
        work = pathlib.Path(directory)
        copy_suite(work)
        code, output = run_contracts(work)
        match = SUMMARY.findall(output)
        if code != 0 or len(match) != 1 or match[0][0] != match[0][1] or int(match[0][0]) == 0:
            raise SystemExit("Unmodified isolated suite failed:\n" + output)
        expected = int(match[0][0])
        print(f"Isolated baseline: {expected}/{expected} contracts passed.", flush=True)

    generated = REPORT / "generated.json"
    generated.unlink(missing_ok=True)
    subprocess.run(
        [PHP, "vendor/bin/infection", "--dry-run", "--with-uncovered",
         "--log-verbosity=all", "--no-progress", "--threads=4"],
        cwd=ROOT, check=True,
    )
    document = json.loads(generated.read_text())
    stats = document["stats"]
    records = document["escaped"] + document["uncovered"]
    # Dry-run must emit every generated mutation. Do not silently drop skipped,
    # errored, ignored, or other records, or treat a generator crash as success.
    if len(records) != stats["totalMutantsCount"] or not records:
        raise SystemExit(f"Incomplete mutation generation: {len(records)} records, stats={stats}")
    if len({r["id"] for r in records}) != len(records):
        raise SystemExit("Duplicate mutation identifiers in generator output.")
    print(f"Evaluating {len(records)} generated mutants (including uncovered lines).", flush=True)
    counts = collections.Counter()
    results = []
    workers = min(4, os.cpu_count() or 1)
    with concurrent.futures.ThreadPoolExecutor(max_workers=workers) as pool:
        for index, result in enumerate(pool.map(lambda r: evaluate(r, expected), records), 1):
            results.append(result)
            counts[result["status"]] += 1
            if result["status"] != "killed":
                print(f"{result['status']}: {result['file']}:{result['line']} {result['mutator']}\n{result['diff']}", flush=True)
            if index % 25 == 0:
                print(f"Evaluated {index}/{len(records)}: {dict(counts)}", flush=True)
    # Conservative denominator includes every generated mutant. Timeouts,
    # syntax-invalid mutants and unexpected process errors are never kills.
    score = 100.0 * counts["killed"] / len(records)
    summary = dict(total=len(records), counts=dict(counts), strictScore=score, contracts=expected)
    (REPORT / "results.json").write_text(json.dumps({"summary": summary, "results": results}, indent=2))
    print("MUTATION SUMMARY " + json.dumps(summary, sort_keys=True), flush=True)


if __name__ == "__main__":
    main()
