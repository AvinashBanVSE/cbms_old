<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Authorization\AuthorizationContextProjection as Projection;
use App\Authorization\AuthorizationDecision;
use App\Authorization\DataClassification;
use PHPUnit\Framework\TestCase;

final class AuthorizationContextProjectionTest extends TestCase
{
    public function test_self_identity_excludes_credentials_and_unknown_fields(): void
    {
        self::assertSame(['id' => 'u', 'code' => 'AA0001', 'email' => 'u@example.invalid'], Projection::identity([
            'id' => 'u', 'code' => 'AA0001', 'email' => 'u@example.invalid', 'password' => 'secret', 'token' => 'secret',
        ]));
    }

    public function test_decision_requires_clearance_and_filters_nested_evidence(): void
    {
        $decision = new AuthorizationDecision('u', 'b', 'Shop', ['read'], ['write'], ['write' => 'private note'],
            ['write' => ['tier' => 'prohibited', 'reason' => 'private note', 'internal' => 'secret']],
            grantSources: ['read' => [['source' => 'role', 'role_id' => 'r', 'effective' => true, 'internal' => 'secret']]]);
        self::assertNull(Projection::decision($decision, null));
        foreach (DataClassification::cases() as $clearance) {
            $result = Projection::decision($decision, $clearance);
            self::assertSame($clearance->value, $result['clearance']);
            self::assertSame(['write' => 'Explicit deny'], $result['deny_reasons']);
            self::assertSame(['tier' => 'prohibited', 'reason' => 'Explicit deny'], $result['precedence']['write']);
            self::assertSame([['source' => 'role', 'role_id' => 'r', 'effective' => true]], $result['grant_sources']['read']);
        }
        self::assertNull(Projection::decision(new AuthorizationDecision('u', 'b', 'Shop', [], [], [], source: 'ineligible_context'), DataClassification::Sensitive));
    }

    public function test_entitlements_and_provider_use_bounded_projections(): void
    {
        $row = ['business_id' => 'b', 'feature_codes' => ['feature'], 'capacities' => ['limit' => 5, 'invalid' => ['secret']], 'secret' => 'private'];
        self::assertNull(Projection::entitlements($row, null));
        self::assertSame(['business_id' => 'b', 'feature_codes' => ['feature'], 'capacities' => ['limit' => 5]], Projection::entitlements($row, DataClassification::Normal));
        self::assertNull(Projection::provider(['id' => 'p'], null));
        self::assertSame(['id' => 'p', 'professional_name' => 'Provider'], Projection::provider(['id' => 'p', 'professional_name' => 'Provider', 'secret' => 'private'], DataClassification::Sensitive));
    }
}
