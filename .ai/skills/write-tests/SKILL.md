---
name: write-tests
description: "Apply this project's Laravel testing policy whenever creating, editing, fixing, organizing, reviewing, or running tests. Covers suite placement, file naming, test descriptions, assertion style, external-test boundaries, and verification scope. Use applicable general test-design and framework-specific testing skills alongside this project skill."
---

# Write Tests

Project-specific testing rules for this headless Laravel benchmark CLI repository. Use this skill for test organization and verification policy. Use applicable installed skills alongside it for general test design and framework-specific syntax or tooling.

## Suite Placement

- `tests/Feature`: default. Test application behavior from its CLI entry points inward, asserting only externally observable outcomes. Organize in subfolders by interface, such as `Console`.
- `tests/Unit`: tests for individual classes, mirroring `app/` namespaces. Strict isolation is not required.
- `tests/External`: tests against real services that are not part of the repository-managed ordinary test environment, organized by provider, for example credentialed cloud APIs.
- `tests/ArchTest.php`: application-wide architectural constraints. Protect durable design boundaries without encoding incidental implementation structure.

## Test Support

- Place fixture classes and files in `tests/Fixtures`.
- Place reusable infrastructure setup and inspection helpers in `tests/Concerns`.

## File Naming

Always use the `Test.php` suffix.

- Feature tests group scenarios for the same command or action in one `{Verb}{Noun}Test.php` file (for example `BenchmarkCommandsTest.php` or `CaptureBenchmarkHandoffsTest.php`). The action owns the file name regardless of which internal classes implement it.
- Unit tests mirror the class: `VerdictClassifierTest.php`, `ArtifactStoreTest.php`.
- External tests use descriptive names reflecting what is tested, such as `SnsSqsCloudTest.php`.

## Test Descriptions

Pattern: `<present-tense verb> <observable outcome> [when <condition>] [for <actor>]`

```php
test('rejects comparison runs when runs per side is below five', function () {});
```

## Test Structure

Structure tests with meaningful setup, action, and verification work in explicit Arrange, Act, and Assert phases, using the matching `// --- Arrange ---`, `// --- Act ---`, and `// --- Assert ---` banner comments. Keep tests without three meaningful phases direct.

## Assertions

Prefer explicit assertions that keep each subject and expectation easy to identify. Chain only closely related expectations when doing so makes the test easier to read.

## Execution

Run the smallest scope that proves the change, then expand when risk increases.

```bash
php artisan test --filter="rejects comparison runs"
php artisan test tests/Unit/Stats/VerdictClassifierTest.php
php artisan test --testsuite=Unit
```

Reserve the full mutation suite for major project milestones and explicit requests, after the ordinary test suite passes.
