# php-mqtt/client benchmark comparison: base (v3.0.2 @ 401b3988ecb5) vs head (master @ 9f098f57b08d)

**Overall status:** `regression` — generated 2027-01-01T20:32:12+00:00.

## Summary

### Large performance regressions

- `loop_throughput` / `head` / `publish_qos0_ops_per_sec`: 633,119 → 394,307 (-37.7%, threshold 25%).
- `loop_throughput` / `head` / `publish_qos1_ops_per_sec`: 221,709 → 105,925 (-52.2%, threshold 25%).
- `loop_throughput` / `head` / `receive_msgs_per_sec`: 191,440 → 127,927 (-33.2%, threshold 25%).
- `loop_throughput` / `head` / `reconnect_cycles_per_sec`: 205,485 → 39,292 (-80.9%, threshold 25%).
- `pending_queue_scaling` / `head` / `enqueue_ms_1000`: 2.99 → 8.25 (+176.4%, threshold 30%).
- `pending_queue_scaling` / `head` / `enqueue_ms_4000`: 11.68 → 28.33 (+142.4%, threshold 30%).
- `pending_queue_scaling` / `head` / `enqueue_ms_16000`: 44.28 → 111.71 (+152.3%, threshold 30%).
- `repository` / `head` / `memory_publish_qos1_ops_per_sec`: 254,556 → 118,233 (-53.6%, threshold 30%).
- `broker_soak` / `head` / `messages_per_sec`: 79,411 → 47,632 (-40.0%, threshold 25%).

## Environment

| Item | Value |
| --- | --- |
| Run ID | `20270101-203146-d47118` |
| Started / finished | 2027-01-01T20:31:46+00:00 / 2027-01-01T20:32:12+00:00 (26.1s) |
| PHP | 8.4.29 (`/usr/bin/php8.4`) |
| PHP ini flags | `memory_limit=-1 opcache.enable_cli=1 opcache.jit=0 xdebug.mode=off date.timezone=UTC display_errors=stderr error_reporting=E_ALL` |
| opcache / xdebug | opcache.enable_cli=1, xdebug.mode=n/a, memory_limit=-1 |
| Extensions | pdo_sqlite=yes, redis=yes |
| Broker | docker (127.0.0.1:32768), image `eclipse-mosquitto:2.0.18`, digest `eclipse-mosquitto@sha256:d12c8f80dfc65b768bb9acecc7ef182b976f71fb681640b66358e5e0cf94e9e9` |
| Ordering | serial ABBA serial blocks over 1 block(s) |
| Regression flag threshold | per-metric, see tables (default 25–30%); invariant failures always fail |

## Targets

| Label | Requested ref | Commit | Adapter | Client class file |
| --- | --- | --- | --- | --- |
| base | `v3.0.2` | `401b3988ecb5d63686ba70226ac2082e0b9c0d78` | V3Adapter | `/home/runner/work/benchmarks/benchmarks/work/20270101-203146-53195479181/targets/base/vendor/php-mqtt/client/src/Mqtt3Client.php` |
| head | `master` | `9f098f57b08d7675f7cf3119f1138872902d33de` | V4Adapter | `/home/runner/work/benchmarks/benchmarks/work/20270101-203146-53195479181/targets/head/vendor/php-mqtt/client/src/Mqtt3Client.php` |

## loop_throughput

Client-loop throughput with a deterministic scripted transport (publish QoS 0/1, subscribe/receive, reconnect).

| Metric | Unit | base median (spread) | head median (spread) | Δ head vs base | Status |
| --- | --- | ---: | ---: | ---: | --- |
| `publish_qos0_ops_per_sec` | ops/s | 633,119 (MAD 99,211 (15.7% rel), n=2) | 394,307 (MAD 53,352 (13.5% rel), n=2) | **-37.72%** | **REGRESSION** |
| `publish_qos1_ops_per_sec` | ops/s | 221,709 (MAD 1,889 (0.9% rel), n=2) | 105,925 (MAD 7,428 (7.0% rel), n=2) | **-52.22%** | **REGRESSION** |
| `receive_msgs_per_sec` | msg/s | 191,440 (MAD 1,283 (0.7% rel), n=2) | 127,927 (MAD 353.12 (0.3% rel), n=2) | **-33.18%** | **REGRESSION** |
| `reconnect_cycles_per_sec` | cycles/s | 205,485 (MAD 5,041 (2.5% rel), n=2) | 39,292 (MAD 434.31 (1.1% rel), n=2) | **-80.88%** | **REGRESSION** |

