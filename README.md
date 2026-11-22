# PhrameCMS CLI (`phramecms/cli`)

Structured, JSON-capable command-line module for **PhrameCMS**, built equally for human developers, CI/CD pipelines, and shell-based AI agents.

## Responsibilities

- **Command Auto-Discovery**: Discovers CLI commands registered by any installed module via the `phrame.cli_command` service tag, plus generic operation execution (`phrame op:list`, `phrame op:describe <name>`, `phrame op:run <name> --input '{...}'`).
- **Machine-Readable Mode (`--json`)**: Every command supports `--json` for deterministic structured stdout, clear stderr diagnostics, and consistent non-zero exit codes (validation error, authorization denied, not found, runtime failure).
- **Built-In Core Workflows**:
  - `modules:list` — inspect loaded modules, versions, and dependency graph.
  - `config:export` / `config:import [--dry-run]` / `config:diff` / `config:rollback <snapshot>`.
  - `entity:schema` / `entity:list` / `entity:create` / `entity:update`.
  - `user:create` / `user:create-agent-token` / `user:revoke-token`.
  - `mcp:serve` — start the MCP stdio server (when `phramecms/mcp` is installed).

## AI-First Design Role

Gives shell-capable AI agents and CI workflows a zero-ambiguity, typed interface to PhrameCMS with full `--dry-run` and `--json` support, backed by the same Core `OperationBus` and audit trail as REST and MCP.

## Dependencies

- PHP `^8.5`
- `phramecms/core`

## Ecosystem

Part of the [PhrameCMS](https://git.itsup.dk/org/PhrameCMS) multi-repo suite. See [`PhrameCMS/cms`](https://git.itsup.dk/PhrameCMS/cms) for the starter distribution and architecture docs.
