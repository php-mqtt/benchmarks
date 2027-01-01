# php-mqtt/client benchmark comparison: base (v3.0.2 @ 401b3988ecb5) vs head (master @ 9f098f57b08d)

**Overall status:** `regression` — generated 2027-01-01T20:53:25+00:00.

## Summary

### Large performance regressions

- `loop_throughput` / `head` / `publish_qos0_ops_per_sec`: 556,629 → 352,151 (-36.7%, threshold 25%).
- `loop_throughput` / `head` / `publish_qos1_ops_per_sec`: 184,163 → 94,688 (-48.6%, threshold 25%).
- `loop_throughput` / `head` / `receive_msgs_per_sec`: 180,205 → 117,843 (-34.6%, threshold 25%).
- `loop_throughput` / `head` / `reconnect_cycles_per_sec`: 172,947 → 44,130 (-74.5%, threshold 25%).
- `pending_queue_scaling` / `head` / `enqueue_ms_1000`: 3.36 → 8.54 (+153.9%, threshold 30%).
- `pending_queue_scaling` / `head` / `drain_ms_1000`: 1.59 → 2.08 (+30.8%, threshold 30%).
- `pending_queue_scaling` / `head` / `enqueue_ms_4000`: 12.82 → 32.41 (+152.9%, threshold 30%).
- `pending_queue_scaling` / `head` / `enqueue_ms_16000`: 49.33 → 130.38 (+164.3%, threshold 30%).
- `repository` / `head` / `memory_publish_qos1_ops_per_sec`: 209,896 → 83,627 (-60.2%, threshold 30%).
- `broker_soak` / `head` / `messages_per_sec`: 44,219 → 30,812 (-30.3%, threshold 25%).

## Environment

| Item | Value |
| --- | --- |
| Run ID | `20270101-205100-0c955c` |
| Started / finished | 2027-01-01T20:51:00+00:00 / 2027-01-01T20:53:25+00:00 (145.8s) |
| PHP | 8.6.1 (`/usr/bin/php8.6`) |
| PHP ini flags | `memory_limit=-1 opcache.enable_cli=1 opcache.jit=0 xdebug.mode=off date.timezone=UTC display_errors=stderr error_reporting=E_ALL` |
| opcache / xdebug | opcache.enable_cli=1, xdebug.mode=n/a, memory_limit=-1 |
| Extensions | pdo_sqlite=yes, redis=yes |
| Broker | docker (127.0.0.1:32768), image `eclipse-mosquitto:2.0.18`, digest `eclipse-mosquitto@sha256:d12c8f80dfc65b768bb9acecc7ef182b976f71fb681640b66358e5e0cf94e9e9` |
| Ordering | serial ABBA / BAAB serial blocks over 2 block(s) |
| Regression flag threshold | per-metric, see tables (default 25–30%); invariant failures always fail |

## Targets

| Label | Requested ref | Commit | Adapter | Client class file |
| --- | --- | --- | --- | --- |
| base | `v3.0.2` | `401b3988ecb5d63686ba70226ac2082e0b9c0d78` | V3Adapter | `/home/runner/work/benchmarks/benchmarks/work/20270101-205057-53197821098/targets/base/vendor/php-mqtt/client/src/Mqtt3Client.php` |
| head | `master` | `9f098f57b08d7675f7cf3119f1138872902d33de` | V4Adapter | `/home/runner/work/benchmarks/benchmarks/work/20270101-205057-53197821098/targets/head/vendor/php-mqtt/client/src/Mqtt3Client.php` |

## loop_throughput

Client-loop throughput with a deterministic scripted transport (publish QoS 0/1, subscribe/receive, reconnect).