### Invariants

| Target | Invariant | Result | Details |
| --- | --- | --- | --- |
| base | `worker_completed` | PASS | 2/2 runs passed — Worker completed in 0.07s. |
| base | `receive_all_messages` | PASS | 2/2 runs passed — Expected 2000 inbound messages, received 2000. |
| base | `connected_after_reconnect` | PASS | 2/2 runs passed — Client reports connected after reconnect cycles. |
| head | `worker_completed` | PASS | 2/2 runs passed — Worker completed in 0.10s. |
| head | `receive_all_messages` | PASS | 2/2 runs passed — Expected 2000 inbound messages, received 2000. |
| head | `connected_after_reconnect` | PASS | 2/2 runs passed — Client reports connected after reconnect cycles. |

## pending_queue_scaling

Pending outgoing queue scaling (default 1k / 4k / 16k QoS 1 publishes with withheld PUBACKs) to catch quadratic behaviour.

| Metric | Unit | base median (spread) | head median (spread) | Δ head vs base | Status |
| --- | --- | ---: | ---: | ---: | --- |
| `enqueue_ms_1000` | ms | 2.99 (MAD 0.3841 (12.9% rel), n=2) | 8.25 (MAD 1.32 (16.0% rel), n=2) | **+176.43%** | **REGRESSION** |
| `drain_ms_1000` | ms | 1.58 (MAD 0.3950 (25.0% rel), n=2) | 1.81 (MAD 0.3198 (17.7% rel), n=2) | +14.16% | ok |
| `enqueue_ms_4000` | ms | 11.68 (MAD 0.6101 (5.2% rel), n=2) | 28.33 (MAD 1.14 (4.0% rel), n=2) | **+142.43%** | **REGRESSION** |
| `drain_ms_4000` | ms | 5.57 (MAD 0.2808 (5.0% rel), n=2) | 6.36 (MAD 0.0062 (0.1% rel), n=2) | +14.13% | ok |
| `enqueue_ms_16000` | ms | 44.28 (MAD 0.9350 (2.1% rel), n=2) | 111.71 (MAD 1.48 (1.3% rel), n=2) | **+152.31%** | **REGRESSION** |
| `drain_ms_16000` | ms | 29.33 (MAD 0.7826 (2.7% rel), n=2) | 33.10 (MAD 0.1111 (0.3% rel), n=2) | +12.87% | ok |
| `enqueue_scaling_exponent` | exponent | 0.9755 (MAD 0.0543 (5.6% rel), n=2) | 0.9442 (MAD 0.0534 (5.7% rel), n=2) | -3.20% | ok |
| `drain_scaling_exponent` | exponent | 1.06 (MAD 0.1017 (9.5% rel), n=2) | 1.05 (MAD 0.0634 (6.0% rel), n=2) | -0.92% | ok |

### Invariants

| Target | Invariant | Result | Details |
| --- | --- | --- | --- |
| base | `worker_completed` | PASS | 2/2 runs passed — Worker completed in 0.14s. |
| base | `pending_enqueue_scaling_near_linear` | PASS | 2/2 runs passed — Enqueue log-log exponent 1.030 (threshold <= 1.50). |
| base | `pending_drain_scaling_near_linear` | PASS | 2/2 runs passed — Drain log-log exponent 1.166 (threshold <= 1.50). |
| head | `worker_completed` | PASS | 2/2 runs passed — Worker completed in 0.24s. |
| head | `pending_enqueue_scaling_near_linear` | PASS | 2/2 runs passed — Enqueue log-log exponent 0.998 (threshold <= 1.50). |
| head | `pending_drain_scaling_near_linear` | PASS | 2/2 runs passed — Drain log-log exponent 1.118 (threshold <= 1.50). |

