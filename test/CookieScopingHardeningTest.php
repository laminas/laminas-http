<?php

declare(strict_types=1);

namespace LaminasTest\Http;

use Laminas\Http\Client;
use Laminas\Http\Client\Adapter\Test;
use Laminas\Http\Cookies;
use Laminas\Http\Header\SetCookie;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

use function reset;

/**
 * Additional scoping checks for the cookie host-binding fix.
 *
 * These complement CookieScopingTest by covering canonicalisation
 * (leading dots, case, ports, IP literals) and both cookie engines.
 */
#[Group('cookie-scoping')]
class CookieScopingHardeningTest extends TestCase
{
    private const COOKIE_HEADER = 'Cookie: sid=DUMMY-COOKIE';

    public function testLeadingDotDomainReachesSubdomainsButNotMisleadingSuffixViaClient(): void
    {
        $child = $this->sendFollowingRedirect(
            'https://foo.test/start',
            'https://child.foo.test/next',
            'sid=DUMMY-COOKIE; Domain=.foo.test; Path=/; Secure'
        );
        self::assertStringContainsString(self::COOKIE_HEADER, $child);

        $impostor = $this->sendFollowingRedirect(
            'https://foo.test/start',
            'https://notfoo.test/next',
            'sid=DUMMY-COOKIE; Domain=.foo.test; Path=/; Secure'
        );
        self::assertStringNotContainsString(self::COOKIE_HEADER, $impostor);
    }

    public function testLeadingDotDomainReachesSubdomainsButNotMisleadingSuffixViaJar(): void
    {
        $jar = $this->jarWithCookie(
            'https://foo.test/start',
            'sid=DUMMY-COOKIE; Domain=.foo.test; Path=/; Secure'
        );

        self::assertContains('sid', $this->matchingCookieNames($jar, 'https://child.foo.test/'));
        self::assertNotContains('sid', $this->matchingCookieNames($jar, 'https://notfoo.test/'));
    }

    public function testDomainCookieIssuedByExampleTestStillReachesChildHost(): void
    {
        $raw = $this->sendFollowingRedirect(
            'https://example.test/start',
            'https://child.example.test/next',
            'sid=DUMMY-COOKIE; Domain=example.test; Path=/; Secure'
        );

        self::assertStringContainsString(self::COOKIE_HEADER, $raw);
    }

    public function testMisleadingDomainIsDiscardedAtIngestionByClient(): void
    {
        $raw = $this->sendFollowingRedirect(
            'https://example.test/start',
            'https://example.test/next',
            'sid=DUMMY-COOKIE; Domain=example.test-collector.test; Path=/; Secure'
        );

        self::assertStringNotContainsString(self::COOKIE_HEADER, $raw);
    }

    public function testMisleadingDomainIsDiscardedAtIngestionByJar(): void
    {
        $jar = $this->jarWithCookie(
            'https://example.test/start',
            'sid=DUMMY-COOKIE; Domain=example.test-collector.test; Path=/; Secure'
        );

        self::assertNotContains('sid', $this->matchingCookieNames($jar, 'https://example.test/'));
    }

    public function testParentDomainCookieFromChildIssuerIsNotSentToMisleadingSuffixHost(): void
    {
        $raw = $this->sendFollowingRedirect(
            'https://child.example.test/start',
            'https://example.test-collector.test/next',
            'sid=DUMMY-COOKIE; Domain=example.test; Path=/; Secure'
        );

        self::assertStringNotContainsString(self::COOKIE_HEADER, $raw);
    }

    public function testHostOnlyCookieFromChildIssuerIsNotSentToParentHost(): void
    {
        $raw = $this->sendFollowingRedirect(
            'https://child.example.test/start',
            'https://example.test/next',
            'sid=DUMMY-COOKIE; Path=/; Secure'
        );

        self::assertStringNotContainsString(self::COOKIE_HEADER, $raw);
    }

    public function testHostMatchingIsCaseInsensitiveAndIgnoresTrailingDot(): void
    {
        $cookie = SetCookie::fromString('Set-Cookie: sid=DUMMY-COOKIE; Path=/; Secure');
        self::assertInstanceOf(SetCookie::class, $cookie);
        self::assertTrue($cookie->bindToHost('EXAMPLE.Test.'));

        self::assertSame('example.test', $cookie->getIssuingHost());
        self::assertTrue($cookie->isValidForHost('example.test'));
        self::assertTrue($cookie->isValidForHost('EXAMPLE.TEST.'));
        self::assertFalse($cookie->isValidForHost('child.example.test'));
    }

    public function testHostPortAndBracketedIpv6AreNormalised(): void
    {
        $named = SetCookie::fromString('Set-Cookie: sid=DUMMY-COOKIE; Path=/');
        self::assertInstanceOf(SetCookie::class, $named);
        self::assertTrue($named->bindToHost('Example.Test:8443'));
        self::assertSame('example.test', $named->getIssuingHost());
        self::assertTrue($named->isValidForHost('example.test'));

        $ipv6 = SetCookie::fromString('Set-Cookie: sid=DUMMY-COOKIE; Path=/');
        self::assertInstanceOf(SetCookie::class, $ipv6);
        self::assertTrue($ipv6->bindToHost('[::1]:8080'));
        self::assertSame('::1', $ipv6->getIssuingHost());
        self::assertTrue($ipv6->isValidForHost('[::1]'));
        self::assertTrue($ipv6->isValidForHost('::1'));
        self::assertFalse($ipv6->isValidForHost('::2'));
    }

