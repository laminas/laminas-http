<?php

declare(strict_types=1);

namespace LaminasTest\Http\Client\TestAsset;

use Laminas\Http\Client\Adapter\Test;
use Laminas\Uri\Uri;

/**
 * Test adapter that records every request together with its connection
 * parameters, so individual redirect hops, schemes and ports can be inspected.
 */
class RecordingAdapter extends Test
{
    /** @var array<int, array<string, mixed>> */
    public array $requests = [];

    /** @var array<string, mixed> */
    private array $connection = ['host' => '', 'port' => null, 'secure' => false];

    /**
     * @param string $host
     * @param int    $port
     * @param bool   $secure
     */
    public function connect($host, $port = 80, $secure = false)
    {
        $this->connection = [
            'host'   => $host,
            'port'   => $port,
            'secure' => $secure,
        ];

        parent::connect($host, $port, $secure);
    }

    /**
     * @param string       $method
     * @param Uri          $uri
     * @param string       $httpVer
     * @param array        $headers
     * @param string       $body
     * @return string
     */
    public function write($method, $uri, $httpVer = '1.1', $headers = [], $body = '')
    {
        $raw = parent::write($method, $uri, $httpVer, $headers, $body);

        $this->requests[] = [
            'host'    => $this->connection['host'],
            'port'    => $this->connection['port'],
            'secure'  => $this->connection['secure'],
            'uri'     => (string) $uri,
            'headers' => $headers,
            'raw'     => $raw,
        ];

        return $raw;
    }
}
