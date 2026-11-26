<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Authorization\AuditEventProjection;
use App\Authorization\DataClassification;
use PHPUnit\Framework\TestCase;

final class AuditEventProjectionTest extends TestCase
{
    public function test_existing_metadata_is_visible_but_payload_is_never_exposed(): void
    {
        $metadata = ['id' => 'event', 'action' => 'business.created', 'actor_id' => 'actor', 'subject_id' => null, 'recorded_at' => '2026-11-25T00:00:00Z'];
        $row = $metadata + ['details' => '{"secret":"private"}', 'future_field' => 'private'];
        self::assertSame(array_keys($metadata), AuditEventProjection::columns());
        self::assertSame($metadata, AuditEventProjection::project($row, DataClassification::Normal));
        self::assertSame($metadata, AuditEventProjection::project($row, DataClassification::Sensitive));
        self::assertSame([], AuditEventProjection::project($row, null));
    }
}
