<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait CreatesMappingRecords
{
    private function mappingRecord(string $shop): string
    {
        $distributor = (string) Str::uuid7();
        DB::table('business_identities')->insert([
            'id' => $distributor, 'kind' => 'Distributor', 'professional_name' => 'Record participant',
            'parent_id' => DB::table('business_identities')->where('id', $shop)->value('parent_id'),
        ]);
        $id = (string) Str::uuid7();
        DB::table('distributor_shop_mappings')->insert([
            'id' => $id, 'shop_id' => $shop, 'distributor_id' => $distributor,
            'state' => 'Active', 'mapping_type' => 'distributor_shop',
        ]);

        return $id;
    }
}
