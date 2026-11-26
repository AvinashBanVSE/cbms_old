<?php

declare(strict_types=1);

namespace App\Accounts;

/** Authentication protocol receipts are not business data or clearance grants. */
final class CredentialProjection
{
    public const USER_ATTRIBUTES = [
        'id', 'code', 'email', 'username', 'mobile_number',
        'email_login_enabled', 'username_login_enabled', 'mobile_login_enabled',
    ];

    public const DEVICE_ATTRIBUTES = [
        'id', 'client_id', 'scope', 'user_id', 'device_label', 'state', 'activated_at', 'revoked_at',
    ];

    public static function desktopCode(array $result): array
    {
        return self::receipt($result, ['client_id', 'tenant_id', 'code']);
    }

    public static function desktopActivation(array $result): array
    {
        return self::receipt($result, ['instance_id', 'tenant_id', 'activation_token']);
    }

    public static function mobileActivation(array $result): array
    {
        return self::receipt($result, ['instance_id', 'activation_token']);
    }

    public static function device(array $row): array
    {
        $result = [];
        foreach (self::DEVICE_ATTRIBUTES as $field) {
            $value = $row[$field] ?? null;
            if (array_key_exists($field, $row) && ($value === null || is_string($value))) {
                $result[$field] = $value;
            }
        }

        return $result;
    }

    /** Only explicitly named, non-empty string values may leave a credential exchange. */
    private static function receipt(array $result, array $fields): array
    {
        $receipt = [];
        foreach ($fields as $field) {
            $value = $result[$field] ?? null;
            if (! is_string($value) || $value === '') {
                throw new \LogicException('Invalid credential protocol receipt.');
            }
            $receipt[$field] = $value;
        }

        return $receipt;
    }
}
