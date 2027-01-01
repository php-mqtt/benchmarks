<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Scenario;

use PhpMqtt\Benchmarks\Transport\ScriptedTransport;

/**
 * Deterministic client-loop throughput benchmark using the scripted in-memory transport.
 *
 * Measures publishing (QoS 0 and QoS 1 with acknowledgement processing), inbound
 * subscribe/receive processing and explicit reconnect cycles (disconnect + connect).
 */
final class LoopThroughputScenario implements ScenarioInterface
{
    public function name(): string
    {
        return 'loop_throughput';
    }

    public function description(): string
    {
        return 'Client-loop throughput with a deterministic scripted transport (publish QoS 0/1, subscribe/receive, reconnect).';
    }

    public function metricDefinitions(): array
    {
        return [
            'publish_qos0_ops_per_sec' => new MetricDefinition('publish_qos0_ops_per_sec', 'ops/s', true, 0.25, 'Publish QoS 0'),
            'publish_qos1_ops_per_sec' => new MetricDefinition('publish_qos1_ops_per_sec', 'ops/s', true, 0.25, 'Publish QoS 1 + PUBACK processing'),
            'receive_msgs_per_sec' => new MetricDefinition('receive_msgs_per_sec', 'msg/s', true, 0.25, 'Subscribe/receive QoS 0'),
            'reconnect_cycles_per_sec' => new MetricDefinition('reconnect_cycles_per_sec', 'cycles/s', true, 0.25, 'Reconnect (disconnect + connect)'),
        ];
    }

    public function defaultParameters(): array
    {
        return [
            'publish_qos0_count' => 2000,
            'publish_qos1_count' => 2000,
            'receive_count' => 2000,
            'reconnect_count' => 100,
            'payload_bytes' => 64,
            'topic_prefix' => 'benchmarks/loop',
        ];
    }

    public function run(ScenarioContext $context): ScenarioResult
    {
        $adapter        = $context->adapter;
        $publishQos0    = max(1, $context->intParameter('publish_qos0_count', 2000));
        $publishQos1    = max(1, $context->intParameter('publish_qos1_count', 2000));
        $receiveCount   = max(1, $context->intParameter('receive_count', 2000));
        $reconnectCount = max(1, $context->intParameter('reconnect_count', 100));
        $payloadBytes   = max(1, $context->intParameter('payload_bytes', 64));
        $topicPrefix    = trim($context->stringParameter('topic_prefix', 'benchmarks/loop'), '/');
        $payload        = str_repeat('x', $payloadBytes);

        $transport = new ScriptedTransport();
        $clientId  = sprintf('%s-%s-%d', $topicPrefix, $context->targetLabel, getmypid());
        $clientId  = preg_replace('/[^A-Za-z0-9_.\/-]/', '-', $clientId) ?? 'bench-client';

        $client = $context->adapter->createClient($transport, $clientId);
        $adapter->connect($client);

        $details = [];

        // Warm up opcodes, autoloaders and code paths before measuring.
        for ($i = 0; $i < 100; $i++) {
            $adapter->publish($client, $topicPrefix . '/warmup', $payload, 0);
        }

        // --- QoS 0 publish throughput ---
        $start = hrtime(true);
        for ($i = 0; $i < $publishQos0; $i++) {
            $adapter->publish($client, $topicPrefix . '/qos0/' . ($i % 16), $payload, 0);
        }
        $elapsedQos0 = (hrtime(true) - $start) / 1e9;

        // --- QoS 1 publish + PUBACK processing throughput ---
        $transport->resetCounters();
        $loopStartedAt = microtime(true);
        $start         = hrtime(true);
        for ($i = 0; $i < $publishQos1; $i++) {
            $adapter->publish($client, $topicPrefix . '/qos1/' . ($i % 16), $payload, 1);
        }
        $iterations = 0;
        do {
            $adapter->loopOnce($client, $loopStartedAt, false);
            $iterations++;
        } while ($transport->getCounters()['pending_incoming_bytes'] > 0 && $iterations < 1000);
        $elapsedQos1 = (hrtime(true) - $start) / 1e9;
        $details['qos1_loop_iterations'] = $iterations;

        // --- Subscribe + receive throughput ---
        $received       = 0;
        $receivedTopic  = '';
        $topicFilter    = $topicPrefix . '/inbound/#';
        $adapter->subscribe($client, $topicFilter, static function (string $topic, string $message) use (&$received, &$receivedTopic): void {
            $received++;
            $receivedTopic = $topic;
        }, 0);
        $adapter->loopOnce($client, $loopStartedAt, false);

        $inboundPayload = str_repeat('y', $payloadBytes);
        for ($i = 0; $i < $receiveCount; $i++) {
            $transport->queuePublish($topicPrefix . '/inbound/' . ($i % 16), $inboundPayload, 0);
        }

        $start      = hrtime(true);
        $iterations = 0;
        do {
            $adapter->loopOnce($client, $loopStartedAt, false);
            $iterations++;
        } while ($received < $receiveCount && $iterations < 1000);
        $elapsedReceive = (hrtime(true) - $start) / 1e9;
        $details['receive_loop_iterations'] = $iterations;

        // --- Explicit reconnect cycles ---
        $start = hrtime(true);
        for ($i = 0; $i < $reconnectCount; $i++) {
            $adapter->disconnect($client);
            $adapter->connect($client);
        }
        $elapsedReconnect = (hrtime(true) - $start) / 1e9;
        $connectedAtEnd   = $adapter->isConnected($client);

        $adapter->disconnect($client);

        $metrics = [
            'publish_qos0_ops_per_sec' => $publishQos0 / max($elapsedQos0, 1e-9),
            'publish_qos1_ops_per_sec' => $publishQos1 / max($elapsedQos1, 1e-9),
            'receive_msgs_per_sec' => $receiveCount / max($elapsedReceive, 1e-9),
            'reconnect_cycles_per_sec' => $reconnectCount / max($elapsedReconnect, 1e-9),
        ];

        $invariants = [
            [
                'name' => 'receive_all_messages',
                'passed' => $received === $receiveCount,
                'detail' => sprintf('Expected %d inbound messages, received %d.', $receiveCount, $received),
                'actual' => $received,
                'threshold' => $receiveCount,
            ],
            [
                'name' => 'connected_after_reconnect',
                'passed' => $connectedAtEnd,
                'detail' => $connectedAtEnd ? 'Client reports connected after reconnect cycles.' : 'Client is not connected after reconnect cycles.',
                'actual' => $connectedAtEnd,
            ],
        ];

        $details['client_id'] = $clientId;
        $details['timings_seconds'] = [
            'publish_qos0' => $elapsedQos0,
            'publish_qos1' => $elapsedQos1,
            'receive' => $elapsedReceive,
            'reconnect' => $elapsedReconnect,
        ];
        $details['transport_counters'] = $transport->getCounters();
        $details['received_topic_sample'] = $receivedTopic;

        return new ScenarioResult($metrics, $invariants, $details);
    }
}
