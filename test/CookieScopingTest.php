<?php

declare(strict_types=1);

namespace LaminasTest\Http;

use Laminas\Http\Client;
use Laminas\Http\Client\Adapter\Test;
use Laminas\Http\Cookies;
use Laminas\Http\Header\SetCookie;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Regression coverage for cookie scoping across hosts.
 *
 * The client follows a synthetic 302 using the Test adapter, so no network or
 * DNS is involved. All expectations describe secure behaviour.
 */
#[Group('cookie-scoping')]
class CookieScopingTest extends TestCase
{
    private const ISSUING_URI   = 'https://example.test/start';
    private const COOKIE_HEADER = 'Cookie: sid=DUMMY-COOKIE';
    private const HOST_ONLY     = 'sid=DUMMY-COOKIE; Path=/; Secure; HttpOnly';
    private const DOMAIN_SCOPED = 'sid=DUMMY-COOKIE; Domain=example.test; Path=/; Secure; HttpOnly';

    public function testHostOnlyCookieIsNotSentToUnrelatedRedirectHost(): void
    {
        $raw = $this->sendFollowingRedirect('https://collector.test/next', self::HOST_ONLY);

        $this->assertRedirectedTo($raw, 'collector.test');
        self::assertStringNotContainsString(self::COOKIE_HEADER, $raw);
    }

    public function testDomainCookieIsNotSentToMisleadingSuffixHost(): void
    {
        $raw = $this->sendFollowingRedirect('https://notexample.test/next', self::DOMAIN_SCOPED);

        $this->assertRedirectedTo($raw, 'notexample.test');
        self::assertStringNotContainsString(self::COOKIE_HEADER, $raw);
    }

    public function testDomainCookieIsNotSentWhenDomainIsEmbeddedInCollectorHost(): void
    {
        $raw = $this->sendFollowingRedirect('https://example.test.collector.test/next', self::DOMAIN_SCOPED);

        $this->assertRedirectedTo($raw, 'example.test.collector.test');
        self::assertStringNotContainsString(self::COOKIE_HEADER, $raw);
    }

    public function testHostOnlyCookieIsNotSentToChildRedirectHost(): void
    {
        $raw = $this->sendFollowingRedirect('https://child.example.test/next', self::HOST_ONLY);

        $this->assertRedirectedTo($raw, 'child.example.test');
        self::assertStringNotContainsString(self::COOKIE_HEADER, $raw);
    }

    /**
     * Positive control: a cookie must still reach the host that issued it.
     */
    public function testHostOnlyCookieIsStillSentToIssuingRedirectHost(): void
    {
        $raw = $this->sendFollowingRedirect('https://example.test/next', self::HOST_ONLY);

        $this->assertRedirectedTo($raw, 'example.test');
        self::assertStringContainsString(self::COOKIE_HEADER, $raw);
    }

    /**
     * Positive control: the Secure directive must still withhold the cookie on plain HTTP.
     */
    public function testSecureCookieIsStillWithheldOnPlainHttpRedirect(): void
    {
        $raw = $this->sendFollowingRedirect('http://example.test/next', self::HOST_ONLY);

        $this->assertRedirectedTo($raw, 'example.test');
        self::assertStringNotContainsString(self::COOKIE_HEADER, $raw);
    }

    public function testHostOnlyJarCookieIsNotReturnedForUnrelatedHost(): void
    {
        $jar = $this->jarWithCookie(self::HOST_ONLY);

        self::assertNotContains('sid', $this->matchingCookieNames($jar, 'https://collector.test/'));
    }

    public function testHostOnlyJarCookieIsNotReturnedForChildHost(): void
    {
        $jar = $this->jarWithCookie(self::HOST_ONLY);

        self::assertNotContains('sid', $this->matchingCookieNames($jar, 'https://child.example.test/'));
    }

    /**
     * Positive control: host-only cookies must remain usable on the issuing host.
     */
    public function testHostOnlyJarCookieIsStillReturnedForIssuingHost(): void
    {
        $jar = $this->jarWithCookie(self::HOST_ONLY);

        self::assertContains('sid', $this->matchingCookieNames($jar, 'https://example.test/'));
    }

    public function testDomainJarCookieIsNotReturnedForMisleadingSuffixHost(): void
    {
        $jar = $this->jarWithCookie(self::DOMAIN_SCOPED);

        self::assertNotContains('sid', $this->matchingCookieNames($jar, 'https://notexample.test/'));
    }

    /**
     * Positive control: domain cookies must still match their domain and its children.
     */
    public function testDomainJarCookieIsStillReturnedForIssuingHostAndChildHost(): void
    {
        $jar = $this->jarWithCookie(self::DOMAIN_SCOPED);

        self::assertContains('sid', $this->matchingCookieNames($jar, 'https://example.test/'));
        self::assertContains('sid', $this->matchingCookieNames($jar, 'https://child.example.test/'));
    }

    public function testMatchCookieDomainRejectsMisleadingSuffix(): void
    {
        self::assertFalse(SetCookie::matchCookieDomain('example.test', 'notexample.test'));
    }

    public function testMatchCookieDomainRejectsEmptyDomainForAnyHost(): void
    {
        self::assertFalse(SetCookie::matchCookieDomain('', 'collector.test'));
    }

    public function testMatchCookieDomainStillAcceptsExactHostAndSubdomain(): void
    {
        self::assertTrue(SetCookie::matchCookieDomain('example.test', 'example.test'));
        self::assertTrue(SetCookie::matchCookieDomain('example.test', 'child.example.test'));
    }

    private function sendFollowingRedirect(string $target, string $setCookie): string
    {
        $adapter = new Test();
        $client  = new Client(self::ISSUING_URI, ['adapter' => $adapter]);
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

    private function assertRedirectedTo(string $rawRequest, string $expectedHost): void
    {
        self::assertStringContainsString('Host: ' . $expectedHost . "\r\n", $rawRequest);
    }

    private function jarWithCookie(string $setCookie): Cookies
    {
        $jar = new Cookies();
        // Mirrors Cookies::addCookiesFromResponse(): the issuing URI is the
        // second argument, so the cookie is bound to that host at ingestion.
        $jar->addCookie('Set-Cookie: ' . $setCookie, self::ISSUING_URI);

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
