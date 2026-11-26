<?php

declare(strict_types=1);

namespace App\Authorization;

use Illuminate\Support\Facades\Log;

/**
 * Read-only diagnostic comparing action decisions with the authoritative relational grant query.
 * It is not a legacy-policy parity proof or an alternative enforcement path.
 */
final class ShadowComparison
{
    /** @param list<string> $actions */
    public function compare(string $user, string $business, array $actions): array
    {
        $decision = app(AuthorizationEvaluator::class)->decide($user, $business);
        $queryActions = EffectiveGrants::for($user, $business)->pluck('grant.action')->all();
        $results = [];
        $matches = 0;
        $divergences = 0;

        foreach ($actions as $action) {
            $evaluator = in_array($action, $decision->allowed, true);
            $query = in_array($action, $queryActions, true);
            $match = $evaluator === $query;
            $match ? $matches++ : $divergences++;
            $results[$action] = ['evaluator' => $evaluator, 'query' => $query, 'match' => $match];
        }

        // The protected response retains detailed results; operational logs do not.
        Log::channel('shadow')->info('authorization.shadow_comparison', [
            'comparison' => 'action_vs_effective_query',
            'matches' => $matches,
            'divergences' => $divergences,
        ]);

        return [
            'comparison' => 'action_vs_effective_query',
            'business_id' => $business,
            'user_id' => $user,
            'catalogue_version' => $decision->catalogueVersion,
            'matches' => $matches,
            'divergences' => $divergences,
            'results' => $results,
        ];
    }
}