## leak_memory

Repeated-batch memory / RSS / file-descriptor leak check with warmup, gc_collect_cycles() and per-batch slopes.

| Metric | Unit | base median (spread) | head median (spread) | Δ head vs base | Status |
| --- | --- | ---: | ---: | ---: | --- |
| `memory_slope_bytes_per_batch` | bytes/batch | 435.33 (MAD 0 (0.0% rel), n=2) | 435.33 (MAD 0 (0.0% rel), n=2) | +0.00% | ok |
| `rss_slope_bytes_per_batch` | bytes/batch | 315,124 (MAD 20,748 (6.6% rel), n=2) | 1,073 (MAD 0 (0.0% rel), n=2) | -99.66% | ok |
| `fd_slope_per_batch` | fds/batch | 0 (MAD 0 (n/a), n=2) | 0 (MAD 0 (n/a), n=2) | n/a | ok |
| `memory_bytes_after_warmup` | bytes | 607,624 (MAD 0 (0.0% rel), n=2) | 690,008 (MAD 0 (0.0% rel), n=2) | +13.56% | ok |
| `rss_bytes_after_warmup` | bytes | 72,409,088 (MAD 61,440 (0.1% rel), n=2) | 74,651,648 (MAD 202,752 (0.3% rel), n=2) | +3.10% | ok |
| `fd_after_warmup` | fds | 10.00 (MAD 0 (0.0% rel), n=2) | 10.00 (MAD 0 (0.0% rel), n=2) | +0.00% | ok |
| `peak_memory_bytes` | bytes | 2,097,152 (MAD 0 (0.0% rel), n=2) | 2,097,152 (MAD 0 (0.0% rel), n=2) | +0.00% | ok |

### Invariants

| Target | Invariant | Result | Details |
| --- | --- | --- | --- |
| base | `worker_completed` | PASS | 2/2 runs passed — Worker completed in 0.07s. |
| base | `memory_slope_stable` | PASS | 2/2 runs passed — PHP heap slope 435.3 bytes/batch (threshold <= 65536). |
| base | `rss_slope_stable` | PASS | 2/2 runs passed — RSS slope 335872.0 bytes/batch (threshold <= 524288). |
| base | `fd_stable` | PASS | 2/2 runs passed — Open file descriptors delta 0 over 8 batches (threshold <= 1). |
| head | `worker_completed` | PASS | 2/2 runs passed — Worker completed in 0.10s. |
| head | `memory_slope_stable` | PASS | 2/2 runs passed — PHP heap slope 435.3 bytes/batch (threshold <= 65536). |
| head | `rss_slope_stable` | PASS | 2/2 runs passed — RSS slope 1072.8 bytes/batch (threshold <= 524288). |
| head | `fd_stable` | PASS | 2/2 runs passed — Open file descriptors delta 0 over 8 batches (threshold <= 1). |

## repository

Repository benchmarks: MemoryRepository, SqliteRepository (v4+) and optional RedisRepository via public client publish QoS 1 workload.

| Metric | Unit | base median (spread) | head median (spread) | Δ head vs base | Status |
| --- | --- | ---: | ---: | ---: | --- |
| `memory_publish_qos1_ops_per_sec` | ops/s | 254,556 (MAD 5,392 (2.1% rel), n=2) | 118,233 (MAD 804.70 (0.7% rel), n=2) | **-53.55%** | **REGRESSION** |
| `sqlite_publish_qos1_ops_per_sec` | ops/s | n/a | 9,574 (MAD 65.38 (0.7% rel), n=2) | n/a | ok |
| `redis_publish_qos1_ops_per_sec` | ops/s | n/a | n/a | n/a | ok |

### Invariants

| Target | Invariant | Result | Details |
| --- | --- | --- | --- |
| base | `worker_completed` | PASS | 2/2 runs passed — Worker completed in 0.05s. |
| base | `repository_workloads_completed` | PASS | 2/2 runs passed — 1 repository backend(s) completed the workload. |
| head | `worker_completed` | PASS | 2/2 runs passed — Worker completed in 0.17s. |
| head | `repository_workloads_completed` | PASS | 2/2 runs passed — 2 repository backend(s) completed the workload. |

