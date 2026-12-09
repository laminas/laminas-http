<?php

declare(strict_types=1);

namespace LaminasTest\Http;

use Laminas\Http\Client;
use Laminas\Http\Client\Adapter\Test;
use Laminas\Http\Header\SetCookie;
use LaminasTest\Http\Client\TestAsset\RecordingAdapter;
use PHPUnit\Framework\TestCase;

use function base64_encode;

/**
 * Regression coverage for Authorization scoping across followed redirects.
 *
 * The client follows a synthetic 302 using the Test adapter, so no network or
 * DNS is involved. All expectations describe secure behaviour.
 *
 * Keeping credentials for genuine subdomains is documented as intentional in
 * Client::setUri(), so several tests guard against clearing them there. The
 * RecordingAdapter lets individual hops be checked along with the connection
 * port and secure flag (scheme), which the raw request alone does not show.
 *
 * @group redirect-auth-scoping
 */
class RedirectAuthScopingTest extends TestCase
{
    private const ISSUING_URI   = 'https://example.com/api';
    private const AUTH_HEADER   = 'Authorization: Basic dmljdGltOlMzY3JldA==';
    private const COOKIE_HEADER = 'Cookie: sessionid=ABC123';

    /**
     * Negative control: an unrelated host already loses the credentials.
     */
    public function testCredentialsAreNotSentToUnrelatedRedirectHost(): void
    {
        $raw = $this->sendFollowingRedirect('https://other.com/collect');

        $this->assertRedirectedTo($raw, 'other.com');
        self::assertStringNotContainsString(self::AUTH_HEADER, $raw);
    }

    public function testCredentialsAreNotSentToMisleadingSuffixHost(): void
    {
        $raw = $this->sendFollowingRedirect('https://evilexample.com/collect');

        $this->assertRedirectedTo($raw, 'evilexample.com');
        self::assertStringNotContainsString(self::AUTH_HEADER, $raw);
    }

    public function testCredentialsAreNotSentToHyphenatedSuffixHost(): void
    {
        $raw = $this->sendFollowingRedirect('https://evil-example.com/collect');

        $this->assertRedirectedTo($raw, 'evil-example.com');
        self::assertStringNotContainsString(self::AUTH_HEADER, $raw);
    }

    public function testCredentialsAreNotSentOnHttpsToHttpDowngrade(): void
    {
        $raw = $this->sendFollowingRedirect('http://example.com/collect');

        $this->assertRedirectedTo($raw, 'example.com');
        self::assertStringNotContainsString(self::AUTH_HEADER, $raw);
    }

    public function testCredentialsAreNotSentWhenRedirectPortChanges(): void
    {
        $raw = $this->sendFollowingRedirect('https://example.com:8443/collect');

        $this->assertRedirectedTo($raw, 'example.com:8443');
        self::assertStringNotContainsString(self::AUTH_HEADER, $raw);
    }

    /**
     * Preserved behaviour: peer subdomains may still receive the credentials.
     */
    public function testCredentialsAreStillSentToGenuineSubdomain(): void
    {
        $raw = $this->sendFollowingRedirect('https://sub.example.com/collect');

        $this->assertRedirectedTo($raw, 'sub.example.com');
        self::assertStringContainsString(self::AUTH_HEADER, $raw);
    }

    /**
     * Cookie regression guards for host binding.
     */
    public function testCookieIsNotSentToEmbeddedDomainRedirectHost(): void
    {
        $raw = $this->sendFollowingRedirect('https://example.com.evil.com/collect');

        $this->assertRedirectedTo($raw, 'example.com.evil.com');
        self::assertStringNotContainsString(self::COOKIE_HEADER, $raw);
    }

    public function testCookieIsNotSentToMisleadingSuffixHost(): void
    {
        $raw = $this->sendFollowingRedirect('https://evilexample.com/collect');

        $this->assertRedirectedTo($raw, 'evilexample.com');
        self::assertStringNotContainsString(self::COOKIE_HEADER, $raw);
    }

    public function testSecureCookieIsStillWithheldOnPlainHttpRedirect(): void
    {
        $raw = $this->sendFollowingRedirect('http://example.com/collect');

        $this->assertRedirectedTo($raw, 'example.com');
        self::assertStringNotContainsString(self::COOKIE_HEADER, $raw);
    }

