#!/usr/bin/env python3
"""Generate Infection's default-profile AST mutants, then run each on real files.

PHP process-local include interception does not propagate to our workers.
Physical isolated copies make every worker, including disabled-function and
fork tests, execute the same mutant. The dry-run generator's MSI is not used.
Linux generates and evaluates every mutation. Windows may re-evaluate the exact
Linux survivors, with an unchanged denominator. No third-party Python packages.
"""
import argparse
import collections
import concurrent.futures
import hashlib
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
LOCK = ROOT / "vendor/componenta/lock/src"
ENV = dict(os.environ, XDEBUG_MODE="off", COMPONENTA_CLOCK_SRC=str(CLOCK), COMPONENTA_LOCK_SRC=str(LOCK))
SUMMARY = re.compile(r"^(\d+)/(\d+) contract scenarios passed\.$", re.M)


def run_contracts(work):
    tmp = str(work / "tmp")
    env = dict(ENV, TMPDIR=tmp, TMP=tmp, TEMP=tmp)
    (work / "tmp").mkdir(exist_ok=True)
    windows = os.name == "nt"
    options = ({"creationflags": subprocess.CREATE_NEW_PROCESS_GROUP} if windows
               else {"start_new_session": True})
    # File-backed output prevents inherited pipe handles from indefinitely
    # delaying collection after a mutated child or its parent exits.
    with (work / "contract-output.log").open("w+b") as output:
        with subprocess.Popen(
            [PHP, "tests/run.php", "--fail-fast"], cwd=work, env=env,
            stdout=output, stderr=subprocess.STDOUT, **options,
        ) as process:
            try:
                code = process.wait(timeout=30 if windows else 12)
            except subprocess.TimeoutExpired:
                if windows:
                    terminated = subprocess.run(
                        ["taskkill", "/PID", str(process.pid), "/T", "/F"],
                        stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                        timeout=10,
                    )
                    if terminated.returncode != 0 and process.poll() is None:
                        process.kill()
                        process.wait(timeout=5)
                        raise RuntimeError("Cannot terminate mutated Windows process tree.")
                else:
                    try:
                        os.killpg(process.pid, signal.SIGKILL)
                    except ProcessLookupError:
                        pass
                process.wait(timeout=5)
                code = None
        output.seek(0)
        return code, output.read().decode("utf-8", errors="replace")


def copy_suite(work):
    shutil.copytree(ROOT / "src", work / "src")
    shutil.copytree(ROOT / "tests", work / "tests")


def evaluate(record, expected, relative=None):
    info = record["mutator"]
    if relative is None:
        relative = pathlib.Path(info["originalFilePath"]).resolve().relative_to(ROOT)
    else:
        relative = pathlib.Path(relative)
    if relative.is_absolute() or ".." in relative.parts or relative.parts[0] != "src":
        raise ValueError(f"Invalid source path: {relative}")
    original = (ROOT / relative).read_text(encoding="utf-8")
    mutated = info["mutatedSourceCode"]
    # Reject corrupt/incomplete generator data rather than scoring it as a kill.
    if not mutated.startswith("<?php") or original.strip() == mutated.strip():
        raise ValueError(f"Invalid or unchanged mutation: {record['id']} ({relative})")
    result = {
        "id": record["id"], "mutator": info["mutatorName"],
        "file": relative.as_posix(), "line": info["originalStartLine"],
        "diff": record["diff"],
    }
    with tempfile.TemporaryDirectory(prefix="file-lock-mut-") as directory:
        work = pathlib.Path(directory)
        copy_suite(work)
        target = work / relative
        target.write_text(mutated, encoding="utf-8", newline="\n")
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


def manifest():
    # Ignore line-ending differences introduced by Git checkout, but verify all
    # PHP source, contract fixtures and actual Clock and Lock dependencies.
    result = {}
    for prefix, root in (("src", ROOT / "src"), ("tests", ROOT / "tests"), ("clock", CLOCK), ("lock", LOCK)):
        for path in sorted(root.rglob("*.php")):
            key = prefix + "/" + path.relative_to(root).as_posix()
            result[key] = hashlib.sha256(path.read_text(encoding="utf-8").encode("utf-8")).hexdigest()
    return result


def baseline():
    with tempfile.TemporaryDirectory(prefix="file-lock-control-") as directory:
        work = pathlib.Path(directory)
        copy_suite(work)
        code, output = run_contracts(work)
        match = SUMMARY.findall(output)
        if code != 0 or len(match) != 1 or match[0][0] != match[0][1] or int(match[0][0]) == 0:
            raise SystemExit("Unmodified isolated suite failed:\n" + output)
        expected = int(match[0][0])
        print(f"Isolated baseline: {expected}/{expected} contracts passed.", flush=True)
        return expected