    public function testExplicitDomainIsRejectedForIpLiteralIssuer(): void
    {
        $cookie = SetCookie::fromString('Set-Cookie: sid=DUMMY-COOKIE; Domain=127.0.0.1; Path=/');
        self::assertInstanceOf(SetCookie::class, $cookie);
        self::assertFalse($cookie->bindToHost('127.0.0.1'));
        self::assertNull($cookie->getIssuingHost());

        $hostOnly = SetCookie::fromString('Set-Cookie: sid=DUMMY-COOKIE; Path=/');
        self::assertInstanceOf(SetCookie::class, $hostOnly);
        self::assertTrue($hostOnly->bindToHost('127.0.0.1'));
        self::assertTrue($hostOnly->isValidForHost('127.0.0.1'));
        self::assertFalse($hostOnly->isValidForHost('127.0.0.2'));
    }

    public function testCaseInsensitiveDomainStillMatchesViaJar(): void
    {
        $jar = $this->jarWithCookie(
            'https://EXAMPLE.TEST/start',
            'sid=DUMMY-COOKIE; Domain=Example.Test; Path=/; Secure'
        );

        self::assertContains('sid', $this->matchingCookieNames($jar, 'https://example.test/'));
        self::assertContains('sid', $this->matchingCookieNames($jar, 'https://child.example.test/'));
        self::assertNotContains('sid', $this->matchingCookieNames($jar, 'https://notexample.test/'));
    }

    public function testHostlessClientStoresResponseCookieWithoutTypeErrorOrLeak(): void
    {
        $adapter = new Test();
        $client  = new Client(null, ['adapter' => $adapter]);
        $adapter->setResponse(
            "HTTP/1.1 200 OK\r\n"
            . "Set-Cookie: sid=abc; Path=/\r\n"
            . "Content-Length: 0\r\n\r\n"
        );

        $client->send();

        $cookies = $client->getCookies();
        self::assertCount(1, $cookies);
        $cookie = reset($cookies);
        self::assertInstanceOf(SetCookie::class, $cookie);
        self::assertNull($cookie->getIssuingHost());
        self::assertStringNotContainsString('Cookie:', (string) $client->getLastRawRequest());

        // With no issuing host the cookie must not be selected for any host.
        $prepare  = new ReflectionMethod(Client::class, 'prepareCookies');
        $prepared = $prepare->invoke($client, null, '/', true);
        self::assertEmpty($prepared->getFieldValue());
    }

    public function testMatchCookieDomainRequiresExactMatchForIpLiteralHosts(): void
    {
        self::assertTrue(SetCookie::matchCookieDomain('10.0.0.1', '10.0.0.1'));
        self::assertFalse(SetCookie::matchCookieDomain('0.0.1', '10.0.0.1'));
        self::assertTrue(SetCookie::matchCookieDomain('::1', '[::1]'));
        self::assertFalse(SetCookie::matchCookieDomain('1', '[::1]'));

        $handBuilt = new SetCookie('sid', 'abc', null, '/', '0.0.1');
        self::assertFalse($handBuilt->isValidForRequest('10.0.0.1', '/', true));
    }

    public function testBindingLeadingDotDomainDoesNotMutateSerializedCookie(): void
    {
        $cookie = SetCookie::fromString('Set-Cookie: sid=DUMMY-COOKIE; Domain=.Foo.TEST; Path=/; Secure');
        self::assertInstanceOf(SetCookie::class, $cookie);
        self::assertFalse($cookie->isHostOnly());

        $domain     = $cookie->getDomain();
        $fieldValue = $cookie->getFieldValue();
        $asString   = $cookie->toString();

        self::assertTrue($cookie->bindToHost('child.foo.test'));
        self::assertSame('child.foo.test', $cookie->getIssuingHost());
        self::assertSame($domain, $cookie->getDomain());
        self::assertSame($fieldValue, $cookie->getFieldValue());
        self::assertSame($asString, $cookie->toString());

        // isHostOnly() follows canonicalisation, so a domain consisting only
        // of dots is treated as host-only, just like null or ''.
        $dotOnly = SetCookie::fromString('Set-Cookie: sid=x; Domain=.; Path=/');
        self::assertInstanceOf(SetCookie::class, $dotOnly);
        self::assertTrue($dotOnly->isHostOnly());
    }

    private function sendFollowingRedirect(string $issuingUri, string $target, string $setCookie): string
    {
        $adapter = new Test();
        $client  = new Client($issuingUri, ['adapter' => $adapter]);
        $adapter->setResponse(
            "HTTP/1.1 302 Found\r\n"
            . 'Location: ' . $target . "\r\n"
            . 'Set-Cookie: ' . $setCookie . "\r\n"
            . "Content-Length: 0\r\n\r\n"
        );
        $adapter->addResponse("HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n");
        $client->send();

        return (string) $client->getLastRawRequest();
    }

    private function jarWithCookie(string $issuingUri, string $setCookie): Cookies
    {
        $jar = new Cookies();
        $jar->addCookie('Set-Cookie: ' . $setCookie, $issuingUri);

        return $jar;
    }

    /** @return list<string> */
    private function matchingCookieNames(Cookies $jar, string $uri): array
    {
        $names = [];
        foreach ($jar->getMatchingCookies($uri) as $cookie) {
            $names[] = $cookie->getName();
        }

        return $names;
    }
}
