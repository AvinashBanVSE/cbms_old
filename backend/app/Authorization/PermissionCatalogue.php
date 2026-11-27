<?php

declare(strict_types=1);

namespace App\Authorization;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PermissionCatalogue
{
    /** The catalogue writer and API share the exact same accepted input contract. */
    public static function validateChangeInput(array $input): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'active' => ['required', 'boolean'],
            'assignable' => ['required', 'boolean'],
            'id' => 'missing', 'code' => 'missing', 'resource' => 'missing', 'action' => 'missing', 'domain' => 'missing',
            'contexts' => 'missing', 'applicability' => 'missing', 'entity_kind' => 'missing', 'workspace' => 'missing',
            'context_changes' => 'missing',
            'expected_version' => ['required', 'integer', 'min:1'],
            'reason' => ['sometimes', 'required', 'string', 'max:1000'],
            'independent_reviewers' => 'missing', 'reviewers' => 'missing',
        ];
        // Reject unsupported semantics rather than silently acknowledging an ignored edit.
        $topLevel = array_filter(array_keys($rules), fn (string $field): bool => ! str_contains($field, '.'));
        $unknown = array_diff(array_keys($input), $topLevel);
        if ($unknown !== []) {
            throw ValidationException::withMessages(array_fill_keys($unknown, 'This catalogue field is not writable.'));
        }

        return validator($input, $rules)->validate();
    }

    public static function applicable(string $kind): Builder
    {
        return DB::table('permission_definitions as definition')
            ->joinSub(self::registeredApplicability(), 'applicability', 'applicability.permission_id', '=', 'definition.id')
            ->where('definition.active', true)->where('applicability.entity_kind', $kind);
    }

    /** A context exists only when registered by development; global status is separate. */
    public static function registeredApplicability(): Builder
    {
        return DB::table('permission_applicability');
    }

    /** Lock affected definitions; unchanged retained grants are locked but not mutated. */
    public static function requireActiveGrantMutation(array $actions, array $retained = []): void
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        $actions = array_values(array_unique($actions));
        $codes = array_values(array_unique([...$actions, ...$retained]));
        if ($codes === []) {
            return;
        }
        $definitions = DB::table('permission_definitions')->whereIn('code', $codes)
            ->orderBy('code')->lockForUpdate()->get(['code', 'active']);
        abort_if($definitions->count() !== count($codes) || $definitions->contains(fn (object $definition): bool => ! (bool) $definition->active && in_array($definition->code, $actions, true)),
            422, 'Inactive permissions cannot be assigned or removed.');
    }

    /** Presentation and retained-role validation share the authoritative global status. */
    public static function inactiveCodes(array $actions): array
    {
        return DB::table('permission_definitions')->whereIn('code', $actions)->where('active', false)
            ->orderBy('code')->pluck('code')->all();
    }

    /** @return array<string, string|null> */
    public static function mainPortal(): array
    {
        return self::applicable('Main Portal')->pluck('applicability.workspace', 'definition.code')->all();
    }

    /** @return list<string> */
    public static function actions(string $kind, ?string $domain = null, bool $assignable = false): array
    {
        return self::applicable($kind)
            ->when($domain !== null, fn (Builder $query) => $query->where('definition.domain', $domain))
            ->when($assignable, fn (Builder $query) => $query->where('definition.assignable', true))
            ->orderBy('definition.code')->pluck('definition.code')->all();
    }

    /** @return array<string, string> */
    public static function labelsForKind(string $kind): array
    {
        return DB::table('permission_definitions as definition')
            ->join('permission_applicability as applicability', 'applicability.permission_id', '=', 'definition.id')
            ->where('applicability.entity_kind', $kind)->pluck('definition.name', 'definition.code')->all();
    }

    /** Restoring a disabled capability is an expansion, not a presentation edit. */
    public static function expandsDefinition(object $current, bool $active, bool $assignable): bool
    {
        return (! (bool) $current->active && $active) || (! (bool) $current->assignable && $assignable);
    }

    /** Restricting availability is an audited access-management action, not a presentation edit. */
    public static function restrictsDefinition(object $current, bool $active, bool $assignable): bool
    {
        return ((bool) $current->active && ! $active) || ((bool) $current->assignable && ! $assignable);
    }

    /** Input-size bound includes globally inactive registered permissions. */
    public static function registeredActionCount(string $kind, ?string $domain = null): int
    {
        return DB::table('permission_definitions as definition')
            ->join('permission_applicability as applicability', 'applicability.permission_id', '=', 'definition.id')
            ->where('applicability.entity_kind', $kind)
            ->when($domain !== null, fn ($query) => $query->where('definition.domain', $domain))->count();
    }

    /** @return array<string, list<string>> */
    public static function mapping(): array
    {
        return ['Shop' => self::actions('Shop', 'mapping'), 'Distributor' => self::actions('Distributor', 'mapping')];
    }

    /**
     * A change-detection token that moves on EVERY authorization-relevant catalogue change. Any
     * arithmetic over the rows (max(version), SUM(version)+SUM(active)+COUNT(*)) is either not
     * portable or can collide: deactivating a permission bumps its version while dropping its
     * active flag, so the two can cancel and leave the token unchanged across a real catalogue
     * change. A content hash over the authoritative state of both catalogue tables instead moves
     * whenever any relevant row (definition identity, active/assignable flag, version, or
     * per-entity applicability) changes. Booleans are compared by truthiness, not arithmetic, so
     * the token is identical on SQLite and PostgreSQL. Every field is length-prefixed and a null
     * is encoded distinctly from the empty string (they mean different things for a nullable
     * workspace), so no two distinct states can serialize the same. The hash is stable across
     * runs; only its CHANGE signals invalidation.
     */
    public static function revision(): string
    {
        // Encode a field list unambiguously. A null is tagged "n;" and a string "s<len>;<value>",
        // so a null never equals the empty string, no string can encode as a null, and the length
        // prefix makes each field self-delimiting. The encoding is therefore injective: two
        // different catalogue states cannot hash alike.
        $field = static fn (?string ...$values): string => implode('', array_map(
            static fn (?string $value): string => $value === null ? 'n;' : 's'.strlen($value).';'.$value,
            $values,
        ));

        $definitions = DB::table('permission_definitions')
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'resource', 'action', 'domain', 'active', 'assignable', 'version'])
            ->map(fn (object $row): string => $field(
                (string) $row->id, (string) $row->code, (string) $row->name, (string) $row->resource,
                (string) $row->action, (string) $row->domain,
                $row->active ? '1' : '0', $row->assignable ? '1' : '0', (string) $row->version,
            ))->implode("\x1e");

        $applicability = DB::table('permission_applicability')
            ->orderBy('permission_id')->orderBy('entity_kind')
            ->get(['permission_id', 'entity_kind', 'workspace'])
            ->map(fn (object $row): string => $field(
                (string) $row->permission_id, (string) $row->entity_kind, $row->workspace,
            ))->implode("\x1e");

        return hash('sha256', $definitions."\x1d".$applicability);
    }
}