| Metric | Unit | base median (spread) | head median (spread) | Δ head vs base | Status |
| --- | --- | ---: | ---: | ---: | --- |
| `publish_qos0_ops_per_sec` | ops/s | 556,629 (MAD 7,818 (1.4% rel), n=4) | 352,151 (MAD 7,130 (2.0% rel), n=4) | **-36.74%** | **REGRESSION** |
| `publish_qos1_ops_per_sec` | ops/s | 184,163 (MAD 2,666 (1.4% rel), n=4) | 94,688 (MAD 575.78 (0.6% rel), n=4) | **-48.58%** | **REGRESSION** |
| `receive_msgs_per_sec` | msg/s | 180,205 (MAD 2,523 (1.4% rel), n=4) | 117,843 (MAD 792.24 (0.7% rel), n=4) | **-34.61%** | **REGRESSION** |
| `reconnect_cycles_per_sec` | cycles/s | 172,947 (MAD 889.65 (0.5% rel), n=4) | 44,130 (MAD 102.52 (0.2% rel), n=4) | **-74.48%** | **REGRESSION** |

### Invariants

| Target | Invariant | Result | Details |
| --- | --- | --- | --- |
| base | `worker_completed` | PASS | 4/4 runs passed — Worker completed in 0.09s. |
| base | `receive_all_messages` | PASS | 4/4 runs passed — Expected 2000 inbound messages, received 2000. |
| base | `connected_after_reconnect` | PASS | 4/4 runs passed — Client reports connected after reconnect cycles. |
| head | `worker_completed` | PASS | 4/4 runs passed — Worker completed in 0.15s. |
| head | `receive_all_messages` | PASS | 4/4 runs passed — Expected 2000 inbound messages, received 2000. |
| head | `connected_after_reconnect` | PASS | 4/4 runs passed — Client reports connected after reconnect cycles. |

## pending_queue_scaling

Pending outgoing queue scaling (default 1k / 4k / 16k QoS 1 publishes with withheld PUBACKs) to catch quadratic behaviour.

| Metric | Unit | base median (spread) | head median (spread) | Δ head vs base | Status |
| --- | --- | ---: | ---: | ---: | --- |
| `enqueue_ms_1000` | ms | 3.36 (MAD 0.3362 (10.0% rel), n=4) | 8.54 (MAD 0.1109 (1.3% rel), n=4) | **+153.93%** | **REGRESSION** |
| `drain_ms_1000` | ms | 1.59 (MAD 0.0154 (1.0% rel), n=4) | 2.08 (MAD 0.1329 (6.4% rel), n=4) | **+30.85%** | **REGRESSION** |
| `enqueue_ms_4000` | ms | 12.82 (MAD 0.2580 (2.0% rel), n=4) | 32.41 (MAD 0.0914 (0.3% rel), n=4) | **+152.88%** | **REGRESSION** |
| `drain_ms_4000` | ms | 7.14 (MAD 0.1027 (1.4% rel), n=4) | 8.21 (MAD 0.1003 (1.2% rel), n=4) | +14.89% | ok |
| `enqueue_ms_16000` | ms | 49.33 (MAD 0.2335 (0.5% rel), n=4) | 130.38 (MAD 0.5903 (0.5% rel), n=4) | **+164.29%** | **REGRESSION** |
| `drain_ms_16000` | ms | 35.14 (MAD 0.1312 (0.4% rel), n=4) | 41.86 (MAD 0.0642 (0.2% rel), n=4) | +19.11% | ok |
| `enqueue_scaling_exponent` | exponent | 0.9741 (MAD 0.0364 (3.7% rel), n=4) | 0.9840 (MAD 0.0031 (0.3% rel), n=4) | +1.01% | ok |
| `drain_scaling_exponent` | exponent | 1.12 (MAD 0.0036 (0.3% rel), n=4) | 1.09 (MAD 0.0270 (2.5% rel), n=4) | -2.58% | ok |

### Invariants

| Target | Invariant | Result | Details |
| --- | --- | --- | --- |
| base | `worker_completed` | PASS | 4/4 runs passed — Worker completed in 0.18s. |
| base | `pending_enqueue_scaling_near_linear` | PASS | 4/4 runs passed — Enqueue log-log exponent 1.009 (threshold <= 1.50). |
| base | `pending_drain_scaling_near_linear` | PASS | 4/4 runs passed — Drain log-log exponent 1.119 (threshold <= 1.50). |
| head | `worker_completed` | PASS | 4/4 runs passed — Worker completed in 0.31s. |
| head | `pending_enqueue_scaling_near_linear` | PASS | 4/4 runs passed — Enqueue log-log exponent 0.865 (threshold <= 1.50). |
| head | `pending_drain_scaling_near_linear` | PASS | 4/4 runs passed — Drain log-log exponent 1.065 (threshold <= 1.50). |

