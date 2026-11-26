<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Presentation only: never rewrite custom names or permission identity.
        $labels = [
            'service_catalogue.view' => 'View Services',
            'service_catalogue.create' => 'Add Service',
            'business_structure.view' => 'View Businesses',
            'business_structure.create' => 'Add Business',
            'business_identity.verify' => 'Verify Business Identity',
            'business_structure.lifecycle' => 'Manage Business Status',
            'business_structure.lifecycle_review' => 'Review Business Status Changes',
            'business_structure.closure_policy' => 'Configure Business Lifecycle Approval',
            'service_provider.migrate' => 'Change Service Provider',
            'organization_users.manage' => 'Manage Organization Users',
            'commercial.manage' => 'Manage Subscription and Billing',
            'organization_roles.approval_policy' => 'Configure Role Approvals',
            'provider_users.manage' => 'Manage Sub-Portal Users',
            'audit_trail.view' => 'View Audit Trail',
            'global_business_settings.view' => 'View Global Business Settings',
            'global_business_settings.manage' => 'Manage Global Business Settings',
            'provider.organizations.view' => 'View Associated Organizations',
            'mapping.initiate' => 'Start Business Mapping',
            'mapping.verify' => 'Verify Business Mapping',
            'mapping.confirm' => 'Confirm Business Mapping',
            'mapping.end' => 'End Business Mapping',
            'mapping.reject' => 'Reject Business Mapping',
            'mapping.withdraw' => 'Withdraw Mapping Request',
            'mapping.history.view' => 'View Mapping History',
            'clients.activate' => 'Activate Client Application',
            'organization_users.provision' => 'Add User',
            'organization_users.recover' => 'Recover User Account',
            'business_time_presentation.update' => 'Edit Time Display Settings',
            'business_calendar_presentation.date_format.update' => 'Edit Date Format',
            'business_calendar_presentation.working_days.update' => 'Edit Working Days',
            'business_calendar_presentation.week_start.update' => 'Edit Week Start',
            'business_number_presentation.negative_amount.update' => 'Edit Negative Amount Format',
            'entity_roles.manage' => 'Manage Roles',
        ];
        foreach ($labels as $code => $label) {
            DB::table('permission_definitions')->where('code', $code)->where('name', $code)
                ->update(['name' => $label, 'version' => DB::raw('version + 1')]);
        }
        foreach (['manage' => 'Manage Access Scope', 'approve' => 'Approve Scope Changes', 'future' => 'Grant Future Entity Scope'] as $action => $label) {
            DB::table('permission_definitions')->where('code', 'authorization_scope.'.$action)->where('name', 'Scope '.$action)
                ->update(['name' => $label, 'version' => DB::raw('version + 1')]);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Permission presentation labels are retained; use a reviewed forward correction.');
    }
};
