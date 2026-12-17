<?php

declare(strict_types=1);

namespace LaminasTest\Http\Client\Adapter;

use Laminas\Http\Client\Adapter\Curl;
use Laminas\Uri\Uri;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CurlTest extends TestCase
{
    private Curl $adapter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adapter = new Curl();
    }

    /**
     * @return iterable<non-empty-string,array{0:string,1:float}>
     */
    public static function floatHttpVersions(): iterable
    {
        yield 'HTTP 1.0' => ["GET / HTTP/1.0\r\n", 1.0];
        yield 'HTTP 1.1' => ["GET / HTTP/1.1\r\n", 1.1];
    }

    /**
     * @return iterable<non-empty-string,array{0:string,1:string}>
     */
    public static function httpVersions(): iterable
    {
        yield 'HTTP 1.0' => ["GET / HTTP/1.0\r\n", '1.0'];
        yield 'HTTP 1.1' => ["GET / HTTP/1.1\r\n", '1.1'];
    }

    /**
     * NOTE: This test is only needed for BC compatibility. The {@see \Laminas\Http\Client\Adapter\AdapterInterface}
     *       has a default for "string" but "float" was used in {@see Curl::write()} due to the lack of strict types.
     *
     * Curl::write() returns the outgoing request captured by cURL, not the input version.
     * CURLINFO_HTTP_VERSION describes the response, which may use a different HTTP version.
     */
    #[DataProvider('floatHttpVersions')]
    public function testWriteCanHandleFloatHttpVersion(string $expectedRequestLine, float $version): void
    {
        $this->adapter->connect('example.org');
        $request = $this->adapter->write('GET', new Uri('http://example.org:80/'), $version);
        self::assertStringStartsWith($expectedRequestLine, $request);
    }

    #[DataProvider('httpVersions')]
    public function testWriteCanHandleStringHttpVersion(string $expectedRequestLine, string $version): void
    {
        $this->adapter->connect('example.org');
        $request = $this->adapter->write('GET', new Uri('http://example.org:80/'), $version);
        self::assertStringStartsWith($expectedRequestLine, $request);
    }
}
