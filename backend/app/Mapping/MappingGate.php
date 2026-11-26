<?php

declare(strict_types=1);

namespace App\Mapping;

use App\Authorization\AuthorizationEvaluator;
use App\Authorization\ContextualAuthorization;
use App\Authorization\MappingContextPolicy;

/**
 * Mapping-type operation gate (§12.6).
 *
 * An Active Distributor–Shop mapping permits only the transaction verbs and data fields
 * expressly authorized for its mapping type by Main Portal governance. Authorization is
 * deny-by-default: an empty allowlist grants no transaction and no field, and a mapping
 * never confers access to anything it does not list. This is an additional mandatory condition, not a user grant; callers must still
 * enforce central action authorization and scope. Nothing here reads or returns business
 * data — it resolves whether a mapped operation is authorized at all. The allowlist itself is
 * data/configuration driven (§14.2), so new permissions are published by governance rather
 * than by editing this class.
 */
final class MappingGate
{
    public function __construct(
        private readonly ContextualAuthorization $context,
        private readonly AuthorizationEvaluator $authorization,
    ) {}

    /**
     * Assert a mapped operation is authorized for the mapping type, transaction and fields.
     *
     * @param  list<string>  $fields
     */
    public function authorize(string $mappingId, string $transaction, array $fields = []): void
    {
        abort_unless($this->policy($mappingId)->permitsTransaction($transaction, $fields), 403,
            'The transaction or requested fields are not authorized for this mapping type.');
    }

    /**
     * Assert the data fields requested through a mapping are shared. The fields a mapping may
     * disclose are exactly those listed for the mapping type — nothing more (§12.6: only
     * information necessary for the expressly authorized relationship interactions).
     *
     * @param  list<string>  $fields
     */
    public function authorizeFields(string $mappingId, array $fields): void
    {
        abort_unless($this->policy($mappingId)->permitsDisclosure($fields), 403,
            'A requested data field is not shared through this mapping type.');
    }

    /** Read-only catalogue purpose; unlike policy-only predicates, requires current actor authority. */
    public function catalogue(string $user, string $business, string $mappingId): array
    {
        $catalogue = $this->authorization->mappingCatalogue($user, $business, $mappingId);
        abort_if($catalogue === null, 403, 'The mapping catalogue context is not eligible.');

        return $catalogue;
    }

    private function policy(string $mappingId): MappingContextPolicy
    {
        $policy = $this->context->mapping($mappingId);
        abort_if($policy === null, 403, 'The mapping context or policy is not eligible.');

        return $policy;
    }
}
