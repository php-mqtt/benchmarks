# php-mqtt/client benchmarks

Performance, memory-leak/soak and cross-version comparison benchmarks for
[`php-mqtt/client`](https://github.com/php-mqtt/client).

This is a **separate repository on purpose**: it has its own `composer.json`, its own
dependencies and its own optional workflow. The library repository keeps its dependencies
and required CI unchanged.

The benchmark suite runs every scenario through the public client API and launches each
target ref in its own PHP subprocess. Two `php-mqtt/client` versions are never loaded in
the same process because they share the `PhpMqtt\Client` namespace.

## Layout

| Path | Purpose |
| --- | --- |
| `bin/benchmark` | Orchestrator CLI (`compare`, `micro`, `list`) |
| `bin/worker.php` | Single-target, single-scenario worker launched in a subprocess |
| `src/Adapter/` | `V3Adapter` / `V4Adapter` normalize API differences (v3 host/port vs v4 `Endpoint`) |
| `src/Transport/ScriptedTransport.php` | Deterministic in-memory MQTT 3.1.1 transport implementing the public `Transport` contract |
| `src/Scenario/` | `loop_throughput`, `pending_queue_scaling`, `leak_memory`, `repository`, `broker_soak` |
| `src/Target/` | Ref resolution and isolated Composer workspace installation |
| `src/Report/` | Aggregation and JSON / Markdown report rendering |
| `micro/` | Optional separate PHPBench Composer project |
| `config/` | Fixed PHP ini flags and pinned Mosquitto configuration |
| `docs/release-checklist.md` | Release comparison checklist entry for the library |
| `.github/workflows/performance.yml` | Manual `workflow_dispatch` comparison + weekly non-blocking smoke |

## Requirements

- PHP >= 8.3 with `ext-json`
- Composer 2
- Git
- Docker (only when `broker_soak` uses the pinned Mosquitto container; alternatively point
  the suite at an existing broker with `--broker-host/--broker-port`)
- `pdo_sqlite` for SQLite repository benchmarks (v4+ targets; older targets skip it)
- `ext-redis` plus a Redis server for the optional Redis repository benchmark

## Quick start (local)

```bash
composer install

# Compare the latest release with master using serial ABBA ordering.
php bin/benchmark compare \
  --base=v3.0.2 \
  --head=master \
  --runs=1 \
  --soak-seconds=5 \
  --output-dir=results/local-v3.0.2-vs-master
```

Reports are written to `results/local-v3.0.2-vs-master/report.md` and `report.json`;
per-invocation worker JSON is under `raw/`. Target workspaces and their own `vendor/`
directories are under `work/local-v3.0.2-vs-master/targets/{base,head}/`.

The exact same `bin/benchmark compare` command is used by the GitHub Actions workflow.

Exit codes:

- `0`: completed; minor timing differences are not treated as failures.
- `1`: a large timing regression was flagged and `--fail-on-regression=1` was passed.
- `2`: an invariant failed, a worker errored, or arguments/installation failed.

Timing regressions are **always flagged** in the report. By default they are
non-blocking; use `--fail-on-regression=1` when you want a release gate. Invariant
failures (leak/soak/scaling/receive checks) and worker errors always fail the run.

## Comparing refs

`--base` and `--head` accept tags, branches, commit SHAs and GitHub pull requests:

```bash
# Two releases
php bin/benchmark compare --base=v3.0.1 --head=v3.0.2

# Release versus branch head
php bin/benchmark compare --base=v3.0.2 --head=master

# master versus a PR head (PR refs are fetched from refs/pull/<n>/head)
php bin/benchmark compare --base=master --head=pr/284 --runs=2 --soak-seconds=15

# Exact commits
php bin/benchmark compare --base=401b3988ecb5d63686ba70226ac2082e0b9c0d78 --head=9f098f57b08d7675f7cf3119f1138872902d33de

# More than two targets (extra targets are compared against base as well)
php bin/benchmark compare --base=v3.0.2 --head=master --extra-target=pr284=pr/284
```

Each target is cloned at the resolved commit into its own workspace and installed with an
isolated `vendor/` via Composer's path repository (no Packagist metadata needed for
unreleased commits). The resolved commit SHA is reported even for branches/tags.

