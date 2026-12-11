"""Run through load-public-journey.mjs so the target and thresholds are validated."""
import json
import os
import random
from collections import Counter, defaultdict
from datetime import datetime, timezone
from pathlib import Path
from time import time

from locust import HttpUser, LoadTestShape, between, events, task
from locust.exception import StopUser


plan = json.loads(os.environ["ROKN_GUEST_LOAD_PLAN"])
steps = [line.removeprefix("GET ") for line in plan["journey"]]
labels = ["settings", "auth-methods", "classifications", "paths", "courses", "course-details", "packages"]
totals = Counter()
statuses = defaultdict(Counter)
errors = defaultdict(Counter)


def course_ids(payload):
    if not isinstance(payload, dict):
        return []
    data = payload.get("data")
    nested = data if isinstance(data, dict) else {}
    for rows in (nested.get("courses"), nested.get("data"), data, payload.get("courses")):
        if isinstance(rows, list):
            return list(dict.fromkeys(
                str(row["id"]) for row in rows
                if isinstance(row, dict) and str(row.get("id", "")).isascii()
                and str(row.get("id", "")).isdigit()
            ))
    return []


class Guest(HttpUser):
    host = plan["baseUrl"]
    wait_time = between(*(ms / 1000 for ms in plan["thinkTimeMs"]))

    def on_start(self):
        totals["created"] += 1
        totals["live"] += 1
        totals["peak"] = max(totals["peak"], totals["live"])
        self.client.headers.update({
            "Accept": "application/json", "X-Rokn-Load-Test": plan["profile"],
            "User-Agent": "Rokn-Public-Journey-Load/1.0",
        })

    def on_stop(self):
        totals["live"] -= 1

    @task
    def browse_course(self):
        candidates = []
        for label, endpoint in zip(labels, steps, strict=True):
            if label == "course-details":
                if not candidates:
                    self.environment.events.request.fire(
                        request_type="GET", name=label, response_time=0,
                        response_length=0, exception=ValueError("catalogue_without_course_id"),
                        response=None, context={},
                    )
                    continue
                endpoint = endpoint.replace("{dynamicCourseId}", random.choice(candidates))
            with self.client.get(
                self.host.rstrip("/") + "/" + endpoint, name=label, catch_response=True,
                timeout=plan["requestTimeoutMs"] / 1000, allow_redirects=False,
            ) as response:
                if response.status_code == 0:
                    response.failure("network_error")
                elif not 200 <= response.status_code < 300:
                    response.failure(f"http_{response.status_code}")
                else:
                    try:
                        body = response.json() if response.content else None
                    except ValueError:
                        response.failure("invalid_json")
                    else:
                        if isinstance(body, dict) and body.get("success") is False:
                            response.failure("api_failure")
                        elif label == "courses":
                            candidates = course_ids(body)
            self.wait()
        totals["journeys"] += 1
        if plan["profile"] == "smoke":
            raise StopUser()


class GuestRamp(LoadTestShape):
    def tick(self):
        if plan["profile"] == "smoke":
            return None if totals["journeys"] else (1, 1)
        elapsed = self.get_run_time() * 1000
        for phase in plan["phases"]:
            duration = phase["durationMs"]
            if elapsed < duration:
                change = phase["toUsers"] - phase["fromUsers"]
                count = round(phase["fromUsers"] + change * elapsed / duration)
                return count, max(1, abs(change) * 1000 / duration)
            elapsed -= duration
        return None


@events.request.add_listener
def record_status(name, response=None, exception=None, **kwargs):
    status = getattr(response, "status_code", 0) or "none"
    statuses[name][str(status)] += 1
    if exception is not None:
        errors[name][str(exception)] += 1


def summarize(entry, reasons):
    measured = entry.num_requests > 0
    return {
        "requests": entry.num_requests, "failures": entry.num_failures,
        "errorRate": round(entry.fail_ratio, 6) if measured else 1,
        "bytes": entry.total_content_length, "averageMs": round(entry.avg_response_time, 2),
        **{f"p{p}Ms": entry.get_response_time_percentile(p / 100) if measured else 0 for p in (50, 95, 99)},
        "maxMs": entry.max_response_time or 0, "failureReasons": dict(reasons),
    }


@events.quitting.add_listener
def write_report(environment, **kwargs):
    stats = environment.stats
    started = stats.start_time
    ended = time()
    duration = max(0.001, ended - started)
    endpoints = {}
    endpoint_checks = {}
    limits = plan["thresholds"]
    for label in labels:
        metric = summarize(stats.get(label, "GET"), errors[label])
        endpoints[label] = dict(metric, statuses=statuses[label])
        endpoint_checks[label] = {
            "p95Passed": metric["p95Ms"] <= limits["p95Ms"],
            "p99Passed": metric["p99Ms"] <= limits["p99Ms"],
            "errorRatePassed": metric["requests"] > 0 and metric["errorRate"] <= limits["errorRate"],
        }
    overall = summarize(stats.total, sum(errors.values(), Counter()))
    checks = {
        key: {actual: overall[field], maximum: limits[field], "passed": overall[field] <= limits[field]}
        for key, field, actual, maximum in [
            ("p95", "p95Ms", "actualMs", "maximumMs"), ("p99", "p99Ms", "actualMs", "maximumMs"),
            ("errorRate", "errorRate", "actual", "maximum"),
        ]
    }
    passed = bool(totals["journeys"]) and all(check["passed"] for check in checks.values()) and all(
        all(check.values()) for check in endpoint_checks.values()
    )
    summary = dict(overall, virtualUsersCreated=totals["created"], peakConcurrentUsers=totals["peak"],
                   journeys=totals["journeys"], requestsPerSecond=round(stats.total.num_requests / duration, 2),
                   checks=checks, thresholdsPassed=passed)
    report = {
        "schemaVersion": 1, "startedAt": datetime.fromtimestamp(started, timezone.utc).isoformat(),
        "endedAt": datetime.fromtimestamp(ended, timezone.utc).isoformat(), "durationSeconds": duration,
        "plan": plan, "summary": summary, "endpoints": endpoints, "endpointChecks": endpoint_checks,
    }
    target = Path(os.environ["ROKN_GUEST_LOAD_REPORT"])
    target.parent.mkdir(parents=True, exist_ok=True)
    target.write_text(json.dumps(report, indent=2) + "\n", encoding="utf-8")
    print(json.dumps(summary, indent=2), f"Report: {target}", sep="\n")
    if not passed:
        environment.process_exit_code = 2
