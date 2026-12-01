<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION cbms_validate_account_context()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            DECLARE
                conflicting_user uuid;
                expected_portal uuid;
                target_kind text;
                target_organization uuid;
            BEGIN
                PERFORM pg_advisory_xact_lock(hashtextextended('cbms:account-context:' || NEW.user_id::text, 0));
                -- Lock the shared User row after the advisory lock. This makes concurrent
                -- repeatable-read writers serialize or fail with a serialization error,
                -- rather than validating against an old transaction snapshot.
                UPDATE users SET id = id WHERE id = NEW.user_id;

                IF TG_TABLE_NAME = 'portal_user_accounts' THEN
                    SELECT portal_id INTO expected_portal
                    FROM portal_installation
                    WHERE id = 1 AND stage = 'ready';
                    IF expected_portal IS NULL OR NEW.portal_id <> expected_portal THEN
                        RAISE EXCEPTION 'Main Portal account must belong to the installed Main Portal';
                    END IF;
                    UPDATE business_identities SET id = id WHERE id = NEW.portal_id;
                    SELECT kind INTO target_kind FROM business_identities WHERE id = NEW.portal_id;
                    IF target_kind IS DISTINCT FROM 'Main Portal' THEN
                        RAISE EXCEPTION 'Main Portal account requires a Main Portal business identity';
                    END IF;
                    IF EXISTS (SELECT 1 FROM customer_accounts WHERE user_id = NEW.user_id)
                       OR EXISTS (SELECT 1 FROM provider_accounts WHERE user_id = NEW.user_id)
                       OR EXISTS (SELECT 1 FROM portal_installation WHERE id = 1 AND owner_user_id = NEW.user_id) THEN
                        RAISE EXCEPTION 'User already has a conflicting account context';
                    END IF;
                ELSIF TG_TABLE_NAME = 'provider_accounts' THEN
                    UPDATE business_identities SET id = id WHERE id = NEW.provider_id;
                    SELECT kind INTO target_kind FROM business_identities WHERE id = NEW.provider_id;
                    IF target_kind IS DISTINCT FROM 'Sub-Portal' THEN
                        RAISE EXCEPTION 'Provider account requires a Sub-Portal business identity';
                    END IF;
                    IF EXISTS (SELECT 1 FROM customer_accounts WHERE user_id = NEW.user_id)
                       OR EXISTS (SELECT 1 FROM portal_user_accounts WHERE user_id = NEW.user_id)
                       OR EXISTS (SELECT 1 FROM portal_installation WHERE id = 1 AND owner_user_id = NEW.user_id) THEN
                        RAISE EXCEPTION 'User already has a conflicting account context';
                    END IF;
                ELSIF TG_TABLE_NAME = 'customer_accounts' THEN
                    PERFORM 1 FROM customer_tenants WHERE id = NEW.tenant_id FOR UPDATE;
                    SELECT organization_id INTO target_organization
                    FROM customer_tenants
                    WHERE id = NEW.tenant_id;
                    IF target_organization IS NULL
                       OR NOT EXISTS (SELECT 1 FROM business_identities WHERE id = target_organization AND kind = 'Organization') THEN
                        RAISE EXCEPTION 'Customer account requires a tenant belonging to an Organization';
                    END IF;
                    IF EXISTS (SELECT 1 FROM provider_accounts WHERE user_id = NEW.user_id)
                       OR EXISTS (SELECT 1 FROM portal_user_accounts WHERE user_id = NEW.user_id)
                       OR EXISTS (SELECT 1 FROM portal_installation WHERE id = 1 AND owner_user_id = NEW.user_id) THEN
                        RAISE EXCEPTION 'User already has a conflicting account context';
                    END IF;
                END IF;

                RETURN NEW;
            END;
            $function$;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION cbms_validate_business_context()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                UPDATE business_identities SET id = id WHERE id = NEW.id;
                IF NEW.kind IS DISTINCT FROM OLD.kind THEN
                    IF NEW.kind IS DISTINCT FROM 'Main Portal' AND EXISTS (SELECT 1 FROM portal_installation WHERE portal_id = NEW.id) THEN
                        RAISE EXCEPTION 'Installed portal must remain a Main Portal business identity';
                    END IF;
                    IF NEW.kind IS DISTINCT FROM 'Sub-Portal' AND EXISTS (SELECT 1 FROM provider_accounts WHERE provider_id = NEW.id) THEN
                        RAISE EXCEPTION 'Provider account business must remain a Sub-Portal';
                    END IF;
                    IF NEW.kind IS DISTINCT FROM 'Organization' AND EXISTS (SELECT 1 FROM customer_tenants WHERE organization_id = NEW.id) THEN
                        RAISE EXCEPTION 'Customer tenant organization must remain an Organization';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $function$;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION cbms_validate_tenant_context()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                PERFORM 1 FROM customer_tenants WHERE id = NEW.id FOR UPDATE;
                PERFORM 1 FROM business_identities WHERE id = NEW.organization_id FOR UPDATE;
                PERFORM 1 FROM business_identities WHERE id = NEW.provider_id FOR UPDATE;
                IF NOT EXISTS (SELECT 1 FROM business_identities WHERE id = NEW.organization_id AND kind = 'Organization') THEN
                    RAISE EXCEPTION 'Customer tenant requires an Organization';
                END IF;
                IF NOT EXISTS (SELECT 1 FROM business_identities WHERE id = NEW.provider_id AND kind IN ('Main Portal', 'Sub-Portal')) THEN
                    RAISE EXCEPTION 'Customer tenant requires an eligible service provider';
                END IF;
                RETURN NEW;
            END;
            $function$;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION cbms_validate_owner_context()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                IF NEW.stage = 'ready' AND NEW.owner_user_id IS NULL THEN
                    RAISE EXCEPTION 'Ready Main Portal installation requires an Owner Account';
                END IF;
                IF NEW.owner_user_id IS NULL THEN
                    RETURN NEW;
                END IF;
                PERFORM pg_advisory_xact_lock(hashtextextended('cbms:account-context:' || NEW.owner_user_id::text, 0));
                UPDATE users SET id = id WHERE id = NEW.owner_user_id;
                IF EXISTS (SELECT 1 FROM customer_accounts WHERE user_id = NEW.owner_user_id)
                   OR EXISTS (SELECT 1 FROM provider_accounts WHERE user_id = NEW.owner_user_id)
                   OR EXISTS (SELECT 1 FROM portal_user_accounts WHERE user_id = NEW.owner_user_id) THEN
                    RAISE EXCEPTION 'Installed Owner cannot have another account context';
                END IF;
                IF NEW.portal_id IS NULL
                   OR NOT EXISTS (SELECT 1 FROM business_identities WHERE id = NEW.portal_id AND kind = 'Main Portal') THEN
                    RAISE EXCEPTION 'Installed Owner requires a Main Portal installation';
                END IF;
                RETURN NEW;
            END;
            $function$;
        SQL);

        DB::unprepared('CREATE CONSTRAINT TRIGGER cbms_business_context_kind AFTER UPDATE OF kind ON business_identities DEFERRABLE INITIALLY IMMEDIATE FOR EACH ROW EXECUTE FUNCTION cbms_validate_business_context()');
        DB::unprepared('CREATE CONSTRAINT TRIGGER cbms_tenant_context_kind AFTER INSERT OR UPDATE OF organization_id, provider_id ON customer_tenants DEFERRABLE INITIALLY IMMEDIATE FOR EACH ROW EXECUTE FUNCTION cbms_validate_tenant_context()');
        DB::unprepared('CREATE CONSTRAINT TRIGGER cbms_portal_account_context AFTER INSERT OR UPDATE OF user_id, portal_id ON portal_user_accounts DEFERRABLE INITIALLY IMMEDIATE FOR EACH ROW EXECUTE FUNCTION cbms_validate_account_context()');
        DB::unprepared('CREATE CONSTRAINT TRIGGER cbms_provider_account_context AFTER INSERT OR UPDATE OF user_id, provider_id ON provider_accounts DEFERRABLE INITIALLY IMMEDIATE FOR EACH ROW EXECUTE FUNCTION cbms_validate_account_context()');
        DB::unprepared('CREATE CONSTRAINT TRIGGER cbms_customer_account_context AFTER INSERT OR UPDATE OF user_id, tenant_id ON customer_accounts DEFERRABLE INITIALLY IMMEDIATE FOR EACH ROW EXECUTE FUNCTION cbms_validate_account_context()');
        DB::unprepared('CREATE CONSTRAINT TRIGGER cbms_owner_account_context AFTER INSERT OR UPDATE OF stage, owner_user_id, portal_id ON portal_installation DEFERRABLE INITIALLY IMMEDIATE FOR EACH ROW EXECUTE FUNCTION cbms_validate_owner_context()');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS cbms_business_context_kind ON business_identities');
        DB::unprepared('DROP TRIGGER IF EXISTS cbms_tenant_context_kind ON customer_tenants');
        DB::unprepared('DROP TRIGGER IF EXISTS cbms_portal_account_context ON portal_user_accounts');
        DB::unprepared('DROP TRIGGER IF EXISTS cbms_provider_account_context ON provider_accounts');
        DB::unprepared('DROP TRIGGER IF EXISTS cbms_customer_account_context ON customer_accounts');
        DB::unprepared('DROP TRIGGER IF EXISTS cbms_owner_account_context ON portal_installation');
        DB::unprepared('DROP FUNCTION IF EXISTS cbms_validate_account_context()');
        DB::unprepared('DROP FUNCTION IF EXISTS cbms_validate_business_context()');
        DB::unprepared('DROP FUNCTION IF EXISTS cbms_validate_tenant_context()');
        DB::unprepared('DROP FUNCTION IF EXISTS cbms_validate_owner_context()');
    }
};
