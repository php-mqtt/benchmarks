<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Transport;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Contracts\Transport;
use PhpMqtt\Client\Exceptions\DataTransferException;

/**
 * Deterministic in-memory MQTT 3.1.1 transport used by the in-process scenarios.
 *
 * The transport implements the public {@see Transport} contract of php-mqtt/client and
 * acts as a minimal scripted broker: it answers CONNECT, PUBLISH (QoS 0/1/2), SUBSCRIBE,
 * UNSUBSCRIBE, PINGREQ and PUBREL packets and lets scenarios enqueue broker-to-client
 * packets (for example inbound PUBLISH messages) by hand.
 *
 * It never calls back into client internals, so it works against every supported target
 * version that exposes the same `PhpMqtt\Client\Contracts\Transport` interface.
 */
final class ScriptedTransport implements Transport
{
    private string $incoming = '';

    private string $writeBuffer = '';

    private bool $connected = false;

    private bool $autoAcknowledgePublishes = true;

    private int $bytesWritten = 0;

    private int $bytesRead = 0;

    /** @var array<string, int> */
    private array $outboundPackets = [];

    /** @var array<string, int> */
    private array $inboundPackets = [];

    /** @var list<int> */
    private array $withheldPublishAcknowledgements = [];

    private int $nextPacketId = 1;

    public function __construct(bool $autoAcknowledgePublishes = true)
    {
        $this->autoAcknowledgePublishes = $autoAcknowledgePublishes;
    }

    public function connect(ConnectionSettings $settings): void
    {
        $this->connected    = true;
        $this->writeBuffer  = '';
        $this->incoming     = '';
        $this->bytesWritten = 0;
        $this->bytesRead    = 0;
    }

    public function write(string $data, ?int $length = null): int
    {
        $length = min($length ?? strlen($data), strlen($data));
        $chunk  = substr($data, 0, $length);

        $this->bytesWritten += $length;

        if (!$this->connected) {
            throw new DataTransferException(DataTransferException::EXCEPTION_TX_DATA, 'The scripted transport is not connected.');
        }

        $this->writeBuffer .= $chunk;

        while (($packet = $this->extractPacket($this->writeBuffer)) !== null) {
            $this->handleClientPacket($packet);
        }

        return $length;
    }

    public function read(int $limit = 8192, bool $withoutBlocking = false, ?float $timeout = null): string
    {
        if ($this->incoming === '') {
            if ($withoutBlocking) {
                return '';
            }

            throw new DataTransferException(DataTransferException::EXCEPTION_RX_DATA, 'The scripted transport has no pending data.');
        }

        $chunk = substr($this->incoming, 0, max(0, $limit));
        $this->incoming = substr($this->incoming, strlen($chunk));
        $this->bytesRead += strlen($chunk);

        return $chunk;
    }

    public function waitForReadable(int $microseconds): ?bool
    {
        return $this->incoming !== '';
    }

    public function shutdownWrite(): void
    {
        $this->connected = false;
    }