Targets using the v3 constructor (`host, port`) are handled by `V3Adapter`; targets with
`Endpoint` / `getEndpoint()` use `V4Adapter`. Supported refs are v3.0+ and v4 development
refs. Older v2.x refs use a different public API and are not supported.

### Useful options

| Option | Meaning |
| --- | --- |
| `--runs=N` | Number of serial ABBA/BAAB blocks (default 2 → 4 samples per target) |
| `--scenarios=all` or `a,b,c` | Select scenarios |
| `--soak-seconds=N` | `broker_soak` measured window (default 15) |
| `--param=<scenario>.<key>=<value>` | Override any scenario parameter (JSON-parsed) |
| `--skip-broker` | Exclude `broker_soak` (no Docker needed) |
| `--broker-host=`, `--broker-port=` | Use an external MQTT broker instead of Docker |
| `--broker-image=` | Pin a different Mosquitto image (default `eclipse-mosquitto:2.0.18`) |
| `--redis-host=`, `--redis-port=` | Enable Redis repository benchmark |
| `--php=<binary>` | Same PHP binary for every worker (default current `PHP_BINARY`) |
| `--fail-on-regression=0\|1` | Non-zero exit on flagged timing regressions (default 0) |
| `--fail-on-invariant=0\|1` | Non-zero exit on invariant failures (default 1) |

Examples:

```bash
# Fast local loop without the broker:
php bin/benchmark compare --base=v3.0.2 --head=master \
  --scenarios=loop_throughput,pending_queue_scaling,leak_memory,repository

# Smaller pending-queue sizes / more leak batches:
php bin/benchmark compare --base=v3.0.2 --head=master \
  --scenarios=pending_queue_scaling,leak_memory \
  --param=pending_queue_scaling.sizes=[1000,4000] \
  --param=leak_memory.batches=12

# Regression gate enabled:
php bin/benchmark compare --base=v3.0.1 --head=v3.0.2 --runs=2 --fail-on-regression=1
```

## Scenarios and invariants

| Scenario | What it measures | Invariants |
| --- | --- | --- |
| `loop_throughput` | Scripted-transport client loop: QoS 0 publish, QoS 1 publish + PUBACK processing, subscribe/receive, reconnect (disconnect + connect) | all queued inbound messages received; client connected after reconnect |
| `pending_queue_scaling` | QoS 1 publishes with withheld PUBACKs growing the pending queue to 1k / 4k / 16k, then draining acknowledgements. Reports timings and log-log scaling exponents | enqueue and drain exponents <= 1.5 (catches quadratic behaviour; linear ≈ 1.0) |
| `leak_memory` | Repeated batches that each create a fresh client + transport, connect, subscribe, receive, publish QoS 1, process acknowledgements and disconnect. Warmup, `gc_collect_cycles()`, `gc_mem_caches()`, then slope of PHP heap, RSS (`/proc/self/status`) and open FDs (`/proc/self/fd`) | PHP heap slope <= 64 KiB/batch; RSS slope <= 512 KiB/batch; FD delta <= 1 |
| `repository` | QoS 1 publish workload through `MemoryRepository`, `SqliteRepository` (v4+ only; skipped otherwise) and optional `RedisRepository` | at least one repository backend completed |
| `broker_soak` | Continuous QoS 1 publish/subscribe against pinned Mosquitto with bounded in-flight window. Reports end-to-end throughput, drain time, heap/RSS slopes and FD delta | all published messages delivered; heap slope <= 256 KiB/s; RSS slope <= 1 MiB/s; FD delta <= 4; both clients connected at end of window |

Notes:

- The scripted transport is written against the public `PhpMqtt\Client\Contracts\Transport`
  interface and implements a minimal MQTT 3.1.1 broker handshake/acknowledgement state
  machine. It does not touch the library's `tests/` internals.
- All thresholds are invariant/relative thresholds; there are no absolute microsecond
  ceilings for throughput comparisons.
