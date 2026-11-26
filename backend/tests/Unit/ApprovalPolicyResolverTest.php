<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Approval\ApprovalPolicyResolver;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class ApprovalPolicyResolverTest extends TestCase
{
    private function policy(int $id): string
    {
        return json_encode([['reviewers' => [sprintf('01900000-0000-7000-8000-%012d', $id)], 'required' => 1]], JSON_THROW_ON_ERROR);
    }

    private function stages(int ...$ids): array
    {
        return array_merge(...array_map(fn (int $id): array => json_decode($this->policy($id), true, flags: JSON_THROW_ON_ERROR), $ids));
    }

    public function test_user_override_and_authorized_exemption_replace_defaults(): void
    {
        $this->assertSame($this->stages(3), ApprovalPolicyResolver::resolve(user: $this->policy(3), roles: [$this->policy(4)], business: $this->policy(5), inherited: $this->policy(6)));
        $this->assertSame([], ApprovalPolicyResolver::resolve(user: '[]', roles: [$this->policy(4)], explicitUserNoApproval: true));
    }

    public function test_role_requirements_compose_and_empty_role_cannot_cancel_another(): void
    {
        $this->assertSame($this->stages(1, 2), ApprovalPolicyResolver::resolve(roles: [$this->policy(1), '[]', $this->policy(2)], business: $this->policy(3)));
    }

    public function test_business_and_inherited_defaults_and_absence_are_distinct(): void
    {
        $this->assertSame($this->stages(1), ApprovalPolicyResolver::resolve(business: $this->policy(1), inherited: $this->policy(2)));
        $this->assertSame($this->stages(2), ApprovalPolicyResolver::resolve(inherited: $this->policy(2)));
        $this->assertSame([], ApprovalPolicyResolver::resolve(business: '[]', inherited: $this->policy(2)));
        $this->assertSame([], ApprovalPolicyResolver::businessDefault(null));
    }

    public function test_unauthorized_user_exemption_is_refused(): void
    {
        $this->expectException(ValidationException::class);
        ApprovalPolicyResolver::resolve(user: '[]', business: $this->policy(1));
    }

    public function test_disabled_governing_configuration_has_no_stages(): void
    {
        $this->assertSame([], ApprovalPolicyResolver::resolve(inherited: '[]'));
        $this->assertSame($this->stages(2), ApprovalPolicyResolver::resolve(inherited: '[]', business: $this->policy(2)));
    }

    public function test_invalid_overridden_policy_still_fails_closed(): void
    {
        $this->expectException(ValidationException::class);
        ApprovalPolicyResolver::resolve(user: $this->policy(1), business: '{}');
    }

    public function test_no_configuration_has_no_approval_workflow(): void
    {
        $this->assertSame([], ApprovalPolicyResolver::resolve());
    }
}