    public function close(): void
    {
        $this->connected = false;
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    /**
     * Enables or disables automatic PUBACK responses for inbound (client-to-broker) QoS 1 publishes.
     *
     * Disabling acknowledgements lets a scenario build up a pending outgoing queue of a chosen size.
     */
    public function setAutoAcknowledgePublishes(bool $autoAcknowledgePublishes): void
    {
        $this->autoAcknowledgePublishes = $autoAcknowledgePublishes;
    }

    /**
     * Enqueues PUBACK packets for every client PUBLISH whose acknowledgement was withheld.
     */
    public function flushWithheldPublishAcknowledgements(): void
    {
        foreach ($this->withheldPublishAcknowledgements as $packetId) {
            $this->incoming .= self::buildPublishAcknowledgement($packetId);
        }

        $this->withheldPublishAcknowledgements = [];
    }

    /**
     * Queues a broker-to-client PUBLISH packet (for example to benchmark inbound processing).
     */
    public function queuePublish(
        string $topic,
        string $payload,
        int $qualityOfService = 0,
        bool $retain = false,
        ?int $packetId = null,
        bool $duplicate = false,
    ): int {
        if ($qualityOfService > 0 && $packetId === null) {
            $packetId = $this->nextPacketId++;
        }

        $this->incoming .= self::buildPublish($topic, $payload, $qualityOfService, $retain, $packetId, $duplicate);

        return $packetId ?? 0;
    }

    /**
     * Queues an arbitrary pre-built broker-to-client packet (used for reconnect tests).
     */
    public function queueRaw(string $packet): void
    {
        $this->incoming .= $packet;
    }

    /**
     * @return array{bytes_written: int, bytes_read: int, outbound_packets: array<string, int>, inbound_packets: array<string, int>, pending_incoming_bytes: int}
     */
    public function getCounters(): array
    {
        return [
            'bytes_written' => $this->bytesWritten,
            'bytes_read' => $this->bytesRead,
            'outbound_packets' => $this->outboundPackets,
            'inbound_packets' => $this->inboundPackets,
            'pending_incoming_bytes' => strlen($this->incoming),
        ];
    }

    public function resetCounters(): void
    {
        $this->bytesWritten    = 0;
        $this->bytesRead       = 0;
        $this->outboundPackets = [];
        $this->inboundPackets  = [];
    }

    private function handleClientPacket(string $packet): void
    {
        $firstByte = ord($packet[0]);
        $type      = $firstByte >> 4;
        $flags     = $firstByte & 0x0F;
        $body      = substr($packet, $this->fixedHeaderLength($packet));

        $name = self::packetTypeName($type);
        $this->outboundPackets[$name] = ($this->outboundPackets[$name] ?? 0) + 1;

        switch ($type) {
            case 1: // CONNECT
                $this->incoming .= "\x20\x02\x00\x00"; // CONNACK, session present 0, accepted
                $this->inboundPackets['CONNACK'] = ($this->inboundPackets['CONNACK'] ?? 0) + 1;
                break;

            case 3: // PUBLISH
                $qos = ($flags >> 1) & 0x03;
                if ($qos > 0) {
                    $topicLength = (ord($body[0]) << 8) | ord($body[1]);
                    $packetId    = (ord($body[2 + $topicLength]) << 8) | ord($body[3 + $topicLength]);

                    if ($qos === 1) {
                        if ($this->autoAcknowledgePublishes) {
                            $this->incoming .= self::buildPublishAcknowledgement($packetId);
                            $this->inboundPackets['PUBACK'] = ($this->inboundPackets['PUBACK'] ?? 0) + 1;
                        } else {
                            $this->withheldPublishAcknowledgements[] = $packetId;
                        }
                    } elseif ($qos === 2) {
                        $this->incoming .= "\x50\x02" . pack('n', $packetId);
                        $this->inboundPackets['PUBREC'] = ($this->inboundPackets['PUBREC'] ?? 0) + 1;
                    }
                }
                break;

            case 6: // PUBREL
                $packetId = (ord($body[0]) << 8) | ord($body[1]);
                $this->incoming .= "\x70\x02" . pack('n', $packetId);
                $this->inboundPackets['PUBCOMP'] = ($this->inboundPackets['PUBCOMP'] ?? 0) + 1;
                break;

            case 8: // SUBSCRIBE
                $packetId   = (ord($body[0]) << 8) | ord($body[1]);
                $offset     = 2;
                $granted    = [];
                $bodyLength = strlen($body);

                while ($offset + 2 <= $bodyLength) {
                    $filterLength = (ord($body[$offset]) << 8) | ord($body[$offset + 1]);
                    $offset += 2 + $filterLength;
                    $requestedQos = ord($body[$offset] ?? "\x00");
                    $granted[]    = min($requestedQos, 1);
                    $offset++;
                }

                $payload = pack('n', $packetId);
                foreach ($granted as $qos) {
                    $payload .= chr($qos);
                }

                $this->incoming .= "\x90" . self::encodeRemainingLength(strlen($payload)) . $payload;
                $this->inboundPackets['SUBACK'] = ($this->inboundPackets['SUBACK'] ?? 0) + 1;
                break;

            case 10: // UNSUBSCRIBE
                $packetId = (ord($body[0]) << 8) | ord($body[1]);
                $this->incoming .= "\xB0\x02" . pack('n', $packetId);
                $this->inboundPackets['UNSUBACK'] = ($this->inboundPackets['UNSUBACK'] ?? 0) + 1;
                break;

            case 12: // PINGREQ
                $this->incoming .= "\xD0\x00";
                $this->inboundPackets['PINGRESP'] = ($this->inboundPackets['PINGRESP'] ?? 0) + 1;
                break;

            case 14: // DISCONNECT
                $this->connected = false;
                break;

            default:
                // Client acknowledgements (PUBACK, PUBREC, PUBCOMP) need no further response.
                break;
        }
    }

    private function extractPacket(string &$buffer): ?string
    {
        $bufferLength = strlen($buffer);
        if ($bufferLength < 2) {
            return null;
        }

        $multiplier = 1;
        $remaining  = 0;
        $offset     = 1;

        while (true) {
            if ($offset >= $bufferLength) {
                return null;
            }

            $byte = ord($buffer[$offset]);
            $remaining += ($byte & 0x7F) * $multiplier;
            $multiplier *= 128;
            $offset++;

            if (($byte & 0x80) === 0) {
                break;
            }

            if ($offset > 5) {
                throw new \RuntimeException('Malformed MQTT remaining length in scripted transport.');
            }
        }

        $totalLength = $offset + $remaining;
        if ($bufferLength < $totalLength) {
            return null;
        }

        $packet = substr($buffer, 0, $totalLength);
        $buffer = substr($buffer, $totalLength);

        return $packet;
    }

    private function fixedHeaderLength(string $packet): int
    {
        $offset = 1;
        while (true) {
            $byte = ord($packet[$offset]);
            $offset++;
            if (($byte & 0x80) === 0) {
                break;
            }
        }

        return $offset;
    }

    private static function packetTypeName(int $type): string
    {
        return match ($type) {
            1 => 'CONNECT',
            3 => 'PUBLISH',
            4 => 'PUBACK',
            5 => 'PUBREC',
            6 => 'PUBREL',
            7 => 'PUBCOMP',
            8 => 'SUBSCRIBE',
            10 => 'UNSUBSCRIBE',
            12 => 'PINGREQ',
            14 => 'DISCONNECT',
            default => 'TYPE_' . $type,
        };
    }

    private static function encodeRemainingLength(int $length): string
    {
        $encoded = '';
        do {
            $byte = $length % 128;
            $length = intdiv($length, 128);
            if ($length > 0) {
                $byte |= 0x80;
            }
            $encoded .= chr($byte);
        } while ($length > 0);

        return $encoded;
    }

    public static function buildPublishAcknowledgement(int $packetId): string
    {
        return "\x40\x02" . pack('n', $packetId);
    }

    public static function buildPublish(
        string $topic,
        string $payload,
        int $qualityOfService = 0,
        bool $retain = false,
        ?int $packetId = null,
        bool $duplicate = false,
    ): string {
        $flags = ($duplicate ? 0x08 : 0x00) | (($qualityOfService & 0x03) << 1) | ($retain ? 0x01 : 0x00);
        $body  = pack('n', strlen($topic)) . $topic;

        if ($qualityOfService > 0) {
            if ($packetId === null || $packetId < 1 || $packetId > 65535) {
                throw new \InvalidArgumentException('A PUBLISH packet with QoS > 0 requires a packet identifier.');
            }
            $body .= pack('n', $packetId);
        }

        $body .= $payload;

        return chr(0x30 | $flags) . self::encodeRemainingLength(strlen($body)) . $body;
    }
}
