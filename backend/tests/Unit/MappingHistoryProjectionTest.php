<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Authorization\DataClassification;
use App\Authorization\MappingHistoryProjection;
use PHPUnit\Framework\TestCase;

final class MappingHistoryProjectionTest extends TestCase
{
    public function test_history_metadata_never_exposes_internal_columns(): void
    {
        $metadata = ['id' => 'history', 'action' => 'terminated', 'recorded_at' => '2026-11-25T00:00:00Z'];
        $row = $metadata + ['actor_id' => 'private', 'operation_id' => 'private', 'future_field' => 'private'];
        self::assertSame(array_keys($metadata), MappingHistoryProjection::columns());
        self::assertSame($metadata, MappingHistoryProjection::project($row, DataClassification::Normal));
        self::assertSame($metadata, MappingHistoryProjection::project($row, DataClassification::Sensitive));
        self::assertSame([], MappingHistoryProjection::project($row, null));
    }

    public function test_type_metadata_is_explicit_and_typed(): void
    {
        $expected = ['code' => 'distributor_shop', 'name' => 'Distributor–Shop', 'allowed_transactions' => ['view' => ['fields' => ['name']]], 'shared_data_fields' => ['name']];
        $definition = $expected;
        $definition['internal_secret'] = 'private';
        $definition['allowed_transactions']['view']['internal_secret'] = 'private';
        self::assertSame($expected, MappingHistoryProjection::type('distributor_shop', $definition, DataClassification::Normal));
        self::assertSame($expected, MappingHistoryProjection::type('distributor_shop', $definition, DataClassification::Sensitive));
        self::assertNull(MappingHistoryProjection::type('distributor_shop', $definition, null));
        self::assertNull(MappingHistoryProjection::type('distributor_shop', null, DataClassification::Sensitive));
        self::assertNull(MappingHistoryProjection::type('distributor_shop', ['name' => 'Mapping', 'allowed_transactions' => [], 'shared_data_fields' => 'bad'], DataClassification::Normal));
    }
}