    /**
     * Positive control for the cookie helper: the domain cookie is usable on a
     * genuine subdomain, so an empty Cookie header is not a harness artefact.
     */
    public function testCookieIsStillSentToGenuineSubdomain(): void
    {
        $raw = $this->sendFollowingRedirect('https://sub.example.com/collect');

        $this->assertRedirectedTo($raw, 'sub.example.com');
        self::assertStringContainsString(self::COOKIE_HEADER, $raw);
    }

    public function testCredentialsAreNotSentToMixedCaseMisleadingSuffixHost(): void
    {
        // Uri lowercases the host, so this is evilexample.com and must not match.
        $raw = $this->sendFollowingRedirect('https://EVILEXAMPLE.COM/collect');

        $this->assertRedirectedTo($raw, 'evilexample.com');
        self::assertStringNotContainsString(self::AUTH_HEADER, $raw);
    }

    /**
     * Preserved behaviour: host comparison must be case-insensitive, so a
     * mixed-case genuine subdomain may still receive the credentials.
     */
    public function testCredentialsAreStillSentToMixedCaseGenuineSubdomain(): void
    {
        $raw = $this->sendFollowingRedirect('https://sub.EXAMPLE.com/collect');

        $this->assertRedirectedTo($raw, 'sub.example.com');
        self::assertStringContainsString(self::AUTH_HEADER, $raw);
    }

    /**
     * Guard: a trailing dot is a distinct host string (RFC 3986), so clearing
     * credentials there is conservative and secure. Cookies are canonicalised
     * by SetCookie::normalizeHost(), which strips the trailing dot, so the
     * cookie intentionally reaches the DNS-equivalent host.
     */
    public function testCredentialsAreClearedForTrailingDotEquivalentHost(): void
    {
        $raw = $this->sendFollowingRedirect('https://example.com./collect');

        $this->assertRedirectedTo($raw, 'example.com.');
        self::assertStringNotContainsString(self::AUTH_HEADER, $raw);
        self::assertStringContainsString(self::COOKIE_HEADER, $raw);
    }

    /**
     * Guard: a trailing dot must not resurrect the misleading suffix match.
     */
    public function testCredentialsAreNotSentToTrailingDotMisleadingSuffixHost(): void
    {
        $raw = $this->sendFollowingRedirect('https://evilexample.com./collect');

        $this->assertRedirectedTo($raw, 'evilexample.com.');
        self::assertStringNotContainsString(self::AUTH_HEADER, $raw);
        self::assertStringNotContainsString(self::COOKIE_HEADER, $raw);
    }

    /**
     * Guard: IP-literal-like labels embedded in another domain are unrelated
     * hosts and must not be mistaken for the issuing host.
     */
    public function testCredentialsAreNotSentToIpLikeEmbeddedHost(): void
    {
        $raw = $this->sendFollowingRedirect('https://10.0.0.1.evil.com/collect');

        $this->assertRedirectedTo($raw, '10.0.0.1.evil.com');
        self::assertStringNotContainsString(self::AUTH_HEADER, $raw);
        self::assertStringNotContainsString(self::COOKIE_HEADER, $raw);
    }

    public function testCredentialsAreNotSentToDigitPrefixedSuffixHost(): void
    {
        $raw = $this->sendFollowingRedirect('https://1example.com/collect');

        $this->assertRedirectedTo($raw, '1example.com');
        self::assertStringNotContainsString(self::AUTH_HEADER, $raw);
    }

    /**
     * Guard for a same-host relative Location: Client::send() does not call
     * setUri() for path-only redirects, so credentials may stay on that host.
     * This is intentional behaviour, not a leak to another host.
     */
    public function testCredentialsMayStayOnSameHostRelativeRedirect(): void
    {
        $raw = $this->sendFollowingRedirect('/collect');

        $this->assertRedirectedTo($raw, 'example.com');
        self::assertStringContainsString('GET /collect HTTP/1.1', $raw);
        self::assertStringContainsString(self::AUTH_HEADER, $raw);
    }

    /**
     * Guard: this client treats a scheme-relative Location as an absolute path
     * on the same host, so setUri() is not called and no cross-host leak is
     * possible.
     */
    public function testCredentialsMayStayOnSameHostForSchemeRelativeLocation(): void
    {
        $raw = $this->sendFollowingRedirect('//evil.com/collect');

        $this->assertRedirectedTo($raw, 'example.com');
        self::assertStringContainsString('GET //evil.com/collect HTTP/1.1', $raw);
        self::assertStringContainsString(self::AUTH_HEADER, $raw);
    }

