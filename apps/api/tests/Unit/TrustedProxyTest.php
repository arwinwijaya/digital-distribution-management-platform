<?php

namespace Tests\Unit;

use App\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * SEC-2: the application must resolve the client from REMOTE_ADDR (set by nginx, the trust boundary) and honour
 * forwarded headers only from explicitly configured proxies.
 */
class TrustedProxyTest extends TestCase
{
    protected function tearDown(): void
    {
        // Trusted proxies are static state on Request; never leak into other tests.
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
        parent::tearDown();
    }

    /** @param array<string, string> $server @param array<string, string> $headers */
    private function resolve(?string $trusted, string $remoteAddr, array $headers = [], array $server = []): Request
    {
        config(['app.trusted_proxies' => $trusted]);
        $request = Request::create('/api/auth/login', 'POST', [], [], [], array_merge(['REMOTE_ADDR' => $remoteAddr], $server));
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }
        (new TrustProxies)->handle($request, fn () => response('ok'));

        return $request;
    }

    public function test_with_no_trusted_proxies_every_forwarded_header_is_ignored(): void
    {
        foreach (['', null] as $config) {
            $request = $this->resolve($config, '203.0.113.5', [
                'X-Forwarded-For' => '1.1.1.1, 2.2.2.2, 3.3.3.3',
                'X-Real-IP' => '4.4.4.4',
                'X-Forwarded-Proto' => 'https',
                'X-Forwarded-Host' => 'evil.example',
                'Forwarded' => 'for=5.5.5.5;proto=https',
            ]);

            $this->assertSame('203.0.113.5', $request->ip(), 'the client is whoever nginx says (REMOTE_ADDR), never a header');
            $this->assertFalse($request->isSecure(), 'a forged X-Forwarded-Proto must not make the request secure');
            $this->assertNotSame('evil.example', $request->getHost());
        }
    }

    public function test_a_forged_chain_cannot_change_the_address_the_rate_limiters_key_on(): void
    {
        $first = $this->resolve(null, '203.0.113.5', ['X-Forwarded-For' => '9.9.9.9'])->ip();
        $second = $this->resolve(null, '203.0.113.5', ['X-Forwarded-For' => '8.8.8.8, 7.7.7.7'])->ip();

        $this->assertSame($first, $second);
    }

    public function test_the_secure_flag_comes_from_nginx_via_the_https_server_variable(): void
    {
        $request = $this->resolve(null, '203.0.113.5', [], ['HTTPS' => 'on']);

        $this->assertTrue($request->isSecure());
    }

    public function test_an_explicit_proxy_is_trusted_only_when_it_is_the_direct_peer(): void
    {
        $viaProxy = $this->resolve('10.0.0.5', '10.0.0.5', ['X-Forwarded-For' => '198.51.100.7', 'X-Forwarded-Proto' => 'https']);
        $this->assertSame('198.51.100.7', $viaProxy->ip());
        $this->assertTrue($viaProxy->isSecure());

        $forged = $this->resolve('10.0.0.5', '203.0.113.5', ['X-Forwarded-For' => '198.51.100.7', 'X-Forwarded-Proto' => 'https']);
        $this->assertSame('203.0.113.5', $forged->ip(), 'a client that is not the trusted proxy cannot assert an address');
        $this->assertFalse($forged->isSecure());
    }

    public function test_cidr_lists_and_multi_proxy_chains_resolve_the_real_client(): void
    {
        $request = $this->resolve('10.0.0.0/8, 172.16.0.0/12', '172.20.1.9', ['X-Forwarded-For' => '198.51.100.7, 10.1.2.3']);

        $this->assertSame('198.51.100.7', $request->ip(), 'the proxy chain is peeled from the right until an untrusted address');
    }

    public function test_a_client_cannot_prepend_a_fake_address_in_front_of_a_trusted_chain(): void
    {
        // The real client 198.51.100.7 sent "X-Forwarded-For: 9.9.9.9"; the proxy appended the real peer.
        $request = $this->resolve('10.0.0.0/8', '10.1.2.3', ['X-Forwarded-For' => '9.9.9.9, 198.51.100.7']);

        $this->assertSame('198.51.100.7', $request->ip(), 'the rightmost untrusted entry wins, not the leftmost value the client wrote');
    }

    public function test_the_deployment_default_trusts_nothing(): void
    {
        $compose = file_get_contents(base_path('../../docker-compose.yml'));

        $this->assertStringContainsString('TRUSTED_PROXIES: ${TRUSTED_PROXIES:-}', $compose);
        $this->assertStringNotContainsString('TRUSTED_PROXIES: "*"', $compose);
        $nginx = file_get_contents(base_path('../../docker/nginx/default.conf'));
        $this->assertStringContainsString('fastcgi_param HTTP_X_FORWARDED_FOR   $remote_addr;', $nginx, 'nginx overwrites the client-supplied chain');
        $this->assertStringNotContainsString('$proxy_add_x_forwarded_for', $nginx, 'nginx never appends to a client-supplied chain');
    }
}