def generated_records():
    document = json.loads((REPORT / "generated.json").read_text(encoding="utf-8"))
    stats = document["stats"]
    records = document["escaped"] + document["uncovered"]
    # Dry-run must emit every generated mutation. Do not silently drop skipped,
    # errored, ignored, or other records, or treat a generator crash as success.
    if len(records) != stats["totalMutantsCount"] or not records:
        raise SystemExit(f"Incomplete mutation generation: {len(records)} records, stats={stats}")
    if len({r["id"] for r in records}) != len(records):
        raise SystemExit("Duplicate mutation identifiers in generator output.")
    return records


def evaluate_batch(records, expected, paths=None):
    print(f"Evaluating {len(records)} generated mutants.", flush=True)
    counts = collections.Counter()
    results = []
    workers = min(4, os.cpu_count() or 1)
    with concurrent.futures.ThreadPoolExecutor(max_workers=workers) as pool:
        for index, result in enumerate(pool.map(
            lambda r: evaluate(r, expected, None if paths is None else paths[r["id"]]), records
        ), 1):
            results.append(result)
            counts[result["status"]] += 1
            if result["status"] != "killed":
                print(f"{result['status']}: {result['file']}:{result['line']} {result['mutator']}\n{result['diff']}", flush=True)
            if index % 25 == 0:
                print(f"Evaluated {index}/{len(records)}: {dict(counts)}", flush=True)
    return results, counts


def recheck():
    linux = json.loads((REPORT / "results.json").read_text(encoding="utf-8"))
    records = generated_records()
    if linux["manifest"] != manifest():
        raise SystemExit("Source, contracts, Clock or Lock dependency differs from the Linux mutation run.")
    by_id = {r["id"]: r for r in linux["results"]}
    if len(by_id) != len(linux["results"]) or set(by_id) != {r["id"] for r in records}:
        raise SystemExit("Incomplete or duplicate Linux mutation results.")
    linux_counts = collections.Counter(r["status"] for r in by_id.values())
    if linux_counts != linux["summary"]["counts"] or len(records) != linux["summary"]["total"]:
        raise SystemExit("Linux mutation report totals are inconsistent.")
    pending = [r for r in records if by_id[r["id"]]["status"] != "killed"]
    expected = baseline()
    results, counts = evaluate_batch(pending, expected, {key: value["file"] for key, value in by_id.items()})
    if len(results) != len(pending) or {r["id"] for r in results} != {r["id"] for r in pending}:
        raise SystemExit("Incomplete Windows mutation recheck.")
    # Each mutation has one original ID and contributes at most one kill.
    # Linux timeouts or invalid mutations receive credit only if Windows
    # actually detects a failed contract.
    total = len(records)
    combined = linux_counts["killed"] + counts["killed"]
    summary = dict(total=total, linuxKilled=linux_counts["killed"],
                   windowsRechecked=len(pending), windowsCounts=dict(counts),
                   windowsAdditionalKilled=counts["killed"], combinedKilled=combined,
                   remaining=total - combined, strictScore=100 * combined / total,
                   windowsContracts=expected)
    (REPORT / "combined.json").write_text(json.dumps({"summary": summary, "windows": results}, indent=2), encoding="utf-8")
    print("CROSS-PLATFORM MUTATION SUMMARY " + json.dumps(summary, sort_keys=True), flush=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--recheck", action="store_true", help="Re-evaluate Linux survivors on Windows.")
    args = parser.parse_args()
    if not CLOCK.is_dir() or not LOCK.is_dir():
        raise SystemExit("Install Composer dependencies before mutation auditing.")
    if args.recheck:
        if os.name != "nt":
            raise SystemExit("The cross-platform recheck must execute on Windows.")
        recheck()
        return
    if os.name != "posix":
        raise SystemExit("Generate the complete mutation set on Linux/POSIX first.")
    REPORT.mkdir(exist_ok=True)
    expected = baseline()
    (REPORT / "generated.json").unlink(missing_ok=True)
    subprocess.run(
        [PHP, "vendor/bin/infection", "--dry-run", "--with-uncovered",
         "--log-verbosity=all", "--no-progress", "--threads=4"],
        cwd=ROOT, check=True,
    )
    records = generated_records()
    results, counts = evaluate_batch(records, expected)
    # Conservative denominator includes every generated mutant. Timeouts,
    # syntax-invalid mutants and unexpected process errors are never kills.
    score = 100.0 * counts["killed"] / len(records)
    summary = dict(total=len(records), counts=dict(counts), strictScore=score, contracts=expected)
    (REPORT / "results.json").write_text(json.dumps({
        "summary": summary, "manifest": manifest(), "results": results,
    }, indent=2), encoding="utf-8")
    print("MUTATION SUMMARY " + json.dumps(summary, sort_keys=True), flush=True)


if __name__ == "__main__":
    main()
