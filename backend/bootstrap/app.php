<?php

declare(strict_types=1);

use App\Http\Middleware\ValidateOrganizationSession;
use App\Http\SafeExceptionDiagnostics;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        web: __DIR__.'/../routes/browser.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [ValidateOrganizationSession::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash([
            'current_password', 'password', 'password_confirmation', 'temporary_password',
            'new_password', 'new_password_confirmation', 'otp', 'authenticator_code',
            'code', 'activation_code', 'activation_token', 'token', 'secret', 'setup_key',
            'recovery_code', 'recovery_token', '_token',
        ]);

        // Do not pass the exception object to the logger: SQL bindings, previous
        // exceptions, messages and trace arguments can contain authentication secrets.
        $exceptions->report(function (Throwable $exception): bool {
            Log::error('application.exception', SafeExceptionDiagnostics::metadata($exception));

            return false;
        });

        $exceptions->render(function (Throwable $exception, Request $request) {
            if ($exception instanceof ValidationException || $exception instanceof AuthenticationException
                || $exception instanceof HttpResponseException) {
                return null;
            }

            $json = $request->is('api/*') || $request->expectsJson();
            $status = $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : 500;
            if ($status >= 500) {
                $message = SafeExceptionDiagnostics::serverMessage($status, $exception->getMessage());
                $headers = ['Cache-Control' => 'no-store'];
                if ($exception instanceof HttpExceptionInterface) {
                    foreach ($exception->getHeaders() as $name => $value) {
                        if (strcasecmp($name, 'Retry-After') === 0 && is_string($value) && ctype_digit($value)) {
                            $headers['Retry-After'] = $value;
                        }
                    }
                }

                return $json ? response()->json(['message' => $message], $status, $headers)
                    : response($message, $status, $headers);
            }

            if ($exception instanceof HttpExceptionInterface) {
                // Retain domain errors and protocol headers, without debug traces.
                $message = SafeExceptionDiagnostics::clientMessage(
                    $status, $exception->getMessage(), Response::$statusTexts[$status] ?? 'Request failed',
                );
                $response = $json ? response()->json(['message' => $message], $status, $exception->getHeaders())
                    : response($message, $status, $exception->getHeaders());

                return $response->header('Cache-Control', 'no-store');
            }

            return null;
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
