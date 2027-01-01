# Release checklist: benchmark comparison

Use this step before tagging a new `php-mqtt/client` release. The benchmark repository is
separate from the library, so no library dependency or required CI change is involved.

1. Identify the previous release tag (`PREVIOUS`, for example `v3.0.2`) and the release
   candidate ref (`CANDIDATE`, for example `release/v3.1.0`, `v3.1.0`, `master`, a commit
   SHA, or `pr/<number>`).

2. From a checkout of this benchmark repository, install the orchestrator and run:

   ```bash
   composer install
   php bin/benchmark compare \
     --base="$PREVIOUS" \
     --head="$CANDIDATE" \
     --runs=2 \
     --soak-seconds=30 \
     --output-dir="results/release-$CANDIDATE"
   ```

   For a lower-cost pre-check, add `--scenarios=loop_throughput,pending_queue_scaling,leak_memory,repository --skip-broker`.
   To run the same comparison from GitHub Actions, dispatch the `Performance comparison`
   workflow with `base_ref=$PREVIOUS`, `head_ref=$CANDIDATE`, `runs=2`,
   `soak_seconds=30`, and optionally `fail_on_regression=true` once the flag behaviour is
   understood.

3. Review `report.md` / `report.json`:
   - **Required:** all invariants `PASS` and no worker errors. In particular:
     - `leak_memory`: `memory_slope_stable`, `rss_slope_stable`, `fd_stable`
     - `broker_soak`: `soak_all_messages_delivered`, `soak_php_memory_stable`,
       `soak_rss_stable`, `soak_fd_stable`, `soak_connected_at_window_end`
     - `pending_queue_scaling`: enqueue/drain exponents <= 1.5 (no quadratic behaviour)
     - `loop_throughput`: all inbound messages received and reconnect connectivity
   - **Investigate flagged large regressions:** any `REGRESSION` status above the metric
     threshold (throughput/latency 25%, queue/repository timings 30%). Re-run with a
     larger `--runs` to distinguish real regressions from shared-runner noise. Confirm
     improvements and regressions on the same runner/settings; do not compare against
     results from an older environment.
   - Confirm the targets table shows the expected commits and adapters (`V3Adapter` for
     v3 refs, `V4Adapter` for v4 refs) and that PHP/broker versions match between targets.

4. If a regression is confirmed and accepted (for example a deliberate feature trade-off),
   record the reason in the release notes alongside the benchmark report. Otherwise fix
   or defer the candidate before publishing.

5. Attach or link `report.md` from the release notes / release tracking PR and archive the
   GitHub Actions artifact. Workflow results are retained as GitHub Actions artifacts; local
   runs remain in the ignored `results/` directory.

6. Optionally run the microbenchmarks for the candidate:

   ```bash
   composer install -d micro
   php bin/benchmark micro --ref="$CANDIDATE"
   ```

   Microbenchmarks are supplementary and should be compared on the same host/configuration.
   Dispatching the workflow with `include_micro=true` includes both refs' PHPBench output
   and `micro-report.md` in the same benchmark artifact.

The weekly scheduled smoke run is not a release gate; it exists only to detect tooling or
environment bitrot between releases.