## broker_soak

Continuous QoS 1 publish/subscribe throughput soak against a real pinned Mosquitto broker with memory/RSS/FD stability invariants.

| Metric | Unit | base median (spread) | head median (spread) | Δ head vs base | Status |
| --- | --- | ---: | ---: | ---: | --- |
| `messages_per_sec` | msg/s | 79,411 (MAD 358.95 (0.5% rel), n=2) | 47,632 (MAD 170.03 (0.4% rel), n=2) | **-40.02%** | **REGRESSION** |
| `published_messages` | messages | 238,243 (MAD 1,076 (0.5% rel), n=2) | 142,910 (MAD 510.00 (0.4% rel), n=2) | -40.02% | ok |
| `received_messages` | messages | 238,243 (MAD 1,076 (0.5% rel), n=2) | 142,910 (MAD 510.00 (0.4% rel), n=2) | -40.02% | ok |
| `soak_memory_slope_bytes_per_sec` | bytes/s | 3,310 (MAD 313.41 (9.5% rel), n=2) | 793.73 (MAD 0.0432 (0.0% rel), n=2) | -76.02% | ok |
| `soak_rss_slope_bytes_per_sec` | bytes/s | 2,168 (MAD 0.0191 (0.0% rel), n=2) | 1,084 (MAD 6.092e-4 (0.0% rel), n=2) | -50.00% | ok |
| `soak_fd_max_delta` | fds | 0 (MAD 0 (n/a), n=2) | 0 (MAD 0 (n/a), n=2) | n/a | ok |
| `drain_seconds` | s | 0.0142 (MAD 3.671e-5 (0.3% rel), n=2) | 0.0132 (MAD 5.509e-4 (4.2% rel), n=2) | -7.45% | ok |

### Invariants

| Target | Invariant | Result | Details |
| --- | --- | --- | --- |
| base | `worker_completed` | PASS | 2/2 runs passed — Worker completed in 4.19s. |
| base | `soak_all_messages_delivered` | PASS | 2/2 runs passed — Published 237167 QoS 1 messages, subscriber received 237167. |
| base | `soak_php_memory_stable` | PASS | 2/2 runs passed — PHP heap slope 3623.0 bytes/s (threshold <= 262144). |
| base | `soak_rss_stable` | PASS | 2/2 runs passed — RSS slope 2168.5 bytes/s (threshold <= 1048576). |
| base | `soak_fd_stable` | PASS | 2/2 runs passed — Open FD delta 0 during soak (threshold <= 4). |
| base | `soak_connected_at_window_end` | PASS | 2/2 runs passed — Publisher and subscriber were connected at the end of the measured window. |
| head | `worker_completed` | PASS | 2/2 runs passed — Worker completed in 4.19s. |
| head | `soak_all_messages_delivered` | PASS | 2/2 runs passed — Published 142400 QoS 1 messages, subscriber received 142400. |
| head | `soak_php_memory_stable` | PASS | 2/2 runs passed — PHP heap slope 793.7 bytes/s (threshold <= 262144). |
| head | `soak_rss_stable` | PASS | 2/2 runs passed — RSS slope 1084.1 bytes/s (threshold <= 1048576). |
| head | `soak_fd_stable` | PASS | 2/2 runs passed — Open FD delta 0 during soak (threshold <= 4). |
| head | `soak_connected_at_window_end` | PASS | 2/2 runs passed — Publisher and subscriber were connected at the end of the measured window. |

## Notes

- Results are produced from separate PHP subprocesses per target/scenario; two client versions are never loaded in one process.
- Raw per-run worker JSON files live next to this report in `raw/`; the full machine-readable aggregate is `report.json`.
- Timing comparisons use medians over serial ABBA/BAAB blocks. Flags are based on relative thresholds, never absolute time ceilings.
- Invariant failures (leak/soak/scaling/receive checks) and worker errors always fail the comparison run; timing regressions are flagged and fail only when `--fail-on-regression=1` is enabled.
