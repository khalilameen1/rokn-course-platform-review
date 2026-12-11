#!/usr/bin/env node

import { spawnSync } from 'node:child_process';
import { resolve } from 'node:path';
import process from 'node:process';
import { fileURLToPath } from 'node:url';
import { parseArgs } from 'node:util';

const { values: args } = parseArgs({
    options: {
        execute: { type: 'boolean' },
        profile: { type: 'string' },
        'base-url': { type: 'string' },
        report: { type: 'string' },
        'request-timeout-ms': { type: 'string' },
    },
});
const executionRequested = args.execute === true;
const profileName = String(args.profile ?? process.env.LOAD_TEST_PROFILE ?? 'target-1000');
const baseUrl = normalizeBaseUrl(
    String(args['base-url'] ?? process.env.LOAD_TEST_BASE_URL ?? 'http://127.0.0.1:8000/api/v1'),
);
const reportPath = resolve(
    String(args.report ?? process.env.LOAD_TEST_REPORT ?? 'storage/app/load-tests/public-journey.json'),
);
const requestTimeoutMs = positiveInteger(
    args['request-timeout-ms'] ?? process.env.LOAD_TEST_REQUEST_TIMEOUT_MS ?? 8000,
    'request-timeout-ms',
);
const selectedProfile = profile(profileName);
const thresholds = Object.freeze({
    p95Ms: positiveNumber(process.env.LOAD_TEST_P95_MS ?? 800, 'LOAD_TEST_P95_MS'),
    p99Ms: positiveNumber(process.env.LOAD_TEST_P99_MS ?? 1800, 'LOAD_TEST_P99_MS'),
    errorRate: rate(process.env.LOAD_TEST_MAX_ERROR_RATE ?? 0.01, 'LOAD_TEST_MAX_ERROR_RATE'),
});

const plan = {
    mode: executionRequested ? 'execute' : 'dry-run',
    baseUrl: baseUrl.toString().replace(/\/$/, ''),
    profile: profileName,
    requestTimeoutMs,
    thinkTimeMs: selectedProfile.thinkTimeMs,
    phases: selectedProfile.phases,
    thresholds,
    journey: [
        'GET settings',
        'GET auth-methods',
        'GET classifications',
        'GET paths',
        'GET courses/list?page=1&per_page=20',
        'GET courses/{dynamicCourseId}/details',
        'GET packages',
    ],
};

if (!executionRequested) {
    process.stdout.write(`${JSON.stringify(plan, null, 2)}\n`);
    process.exit(0);
}

authorizeTarget(baseUrl);

const result = spawnSync(process.env.LOAD_TEST_PYTHON || 'python', [
    '-m', 'locust', '--headless', '--only-summary', '--exit-code-on-error', '0',
    '-f', fileURLToPath(new URL('./load/guest.py', import.meta.url)),
], {
    stdio: 'inherit',
    env: { ...process.env, ROKN_GUEST_LOAD_PLAN: JSON.stringify(plan), ROKN_GUEST_LOAD_REPORT: reportPath },
});
if (result.error) throw result.error;
process.exitCode = result.status ?? 1;

function profile(name) {
    if (name === 'smoke') {
        return {
            thinkTimeMs: [100, 250],
            phases: [
                { name: 'smoke', fromUsers: 1, toUsers: 1, durationMs: 1000 },
            ],
        };
    }

    if (name !== 'target-1000') {
        throw new Error(`Unknown profile: ${name}`);
    }

    return {
        thinkTimeMs: [3000, 8000],
        phases: [
            { name: 'warm-up', fromUsers: 0, toUsers: 100, durationMs: 60_000 },
            { name: 'ramp-300', fromUsers: 100, toUsers: 300, durationMs: 120_000 },
            { name: 'ramp-600', fromUsers: 300, toUsers: 600, durationMs: 180_000 },
            { name: 'ramp-1000', fromUsers: 600, toUsers: 1000, durationMs: 240_000 },
            { name: 'steady-1000', fromUsers: 1000, toUsers: 1000, durationMs: 300_000 },
            { name: 'cool-down', fromUsers: 1000, toUsers: 100, durationMs: 120_000 },
        ],
    };
}

function authorizeTarget(url) {
    const localHosts = new Set(['localhost', '127.0.0.1', '[::1]']);
    if (localHosts.has(url.hostname)) return;

    const allowedOrigin = String(process.env.LOAD_TEST_ALLOWED_ORIGIN ?? '').replace(/\/$/, '');
    if (
        process.env.LOAD_TEST_ALLOW_REMOTE !== 'I_UNDERSTAND'
        || allowedOrigin !== url.origin
    ) {
        throw new Error(
            'Remote load refused. Set LOAD_TEST_ALLOW_REMOTE=I_UNDERSTAND and '
            + `LOAD_TEST_ALLOWED_ORIGIN=${url.origin} explicitly.`,
        );
    }

    if (
        /(^|\.)rokn\.app$/i.test(url.hostname)
        && process.env.LOAD_TEST_ALLOW_PRODUCTION !== 'ROKN_PRODUCTION_LOAD_APPROVED'
    ) {
        throw new Error(
            'Production load refused. Also set '
            + 'LOAD_TEST_ALLOW_PRODUCTION=ROKN_PRODUCTION_LOAD_APPROVED after the operator window is approved.',
        );
    }
}

function normalizeBaseUrl(value) {
    const url = new URL(value);
    if (!['http:', 'https:'].includes(url.protocol)) {
        throw new Error('base-url must use http or https');
    }
    url.hash = '';
    url.search = '';
    url.pathname = url.pathname.replace(/\/$/, '');
    return url;
}

function positiveInteger(value, name) {
    const number = Number(value);
    if (!Number.isInteger(number) || number <= 0) {
        throw new Error(`${name} must be a positive integer`);
    }
    return number;
}

function positiveNumber(value, name) {
    const number = Number(value);
    if (!Number.isFinite(number) || number <= 0) {
        throw new Error(`${name} must be a positive number`);
    }
    return number;
}

function rate(value, name) {
    const number = Number(value);
    if (!Number.isFinite(number) || number < 0 || number > 1) {
        throw new Error(`${name} must be between 0 and 1`);
    }
    return number;
}
