<?php

declare(strict_types=1);

namespace App\Authorization;

/** Resolves trusted contextual restrictions; never supplies a positive RBAC grant. */
final class ContextualAuthorization
{
    public function mapping(string $mappingId): ?MappingContextPolicy
    {
        $type = TrustedMappingContext::activeType($mappingId);

        return $this->mappingType($type);
    }

    public function mappingType(?string $type): ?MappingContextPolicy
    {
        $definitions = config('mapping_types');
        if ($type === null || ! is_array($definitions)) {
            return null;
        }

        return MappingContextPolicy::resolve($definitions[$type] ?? null);
    }
}