- Unique topic prefixes and client IDs include the run ID, target label and scenario name.
- `broker_soak` starts an `eclipse-mosquitto:2.0.18` container with a random localhost port
  and `config/mosquitto.conf`, records the image digest, and stops the container afterwards.
  The in-flight window prevents broker queue overflow from turning a throughput difference
  into a false message-loss failure.
- For v3 targets `SqliteRepository`/`RedisRepository` do not exist and those metrics show
  as `n/a`; the memory repository workload still runs.

## Reports and thresholds

Each target/scenario runs serially in balanced `ABBA` / `BAAB` blocks (for two targets),
always in a fresh PHP subprocess with the same PHP binary and `-d` flags from
`config/php-benchmark.ini` (`memory_limit=-1`, `opcache.enable_cli=1`, `opcache.jit=0`,
`xdebug.mode=off`, UTC, `E_ALL`). The report includes:

- client requested ref, resolved commit, adapter and client class file path
- PHP version/binary/flags/opcache, extension availability, broker image + digest
- medians, MAD (absolute and relative), min/max and sample count per metric/target
- percent delta and status (`improved`, `ok`, `regression`, `not-evaluated`, `not-comparable`)
- invariant verdicts with run details
- overall status, flagged large regressions, invariant failures and worker errors

Default timing regression thresholds are per metric (25% for throughput/latency metrics,
30% for pending-queue timings and repository timings). They are meant to avoid failing on
shared-runner timing noise; a single flagged run should be confirmed with more `--runs`
before acting.

## Optional PHPBench microbenchmarks

`micro/` is a standalone Composer project (PHPBench is not a dependency of the root
orchestrator or of the library):

```bash
composer install -d micro
php bin/benchmark micro --ref=master --output-dir=results/micro-master
```

The command installs the target into its own workspace, generates a bootstrap that loads
the target autoloader plus the micro project's autoloader, and runs PHPBench (`runner`
configuration, `phpbench.xml` and `phpbench.txt` are written to the output directory).
Use it for focused micro iterations; cross-version comparison is driven by
`bin/benchmark compare`.

When the manual workflow runs with `include_micro=true`, it runs the microbenchmarks for
both refs into the same report directory (`micro-base/`, `micro-head/`), writes a combined
`micro-report.md`, includes those directories/files in the uploaded `benchmark-report-*`
artifact, and appends `micro-report.md` to the job summary.

## Local vs GitHub Actions

The manual workflow `.github/workflows/performance.yml` (`workflow_dispatch`) accepts
`base_ref`, `head_ref`, `runs`, `soak_seconds`, `scenarios`, `php_version`,
`include_micro` and `fail_on_regression`. It:

1. installs the orchestrator in the benchmark repo (the library checkout is never modified),
2. runs `php bin/benchmark compare ...` with the same scripts documented above,
3. when `include_micro` is enabled, runs the PHPBench microbenchmarks for both refs and
   writes `micro-report.md` alongside `micro-base/` and `micro-head/`,
4. uploads the complete report directory as a GitHub Actions artifact for 90 days,
5. appends `report.md` (and `micro-report.md` when present) to the job summary.

Results are intentionally **not committed to the repository**; the GitHub Actions run
artifact is the retained result/history, and `results/` is ignored locally as well.

A weekly scheduled run executes a short smoke comparison (`runs=1`, `soak_seconds=5`,
`fail_on_regression` off) to catch bitrot in the PHP, Composer, Docker and tooling layers.
It is a separate repository workflow and is not a required gate for the library.

## Release checklist step

Run a previous-release vs release-candidate comparison before tagging a new library
release. The concrete commands and acceptance criteria are in
[`docs/release-checklist.md`](docs/release-checklist.md). Summary:

```bash
php bin/benchmark compare \
  --base=v3.0.2 \
  --head=<release-candidate-ref> \
  --runs=2 \
  --soak-seconds=30
```

Attach `report.md` to the release notes or release tracking PR and investigate any
invariant failure or large flagged regression before publishing. Publish the release
candidate on a branch/tag or use its exact commit SHA; PR refs also work.

## Future enhancement

GitHub Pages trend charts can be added later by collecting `report.json` files from
downloaded GitHub Actions artifacts; the report schema already carries per-metric medians,
spread, targets/commits, environment metadata and invariants.