## leak_memory

Repeated-batch memory / RSS / file-descriptor leak check with warmup, gc_collect_cycles() and per-batch slopes.

| Metric | Unit | base median (spread) | head median (spread) | Δ head vs base | Status |
| --- | --- | ---: | ---: | ---: | --- |
| `memory_slope_bytes_per_batch` | bytes/batch | 435.33 (MAD 0 (0.0% rel), n=4) | 435.33 (MAD 0 (0.0% rel), n=4) | +0.00% | ok |
| `rss_slope_bytes_per_batch` | bytes/batch | 365,982 (MAD 7,729 (2.1% rel), n=4) | 2,389 (MAD 0 (0.0% rel), n=4) | -99.35% | ok |
| `fd_slope_per_batch` | fds/batch | 0 (MAD 0 (n/a), n=4) | 0 (MAD 0 (n/a), n=4) | n/a | ok |
| `memory_bytes_after_warmup` | bytes | 682,272 (MAD 0 (0.0% rel), n=4) | 765,096 (MAD 0 (0.0% rel), n=4) | +12.14% | ok |
| `rss_bytes_after_warmup` | bytes | 75,784,192 (MAD 210,944 (0.3% rel), n=4) | 77,912,064 (MAD 131,072 (0.2% rel), n=4) | +2.81% | ok |
| `fd_after_warmup` | fds | 10.00 (MAD 0 (0.0% rel), n=4) | 10.00 (MAD 0 (0.0% rel), n=4) | +0.00% | ok |
| `peak_memory_bytes` | bytes | 2,097,152 (MAD 0 (0.0% rel), n=4) | 2,097,152 (MAD 0 (0.0% rel), n=4) | +0.00% | ok |

### Invariants

| Target | Invariant | Result | Details |
| --- | --- | --- | --- |
| base | `worker_completed` | PASS | 4/4 runs passed — Worker completed in 0.09s. |
| base | `memory_slope_stable` | PASS | 4/4 runs passed — PHP heap slope 435.3 bytes/batch (threshold <= 65536). |
| base | `rss_slope_stable` | PASS | 4/4 runs passed — RSS slope 358887.6 bytes/batch (threshold <= 524288). |
| base | `fd_stable` | PASS | 4/4 runs passed — Open file descriptors delta 0 over 8 batches (threshold <= 1). |
| head | `worker_completed` | PASS | 4/4 runs passed — Worker completed in 0.13s. |
| head | `memory_slope_stable` | PASS | 4/4 runs passed — PHP heap slope 435.3 bytes/batch (threshold <= 65536). |
| head | `rss_slope_stable` | PASS | 4/4 runs passed — RSS slope 2389.3 bytes/batch (threshold <= 524288). |
| head | `fd_stable` | PASS | 4/4 runs passed — Open file descriptors delta 0 over 8 batches (threshold <= 1). |

## repository

Repository benchmarks: MemoryRepository, SqliteRepository (v4+) and optional RedisRepository via public client publish QoS 1 workload.

| Metric | Unit | base median (spread) | head median (spread) | Δ head vs base | Status |
| --- | --- | ---: | ---: | ---: | --- |
| `memory_publish_qos1_ops_per_sec` | ops/s | 209,896 (MAD 1,020 (0.5% rel), n=4) | 83,627 (MAD 9,319 (11.1% rel), n=4) | **-60.16%** | **REGRESSION** |
| `sqlite_publish_qos1_ops_per_sec` | ops/s | n/a | 1,929 (MAD 179.45 (9.3% rel), n=4) | n/a | ok |
| `redis_publish_qos1_ops_per_sec` | ops/s | n/a | n/a | n/a | ok |

### Invariants

| Target | Invariant | Result | Details |
| --- | --- | --- | --- |
| base | `worker_completed` | PASS | 4/4 runs passed — Worker completed in 0.07s. |
| base | `repository_workloads_completed` | PASS | 4/4 runs passed — 1 repository backend(s) completed the workload. |
| head | `worker_completed` | PASS | 4/4 runs passed — Worker completed in 0.81s. |
| head | `repository_workloads_completed` | PASS | 4/4 runs passed — 2 repository backend(s) completed the workload. |

