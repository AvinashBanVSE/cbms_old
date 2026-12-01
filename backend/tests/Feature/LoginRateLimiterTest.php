<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Http\Request;
use Tests\TestCase;

final class LoginRateLimiterTest extends TestCase
{
    public function test_login_limiter_normalizes_user_code_and_keeps_accounts_independent_per_ip(): void
    {
        $limiter = app('Illuminate\Cache\RateLimiter')->limiter('login');
        $upper = Request::create('/api/v1/login', 'POST', ['code' => 'ab1234'], [], [], ['REMOTE_ADDR' => '203.0.113.10']);
        $same = Request::create('/api/v1/login', 'POST', ['code' => 'AB1234'], [], [], ['REMOTE_ADDR' => '203.0.113.10']);
        $other = Request::create('/api/v1/login', 'POST', ['code' => 'CD5678'], [], [], ['REMOTE_ADDR' => '203.0.113.10']);
        $shared = Request::create('/api/v1/login', 'POST', ['code' => 'AB1234'], [], [], ['REMOTE_ADDR' => '203.0.113.11']);

        $first = $limiter($upper);
        $sameLimit = $limiter($same);
        $otherLimit = $limiter($other);
        $sharedLimit = $limiter($shared);
        $this->assertSame(5, $first->maxAttempts);
        $this->assertSame(60, $first->decaySeconds);
        $this->assertSame($first->key, $sameLimit->key);
        $this->assertNotSame($first->key, $otherLimit->key);
        $this->assertNotSame($first->key, $sharedLimit->key);
        $this->assertSame('AB1234|203.0.113.10', $first->key);
        $this->assertSame('CD5678|203.0.113.10', $otherLimit->key);
        $this->assertSame('AB1234|203.0.113.11', $sharedLimit->key);
    }

    public function test_login_limiter_uses_a_stable_fallback_for_missing_or_malformed_codes(): void
    {
        $limiter = app('Illuminate\Cache\RateLimiter')->limiter('login');
        $missing = Request::create('/api/v1/login', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.20']);
        $malformed = Request::create('/api/v1/login', 'POST', ['code' => "\0\xff"], [], [], ['REMOTE_ADDR' => '203.0.113.20']);

        $this->assertSame('UNKNOWN|203.0.113.20', $limiter($missing)->key);
        $this->assertSame("\0\xff|203.0.113.20", $limiter($malformed)->key);
    }
}
