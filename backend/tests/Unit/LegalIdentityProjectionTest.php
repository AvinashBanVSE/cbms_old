<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Authorization\DataClassification;
use App\Authorization\LegalIdentityProjection;
use PHPUnit\Framework\TestCase;

final class LegalIdentityProjectionTest extends TestCase
{
    public function test_verification_requires_sensitive_clearance_for_both_sources(): void
    {
        foreach ([true, false] as $manual) {
            self::assertFalse(LegalIdentityProjection::permitsVerification($manual, null));
            self::assertFalse(LegalIdentityProjection::permitsVerification($manual, DataClassification::Normal));
            self::assertTrue(LegalIdentityProjection::permitsVerification($manual, DataClassification::Sensitive));
        }
    }

    public function test_receipts_never_disclose_evidence_or_internal_metadata(): void
    {
        $row = ['id' => 'record', 'legal_identity_id' => 'linked', 'evidence_reference' => 'private', 'verified_by' => 'actor', 'future' => 'private'];
        foreach (DataClassification::cases() as $clearance) {
            self::assertSame(['id' => 'record'], LegalIdentityProjection::receipt($row, $clearance));
            self::assertSame(['legal_identity_id' => 'linked'], LegalIdentityProjection::receipt($row, $clearance, true));
        }
        self::assertSame([], LegalIdentityProjection::receipt($row, null));
    }
}
