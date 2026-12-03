<?php

namespace Tests\Feature\Api;

use App\Services\Learning\MethodLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\Support\CallsApi;
use Tests\TestCase;

/**
 * What an app reads when something goes wrong is the same body in every
 * environment. Debug mode is on throughout: its class, file, line and trace
 * stay out of the API's answers, and what failed is the log's to keep.
 */
class ErrorResponseTest extends TestCase
{
    use CallsApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpApi();
        config(['app.debug' => true]);
    }

    /** Only the debug details go: the status and its headers are what the app acts on. */
    public function test_a_refusal_keeps_its_status_and_headers(): void
    {
        $attempt = ['email' => 'mia@example.com', 'password' => 'wrong-password', 'device_name' => 'Pixel'];

        for ($i = 0; $i < 5; $i++) {
            $this->postJson(route('api.login'), $attempt)->assertUnprocessable();
        }

        $this->postJson(route('api.login'), $attempt)
            ->assertTooManyRequests()
            ->assertHeader('Retry-After')
            ->assertExactJson(['message' => 'Too Many Attempts.']);
    }

    /** An unexpected failure says nothing about itself, and still reaches the log. */
    public function test_an_unexpected_failure_names_nothing_and_is_still_reported(): void
    {
        Exceptions::fake();
        $this->mock(MethodLibrary::class)
            ->shouldReceive('all')
            ->andThrow(new RuntimeException('SQLSTATE[HY000]: no such table: method_notes'));

        $this->getJson(route('api.methods.index'))
            ->assertInternalServerError()
            ->assertExactJson(['message' => 'Server Error']);

        Exceptions::assertReported(RuntimeException::class);
    }

    /** A validation error is the app's to show field by field, so it keeps every field. */
    public function test_a_validation_error_keeps_its_fields(): void
    {
        $this->postJson(route('api.login'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password', 'device_name']);
    }
}