## broker_soak

Continuous QoS 1 publish/subscribe throughput soak against a real pinned Mosquitto broker with memory/RSS/FD stability invariants.

| Metric | Unit | base median (spread) | head median (spread) | Δ head vs base | Status |
| --- | --- | ---: | ---: | ---: | --- |
| `messages_per_sec` | msg/s | 44,219 (MAD 173.65 (0.4% rel), n=4) | 30,812 (MAD 24.34 (0.1% rel), n=4) | **-30.32%** | **REGRESSION** |
| `published_messages` | messages | 663,299 (MAD 2,603 (0.4% rel), n=4) | 462,180 (MAD 360.50 (0.1% rel), n=4) | -30.32% | ok |
| `received_messages` | messages | 663,299 (MAD 2,603 (0.4% rel), n=4) | 462,180 (MAD 360.50 (0.1% rel), n=4) | -30.32% | ok |
| `soak_memory_slope_bytes_per_sec` | bytes/s | 629.95 (MAD 336.47 (53.4% rel), n=4) | 552.06 (MAD 47.38 (8.6% rel), n=4) | -12.36% | ok |
| `soak_rss_slope_bytes_per_sec` | bytes/s | 338.47 (MAD 147.16 (43.5% rel), n=4) | 82.78 (MAD 2.343e-4 (0.0% rel), n=4) | -75.54% | ok |
| `soak_fd_max_delta` | fds | 0 (MAD 0 (n/a), n=4) | 0 (MAD 0 (n/a), n=4) | n/a | ok |
| `drain_seconds` | s | 0.0187 (MAD 2.846e-4 (1.5% rel), n=4) | 0.0150 (MAD 3.807e-4 (2.5% rel), n=4) | -19.64% | ok |

### Invariants

| Target | Invariant | Result | Details |
| --- | --- | --- | --- |
| base | `worker_completed` | PASS | 4/4 runs passed — Worker completed in 16.22s. |
| base | `soak_all_messages_delivered` | PASS | 4/4 runs passed — Published 666826 QoS 1 messages, subscriber received 666826. |
| base | `soak_php_memory_stable` | PASS | 4/4 runs passed — PHP heap slope 2858.4 bytes/s (threshold <= 262144). |
| base | `soak_rss_stable` | PASS | 4/4 runs passed — RSS slope 377.1 bytes/s (threshold <= 1048576). |
| base | `soak_fd_stable` | PASS | 4/4 runs passed — Open FD delta 0 during soak (threshold <= 4). |
| base | `soak_connected_at_window_end` | PASS | 4/4 runs passed — Publisher and subscriber were connected at the end of the measured window. |
| head | `worker_completed` | PASS | 4/4 runs passed — Worker completed in 16.21s. |
| head | `soak_all_messages_delivered` | PASS | 4/4 runs passed — Published 461480 QoS 1 messages, subscriber received 461480. |
| head | `soak_php_memory_stable` | PASS | 4/4 runs passed — PHP heap slope 549.7 bytes/s (threshold <= 262144). |
| head | `soak_rss_stable` | PASS | 4/4 runs passed — RSS slope 82.8 bytes/s (threshold <= 1048576). |
| head | `soak_fd_stable` | PASS | 4/4 runs passed — Open FD delta 0 during soak (threshold <= 4). |
| head | `soak_connected_at_window_end` | PASS | 4/4 runs passed — Publisher and subscriber were connected at the end of the measured window. |

## Notes

- Results are produced from separate PHP subprocesses per target/scenario; two client versions are never loaded in one process.
- Raw per-run worker JSON files live next to this report in `raw/`; the full machine-readable aggregate is `report.json`.
- Timing comparisons use medians over serial ABBA/BAAB blocks. Flags are based on relative thresholds, never absolute time ceilings.
- Invariant failures (leak/soak/scaling/receive checks) and worker errors always fail the comparison run; timing regressions are flagged and fail only when `--fail-on-regression=1` is enabled.
