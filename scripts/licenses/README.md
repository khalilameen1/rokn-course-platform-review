# Dependency review

`review-dependencies.ps1` runs ORT 100.0.0 against the locked Composer
dependencies of the backend and dashboard. ORT owns dependency resolution and
report generation. The wrapper only copies manifests into an
isolated directory and records their SHA-256 hashes.

Install Java 25, ORT 100.0.0, PHP and Composer, then run from PowerShell:

```powershell
$env:ORT_HOME = 'C:/tools/ort-100.0.0'
$env:ORT_JAVA_HOME = 'C:/tools/jdk-25'
./scripts/review-dependencies.ps1 -OutputDirectory 'C:/temp/rokn-dependencies'
```

The output directory must be new. Results include a CycloneDX inventory, an HTML
report and declared-license text. The analyzed manifests include local changes;
the recorded hashes identify the exact input without committing it first.

These reports include development dependencies and PHP extensions. Use the
project scopes to distinguish them from packages deployed to the server.

JavaScript inventory stays with the existing CycloneDX npm resolver, Android
with AboutLibraries, and CocoaPods coordinates with the ORT lockfile parser.
The Composer report does not cover those other distributions.

An analyzer result does not scan package-specific copyright and NOTICE files or
prove which native artifacts ship. Keep the existing mobile and frontend release
notice checks. ORT's declared-license report is not the notice file bundled into
the app and a successful command is not a license-policy approval.

Sources: [ORT analyzer](https://oss-review-toolkit.org/ort/docs/tools/analyzer)
and [reporter](https://oss-review-toolkit.org/ort/docs/tools/reporter).
