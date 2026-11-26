<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Authorization\MappingContextPolicy;
use PHPUnit\Framework\TestCase;

final class MappingContextPolicyTest extends TestCase
{
    public function test_only_explicit_operations_and_fields_are_permitted(): void
    {
        $policy = MappingContextPolicy::resolve([
            'allowed_transactions' => ['stock.visibility' => ['fields' => ['sku']]],
            'shared_data_fields' => ['quantity'],
        ]);
        self::assertNotNull($policy);
        self::assertTrue($policy->permitsTransaction('stock.visibility', ['sku']));
        self::assertFalse($policy->permitsTransaction('stock.visibility', ['quantity']));
        self::assertFalse($policy->permitsTransaction('unknown', []));
        self::assertTrue($policy->permitsDisclosure(['quantity']));
        self::assertFalse($policy->permitsDisclosure(['sku']));
        self::assertFalse($policy->permitsDisclosure(['field' => 'quantity']));
    }

    public function test_missing_or_malformed_rules_are_indeterminate(): void
    {
        foreach ([null, [], ['allowed_transactions' => [], 'shared_data_fields' => 'sku'],
            ['allowed_transactions' => ['stock.visibility' => true], 'shared_data_fields' => []],
            ['allowed_transactions' => ['stock.visibility' => []], 'shared_data_fields' => []],
            ['allowed_transactions' => [], 'shared_data_fields' => [123]],
        ] as $invalid) {
            self::assertNull(MappingContextPolicy::resolve($invalid));
        }
    }

    public function test_empty_explicit_policy_grants_no_operations_or_fields(): void
    {
        $policy = MappingContextPolicy::resolve(['allowed_transactions' => [], 'shared_data_fields' => []]);
        self::assertNotNull($policy);
        self::assertFalse($policy->permitsTransaction('stock.visibility', []));
        self::assertFalse($policy->permitsDisclosure(['sku']));
        self::assertSame(['allowed_transactions' => [], 'shared_data_fields' => []], $policy->catalogue());
    }
}
