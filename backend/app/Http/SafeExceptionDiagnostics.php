<?php

declare(strict_types=1);

namespace App\Http;

use Throwable;

final class SafeExceptionDiagnostics
{
    /** @return array{exception_type: string, source_file: string, source_line: int} */
    public static function metadata(Throwable $exception): array
    {
        return [
            'exception_type' => $exception::class,
            'source_file' => basename($exception->getFile()),
            'source_line' => $exception->getLine(),
        ];
    }

    public static function clientMessage(int $status, string $message, string $fallback): string
    {
        // Framework routing exceptions can include raw request paths. Only the
        // existing domain-specific not-found messages may override the fallback.
        if ($status === 404 && ! in_array($message, [
            'The Desktop client is not registered.',
            'The Mobile client is not registered.',
            'User not found.',
            'The usage limit is not registered.',
        ], true)) {
            return $fallback;
        }

        if ($status === 405) {
            return $fallback;
        }

        return $message !== '' ? $message : $fallback;
    }

    public static function serverMessage(int $status, string $message): string
    {
        // Only existing, explicitly reviewed service-unavailable messages are public.
        if ($status === 503 && in_array($message, [
            'Password verification is temporarily unavailable.',
            'Postal reference data is unavailable.',
            'External legal verification is unavailable.',
            'External legal verification returned an invalid response.',
        ], true)) {
            return $message;
        }

        return $status === 503 ? 'Service Unavailable' : 'Server Error';
    }
}
