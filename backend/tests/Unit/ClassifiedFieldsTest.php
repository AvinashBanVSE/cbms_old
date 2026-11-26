<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Authorization\ClassifiedFields;
use App\Authorization\DataClassification;
use PHPUnit\Framework\TestCase;

final class ClassifiedFieldsTest extends TestCase
{
    public function test_clearance_is_ordered_and_has_exactly_two_values(): void
    {
        self::assertSame(['normal', 'sensitive'], array_column(DataClassification::cases(), 'value'));
        self::assertTrue(DataClassification::Normal->covers(DataClassification::Normal));
        self::assertFalse(DataClassification::Normal->covers(DataClassification::Sensitive));
        self::assertTrue(DataClassification::Sensitive->covers(DataClassification::Normal));
        self::assertTrue(DataClassification::Sensitive->covers(DataClassification::Sensitive));
    }

    public function test_unclassified_fields_and_missing_clearance_fail_closed(): void
    {
        $policy = ClassifiedFields::resolve(['ordinary' => 'normal', 'protected' => 'sensitive']);
        self::assertNotNull($policy);
        self::assertTrue($policy->permits(['ordinary'], DataClassification::Normal));
        self::assertFalse($policy->permits(['ordinary', 'protected'], DataClassification::Normal));
        self::assertTrue($policy->permits(['ordinary', 'protected'], DataClassification::Sensitive));
        self::assertFalse($policy->permits(['unknown'], DataClassification::Sensitive));
        self::assertFalse($policy->permits(['ordinary'], null));
        self::assertFalse($policy->permits(['field' => 'ordinary'], DataClassification::Sensitive));
        self::assertFalse($policy->permits([123], DataClassification::Sensitive));
    }

    public function test_projection_never_serializes_unknown_or_nested_data(): void
    {
        $policy = ClassifiedFields::resolve(['ordinary' => 'normal', 'protected' => 'sensitive', 'nested' => 'normal', 'nullable' => 'normal']);
        self::assertNotNull($policy);
        $record = ['ordinary' => 'visible', 'protected' => 'secret', 'unknown' => 'secret', 'nested' => ['secret' => true], 'nullable' => null];
        self::assertSame(['ordinary' => 'visible', 'nullable' => null], $policy->project($record, DataClassification::Normal));
        self::assertSame(['ordinary' => 'visible', 'protected' => 'secret', 'nullable' => null], $policy->project($record, DataClassification::Sensitive));
        self::assertSame([], $policy->project($record, null));
        self::assertSame([], $policy->project(['nested' => new \stdClass], DataClassification::Sensitive));
    }

    public function test_invalid_inventory_is_not_implicitly_normal(): void
    {
        foreach ([null, 'normal', ['field' => 'public'], ['field' => null], ['normal'], ['' => 'normal']] as $invalid) {
            self::assertNull(ClassifiedFields::resolve($invalid));
        }
        $empty = ClassifiedFields::resolve([]);
        self::assertNotNull($empty);
        self::assertFalse($empty->permits(['field'], DataClassification::Sensitive));
        self::assertSame([], $empty->project(['field' => 'value'], DataClassification::Sensitive));
    }
}
