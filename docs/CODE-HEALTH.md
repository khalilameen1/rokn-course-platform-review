# Code health

The **Code health** pull request check compares the proposed merge with its base using Desloppify 1.0. It scans mobile TypeScript, backend PHP (including dashboard and landing Blade files), and backend JavaScript separately. It blocks a lower objective score, a newly unavailable detector, or a new high-confidence cycle, log, smell, or structural finding. Existing findings stay visible without blocking an unchanged branch. The check skips scopes untouched by the pull request.

To run the same check locally with Python 3.12 or later:

```sh
python -m pip install 'desloppify[full]==1.0'
python scripts/check-code-health.py <base-commit> typescript mobile
python scripts/check-code-health.py <base-commit> php backend
python scripts/check-code-health.py <base-commit> javascript backend
```

The script scans committed trees. To inspect uncommitted changes manually, run Desloppify `scan --profile ci --no-badge --path mobile` with `--lang typescript` and an independent state file. `status --json` reports the objective score and coverage. The CI profile skips subjective review and slow detectors, so its strict score is not a full assessment. Dedicated PHPStan, ESLint, native builds, and behavior tests still apply. Require each Desloppify job in branch protection when enabling the workflow on the remote.

[Desloppify CI guide](https://github.com/peteromallet/desloppify#ci) · [Tool license](https://github.com/peteromallet/desloppify/blob/main/LICENSE). Desloppify runs as internal tooling and is not bundled with the app.