    /**
     * Guard against over-fixing: setUri() fills in the default port, so an
     * explicit :443 is equivalent to the implicit 443 and must not be treated
     * as a scheme or port change.
     */
    public function testCredentialsAreStillSentWhenExplicitDefaultPortIsUnchanged(): void
    {
        $adapter = $this->followRedirects(self::ISSUING_URI, ['https://example.com:443/collect']);

        self::assertCount(2, $adapter->requests);
        $request = $adapter->requests[1];
        $this->assertRedirectedTo($request['raw'], 'example.com');
        self::assertSame(443, $request['port']);
        self::assertTrue($request['secure']);
        self::assertStringContainsString(self::AUTH_HEADER, $request['raw']);
    }

    public function testCredentialsAreNotSentWhenPortReturnsToDefault(): void
    {
        $adapter = $this->followRedirects('https://example.com:8443/api', ['https://example.com/collect']);

        self::assertCount(2, $adapter->requests);
        $request = $adapter->requests[1];
        $this->assertRedirectedTo($request['raw'], 'example.com');
        self::assertSame(443, $request['port']);
        self::assertTrue($request['secure']);
        self::assertStringNotContainsString(self::AUTH_HEADER, $request['raw']);
    }

    public function testCredentialsAreNotSentOnSchemeDowngradeToSubdomain(): void
    {
        $adapter = $this->followRedirects(self::ISSUING_URI, ['http://sub.example.com/collect']);

        self::assertCount(2, $adapter->requests);
        $request = $adapter->requests[1];
        $this->assertRedirectedTo($request['raw'], 'sub.example.com');
        self::assertSame(80, $request['port']);
        self::assertFalse($request['secure']);
        self::assertStringNotContainsString(self::AUTH_HEADER, $request['raw']);
    }

    /**
     * Guard: a scheme change in either direction must drop credentials, even
     * though an upgrade to TLS is not itself a downgrade.
     */
    public function testCredentialsAreNotSentOnSchemeUpgrade(): void
    {
        $adapter = $this->followRedirects('http://example.com/api', ['https://example.com/collect']);

        self::assertCount(2, $adapter->requests);
        $request = $adapter->requests[1];
        $this->assertRedirectedTo($request['raw'], 'example.com');
        self::assertSame(443, $request['port']);
        self::assertTrue($request['secure']);
        self::assertStringNotContainsString(self::AUTH_HEADER, $request['raw']);
    }

    /**
     * Multi-hop: prevent credential leaks on later hops
     * (e.g. example.com -> sub.example.com -> evilsub.example.com).
     */
    public function testCredentialsAreNotSentOnLaterRedirectHop(): void
    {
        $adapter = $this->followRedirects(self::ISSUING_URI, [
            'https://sub.example.com/step2',
            'https://evilsub.example.com/collect',
        ]);

        self::assertCount(3, $adapter->requests);
        $this->assertRedirectedTo($adapter->requests[1]['raw'], 'sub.example.com');
        self::assertStringContainsString(self::AUTH_HEADER, $adapter->requests[1]['raw']);
        $this->assertRedirectedTo($adapter->requests[2]['raw'], 'evilsub.example.com');
        self::assertStringNotContainsString(self::AUTH_HEADER, $adapter->requests[2]['raw']);
    }

    /**
     * Direct API use exercises the same root cause in Client::setUri() without
     * going through the redirect loop.
     */
    public function testDirectSetUriToMisleadingSuffixHostClearsCredentials(): void
    {
        $adapter = $this->sendAfterDirectSetUri(self::ISSUING_URI, 'https://evilexample.com/collect');

        self::assertCount(1, $adapter->requests);
        $request = $adapter->requests[0];
        $this->assertRedirectedTo($request['raw'], 'evilexample.com');
        self::assertStringNotContainsString(self::AUTH_HEADER, $request['raw']);
    }

    /**
     * Preserved behaviour at the API level: a genuine subdomain keeps auth.
     */
    public function testDirectSetUriToGenuineSubdomainKeepsCredentials(): void
    {
        $adapter = $this->sendAfterDirectSetUri(self::ISSUING_URI, 'https://sub.example.com/collect');

        self::assertCount(1, $adapter->requests);
        $request = $adapter->requests[0];
        $this->assertRedirectedTo($request['raw'], 'sub.example.com');
        self::assertStringContainsString(self::AUTH_HEADER, $request['raw']);
    }

