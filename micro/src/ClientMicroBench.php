<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Micro;

use PhpMqtt\Benchmarks\Adapter\AdapterFactory;
use PhpMqtt\Benchmarks\Adapter\TargetAdapter;
use PhpMqtt\Benchmarks\Transport\ScriptedTransport;

/**
 * PHPBench microbenchmarks for the hot public API paths.
 *
 * Run through `php bin/benchmark micro --ref=<ref>` so that the generated bootstrap loads
 * exactly one target autoloader next to this bench project's own vendor/ directory.
 */
final class ClientMicroBench
{
    private TargetAdapter $adapter;

    private ScriptedTransport $transport;

    private object $client;

    private string $payload = 'xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx';

    private string $topicPrefix = 'php-mqtt-benchmarks/micro';

    public function setUp(): void
    {
        $this->adapter  = AdapterFactory::detect('127.0.0.1', 1883);
        $this->transport = new ScriptedTransport(true);
        $this->client   = $this->adapter->createClient($this->transport, 'php-mqtt-benchmarks-micro-' . getmypid());
        $this->adapter->connect($this->client);
    }

    public function tearDown(): void
    {
        if (isset($this->client) && $this->adapter->isConnected($this->client)) {
            $this->adapter->disconnect($this->client);
        }
    }

    /**
     * @BeforeMethods("setUp")
     * @AfterMethods("tearDown")
     * @Revs(50)
     * @Iterations(3)
     */
    public function benchPublishQos0(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->adapter->publish($this->client, $this->topicPrefix . '/qos0/' . ($i % 4), $this->payload, 0);
        }
    }

    /**
     * @BeforeMethods("setUp")
     * @AfterMethods("tearDown")
     * @Revs(50)
     * @Iterations(3)
     */
    public function benchPublishQos1WithAck(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->adapter->publish($this->client, $this->topicPrefix . '/qos1/' . ($i % 4), $this->payload, 1);
        }

        $this->adapter->loopOnce($this->client, microtime(true), false);
    }
}
