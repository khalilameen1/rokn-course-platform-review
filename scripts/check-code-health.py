"""Compare fresh Desloppify scans of two committed source trees."""

import argparse
import json
import subprocess
import sys
import tarfile
from pathlib import Path
from tempfile import TemporaryDirectory


REPOSITORY = Path(__file__).resolve().parents[1]
EXCLUDED = ("vendor", "node_modules", "build", "dist", "coverage", "Pods", ".gradle", ".expo")
ACTIONABLE = {"cycles", "logs", "smells", "structural"}


def scan(revision, language, scope, python, directory):
    directory.mkdir()
    archive = directory / "source.tar"
    subprocess.run(["git", "archive", "-o", str(archive), revision, "--", scope], cwd=REPOSITORY, check=True)
    with tarfile.open(archive) as tree:
        tree.extractall(directory, filter="data")
    subprocess.run(["git", "init", "--quiet"], cwd=directory, check=True)

    state = directory / ".desloppify" / "health.json"
    command = [python, "-X", "utf8", "-m", "desloppify", "--lang", language]
    for path in EXCLUDED:
        command.extend(("--exclude", path))
    log = directory / "scan.log"
    with log.open("wb") as output:
        result = subprocess.run(
            command + ["scan", "--path", scope, "--profile", "ci", "--no-badge", "--state", str(state)],
            cwd=directory, stdout=output, stderr=subprocess.STDOUT,
        )
    if result.returncode or not state.is_file():
        raise RuntimeError(f"{language} scan did not produce a valid report for {revision}")
    report = json.loads(state.read_text(encoding="utf-8"))
    if not report["codebase_metrics"].get(language, {}).get("total_files"):
        raise RuntimeError(f"No {language} files were scanned in {scope} at {revision}")
    return report


def high_confidence_findings(report):
    return {
        key: (item["detector"], item["file"])
        for key, item in report["work_items"].items()
        if item.get("status") == "open"
        and item.get("confidence") == "high"
        and item.get("detector") in ACTIONABLE
    }


def reduced_detectors(report):
    return {item["detector"] for item in report["score_confidence"]["detectors"] if item["status"] == "reduced"}


def regressions(base, candidate):
    previous = base["objective_score"]
    current = candidate["objective_score"]
    yield from sorted(reduced_detectors(candidate) - reduced_detectors(base))
    if current < previous:
        yield f"Objective score fell: {previous:.1f} → {current:.1f}"
    before = high_confidence_findings(base)
    for key, (detector, file) in sorted(high_confidence_findings(candidate).items()):
        if key not in before:
            yield f"New {detector} finding in {file}"


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("base", help="Base commit to compare with HEAD")
    parser.add_argument("language", choices=("typescript", "php", "javascript"))
    parser.add_argument("scope", choices=("mobile", "backend"))
    parser.add_argument("--python", default=sys.executable, help="Python with Desloppify installed")
    args = parser.parse_args()
    with TemporaryDirectory(prefix="rokn-code-health-") as temp:
        base, candidate = [
            scan(revision, args.language, args.scope, args.python, Path(temp) / side)
            for revision, side in ((args.base, "base"), ("HEAD", "candidate"))
        ]
    print(f"{args.language} objective: {base['objective_score']:.1f} → {candidate['objective_score']:.1f}")
    if reduced_detectors(candidate):
        print("Partial detector coverage:", ", ".join(sorted(reduced_detectors(candidate))))
    findings = list(regressions(base, candidate))
    for finding in findings:
        print(finding)
    return int(bool(findings))


if __name__ == "__main__":
    raise SystemExit(main())