    public function testDirectSetUriChangingSchemeClearsCredentials(): void
    {
        $adapter = $this->sendAfterDirectSetUri(self::ISSUING_URI, 'http://example.com/collect');

        self::assertCount(1, $adapter->requests);
        $request = $adapter->requests[0];
        $this->assertRedirectedTo($request['raw'], 'example.com');
        self::assertStringNotContainsString(self::AUTH_HEADER, $request['raw']);
    }

    public function testDirectSetUriChangingPortClearsCredentials(): void
    {
        $adapter = $this->sendAfterDirectSetUri(self::ISSUING_URI, 'https://example.com:8443/collect');

        self::assertCount(1, $adapter->requests);
        $request = $adapter->requests[0];
        $this->assertRedirectedTo($request['raw'], 'example.com:8443');
        self::assertSame(8443, $request['port']);
        self::assertStringNotContainsString(self::AUTH_HEADER, $request['raw']);
    }

    /**
     * Guard for the `! empty($lastHost)` decision: auth configured before the
     * client ever had a URI must survive that first setUri() call.
     */
    public function testAuthSetBeforeInitialSetUriIsNotCleared(): void
    {
        $adapter = new RecordingAdapter();
        $adapter->setResponse("HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n");

        $client = new Client(null, ['adapter' => $adapter]);
        $client->setAuth('victim', 'S3cret');
        $client->setUri('https://example.com/api');
        $client->send();

        self::assertCount(1, $adapter->requests);
        $this->assertRedirectedTo($adapter->requests[0]['raw'], 'example.com');
        self::assertStringContainsString(self::AUTH_HEADER, $adapter->requests[0]['raw']);
    }

    /**
     * Guard for clearAuth() ordering relative to the user-info block: when the
     * scope changes, the old credentials are dropped but the new URI's own
     * credentials are still applied afterwards.
     */
    public function testCredentialsFromUserinfoInNewUriAreUsedInsteadOfOldOnes(): void
    {
        $adapter = $this->sendAfterDirectSetUri(self::ISSUING_URI, 'https://newuser:newpass@other.com/collect');

        self::assertCount(1, $adapter->requests);
        $request = $adapter->requests[0];
        $this->assertRedirectedTo($request['raw'], 'other.com');
        self::assertStringNotContainsString(self::AUTH_HEADER, $request['raw']);
        self::assertStringContainsString('Authorization: Basic ' . base64_encode('newuser:newpass'), $request['raw']);
    }

    /**
     * @param list<string> $locations
     */
    private function followRedirects(string $from, array $locations): RecordingAdapter
    {
        $adapter   = new RecordingAdapter();
        $responses = [];
        foreach ($locations as $location) {
            $responses[] = "HTTP/1.1 302 Found\r\n"
                . 'Location: ' . $location . "\r\n"
                . "Content-Length: 0\r\n\r\n";
        }
        $responses[] = "HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n";
        $adapter->setResponse($responses);

        $client = new Client($from, ['adapter' => $adapter]);
        $client->setAuth('victim', 'S3cret');
        $client->addCookie(new SetCookie('sessionid', 'ABC123', null, '/', 'example.com', true));
        $client->send();

        return $adapter;
    }

    private function sendAfterDirectSetUri(string $from, string $newUri): RecordingAdapter
    {
        $adapter = new RecordingAdapter();
        $adapter->setResponse("HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n");

        $client = new Client($from, ['adapter' => $adapter]);
        $client->setAuth('victim', 'S3cret');
        $client->setUri($newUri);
        $client->send();

        return $adapter;
    }

    private function sendFollowingRedirect(string $target): string
    {
        $adapter = new Test();
        $client  = new Client(self::ISSUING_URI, ['adapter' => $adapter]);
        $adapter->setResponse(
            "HTTP/1.1 302 Found\r\n"
            . 'Location: ' . $target . "\r\n"
            . "Content-Length: 0\r\n\r\n"
        );
        $adapter->addResponse("HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n");
        $client->setAuth('victim', 'S3cret');
        $client->addCookie(new SetCookie('sessionid', 'ABC123', null, '/', 'example.com', true));
        $client->send();

        return (string) $client->getLastRawRequest();
    }

    private function assertRedirectedTo(string $rawRequest, string $expectedHost): void
    {
        self::assertStringContainsString('Host: ' . $expectedHost . "\r\n", $rawRequest);
    }
}
