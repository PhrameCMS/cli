# AGENTS.md — `phramecms/cli`

> Shared ecosystem rules: [`PhrameCMS/cms/docs/agentic-workflow.md`](https://git.itsup.dk/PhrameCMS/cms/src/branch/main/docs/agentic-workflow.md)

## Module Purpose
`phramecms/cli` provides a structured, JSON-capable command-line runner that auto-discovers tagged commands (`phrame.cli_command`) and exposes generic Core Operation execution (`op:list`, `op:describe`, `op:run`).

## Strict Boundaries (Non-Goals)
- No duplicated business logic — delegate domain actions to Core's `OperationBus`
- When `--json` is passed, stdout MUST contain strictly valid JSON (no stray banners or warnings)

## Dependencies (Early `0.x` Forgejo VCS)
- `phramecms/core` via `https://git.itsup.dk/PhrameCMS/core.git`

## Coding Standards
- PHP `^8.5`, `declare(strict_types=1);` in every PHP file.
- PSR-4 namespace: `Phrame\Cli\` -> `src/`, tests: `Phrame\Cli\Tests\` -> `tests/`.
- Document and test deterministic exit codes (`0` OK, `2` validation, `3` auth denied, `4` not found, `1` runtime error).

## Workflow & Verification
1. Pick issues with `status/ready` + zero open Forgejo dependencies.
2. Flip to `status/in-progress`, branch `feat/issue-<id>-<slug>`, implement + tests.
3. Run `composer check` before pushing.
4. Open PR with `Closes #<id>`, flip issue to `status/in-review`. Human merge by default unless `agent/auto-merge` is set and CI is green.
