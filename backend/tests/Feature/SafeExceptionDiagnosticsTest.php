<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

final class SafeExceptionDiagnosticsTest extends TestCase
{
    public function test_debug_api_exception_does_not_disclose_message_or_sql_bindings(): void
    {
        config(['app.debug' => true]);
        Log::spy();
        Route::post('/api/test-diagnostics', static function (): never {
            throw new QueryException('sqlite', 'insert into example values (?)', ['test-only-secret-binding'], new RuntimeException('test-only-secret-cause'));
        });

        $response = $this->postJson('/api/test-diagnostics', ['password' => 'test-only-secret-input']);
        $response->assertStatus(500)->assertExactJson(['message' => 'Server Error']);
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        Log::shouldHaveReceived('error')->once()->with('application.exception', \Mockery::on(static fn (array $context): bool =>
            array_keys($context) === ['exception_type', 'source_file', 'source_line']
            && $context['exception_type'] === QueryException::class
            && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'test-only-secret')));
    }

    public function test_domain_and_validation_errors_preserve_public_contract_without_debug_trace(): void
    {
        config(['app.debug' => true]);
        Route::get('/api/test-domain-error', static fn () => abort(409, 'Reload the record.'));
        Route::post('/api/test-validation-error', static fn (Request $request) => $request->validate(['password' => 'required|string']));

        $this->getJson('/api/test-domain-error')->assertConflict()->assertExactJson(['message' => 'Reload the record.']);
        $this->postJson('/api/test-validation-error')->assertUnprocessable()->assertJsonValidationErrors('password')->assertJsonMissingPath('trace');
    }

    public function test_unavailable_message_and_retry_header_are_preserved(): void
    {
        Route::get('/api/test-unavailable', static fn () => abort(503, 'Password verification is temporarily unavailable.', ['Retry-After' => '30']));
        $this->getJson('/api/test-unavailable')->assertStatus(503)->assertHeader('Retry-After', '30')
            ->assertExactJson(['message' => 'Password verification is temporarily unavailable.']);
    }

    public function test_routing_errors_do_not_disclose_request_paths(): void
    {
        config(['app.debug' => true]);
        Route::get('/api/test-method-only', static fn () => response()->json([]));
        $this->getJson('/api/unknown-test-only-secret')->assertNotFound()->assertExactJson(['message' => 'Not Found']);
        $this->postJson('/api/test-method-only')->assertStatus(405)->assertExactJson(['message' => 'Method Not Allowed']);
        Route::get('/api/test-missing-client', static fn () => abort(404, 'The Desktop client is not registered.'));
        $this->getJson('/api/test-missing-client')->assertNotFound()->assertExactJson(['message' => 'The Desktop client is not registered.']);
    }

    public function test_non_json_server_errors_do_not_expose_debug_details(): void
    {
        config(['app.debug' => true]);
        Route::get('/test-html-diagnostics', static function (): never {
            throw new RuntimeException('test-only-secret');
        });
        $this->get('/test-html-diagnostics')->assertStatus(500)->assertSeeText('Server Error')->assertDontSee('test-only-secret');
    }

    public function test_html_validation_never_flashes_known_credential_inputs(): void
    {
        Route::middleware('web')->post('/test-credential-flash', static fn (Request $request) => $request->validate(['required_field' => 'required']));
        $this->from('/test-form')->post('/test-credential-flash', [
            'password' => 'test-only-password', 'temporary_password' => 'test-only-temporary',
            'otp' => '123456', 'code' => 'test-only-code', 'activation_token' => 'test-only-token',
            'name' => 'Ordinary input',
        ])->assertRedirect('/test-form');

        self::assertSame(['name' => 'Ordinary input'], session()->getOldInput());
    }
}
