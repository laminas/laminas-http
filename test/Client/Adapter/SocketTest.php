<?php

declare(strict_types=1);

namespace LaminasTest\Http\Client\Adapter;

use Laminas\Http\Client\Adapter\Socket;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

use const STREAM_CRYPTO_METHOD_ANY_CLIENT;
use const STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

final class SocketTest extends TestCase
{
    public function testSslTransportAllowsTls13(): void
    {
        $cryptoTypes = (new ReflectionProperty(Socket::class, 'sslCryptoTypes'))->getValue();

        self::assertSame(STREAM_CRYPTO_METHOD_ANY_CLIENT, $cryptoTypes['ssl']);
        self::assertSame(
            STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            $cryptoTypes['ssl'] & STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT
        );
    }
}
