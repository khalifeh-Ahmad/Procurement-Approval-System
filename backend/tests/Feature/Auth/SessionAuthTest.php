<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SessionAuthTest extends TestCase
{
    use RefreshDatabase;

    private const FRONTEND = 'http://localhost:3000';

    public function test_login_from_the_frontend_origin_starts_a_session_and_returns_the_user(): void
    {
        $user = User::factory()->procurement()->create(['email' => 'p@example.test']);

        $this->withHeader('Origin', self::FRONTEND)
            ->postJson('/api/login', ['email' => 'p@example.test', 'password' => 'password'])
            ->assertOk()
            ->assertExactJson(['data' => [
                'id' => $user->id, 'name' => $user->name, 'email' => 'p@example.test', 'role' => 'PROCUREMENT',
            ]]);

        $this->assertAuthenticatedAs($user, 'web');
        $this->getJson('/api/me')->assertOk()->assertJsonPath('data.role', 'PROCUREMENT');
    }

    public function test_wrong_password_is_a_422_and_does_not_authenticate(): void
    {
        User::factory()->create(['email' => 'e@example.test']);

        $response = $this->withHeader('Origin', self::FRONTEND)
            ->postJson('/api/login', ['email' => 'e@example.test', 'password' => 'wrong']);

        $this->assertApiError($response, 422, 'VALIDATION_FAILED')->assertJsonValidationErrors('email');
        $this->assertGuest('web');
    }

    public function test_login_from_a_non_stateful_origin_is_refused(): void
    {
        User::factory()->create(['email' => 'e@example.test']);

        $response = $this->withHeader('Origin', 'http://evil.example')
            ->postJson('/api/login', ['email' => 'e@example.test', 'password' => 'password']);

        $this->assertApiError($response, 403, 'STATEFUL_ORIGIN_REQUIRED');
        $this->assertGuest('web');
    }

    public function test_bearer_tokens_are_not_an_accepted_login_mechanism(): void
    {
        $user = User::factory()->create();

        // Even a well-formed token row planted directly in the database is refused, because
        // User does not use HasApiTokens and Sanctum only accepts tokens for such models.
        $plain = str_repeat('a', 40);
        $id = DB::table('personal_access_tokens')->insertGetId([
            'tokenable_type' => User::class, 'tokenable_id' => $user->id, 'name' => 'planted',
            'token' => hash('sha256', $plain), 'abilities' => '["*"]', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertFalse(method_exists($user, 'createToken'), 'No code path can issue tokens.');
        $this->assertApiError($this->withToken("$id|$plain")->getJson('/api/me'), 401, 'UNAUTHENTICATED');
    }

    public function test_login_is_throttled_after_five_attempts(): void
    {
        User::factory()->create(['email' => 'e@example.test']);

        for ($i = 0; $i < 5; $i++) {
            $this->withHeader('Origin', self::FRONTEND)
                ->postJson('/api/login', ['email' => 'e@example.test', 'password' => 'wrong'])
                ->assertStatus(422);
        }

        $response = $this->withHeader('Origin', self::FRONTEND)
            ->postJson('/api/login', ['email' => 'e@example.test', 'password' => 'password']);

        $this->assertApiError($response, 429, 'TOO_MANY_ATTEMPTS')->assertHeader('Retry-After');
    }

    public function test_me_without_a_session_is_401(): void
    {
        $this->assertApiError($this->getJson('/api/me'), 401, 'UNAUTHENTICATED');
    }

    public function test_me_returns_only_public_user_fields(): void
    {
        $user = User::factory()->manager()->create();

        $data = $this->actingAs($user)->getJson('/api/me')->assertOk()->json('data');

        $this->assertSame(['id', 'name', 'email', 'role'], array_keys($data));
    }

    public function test_logout_ends_the_session(): void
    {
        $user = User::factory()->create(['email' => 'e@example.test']);

        $this->withHeader('Origin', self::FRONTEND)
            ->postJson('/api/login', ['email' => 'e@example.test', 'password' => 'password'])->assertOk();

        $this->withHeader('Origin', self::FRONTEND)->postJson('/api/logout')->assertNoContent();

        $this->assertGuest('web');
        $this->app['auth']->forgetGuards();
        $this->assertApiError($this->getJson('/api/me'), 401, 'UNAUTHENTICATED');
    }

    public function test_csrf_mismatch_keeps_laravels_419_status_in_the_error_envelope(): void
    {
        // CSRF verification is disabled while running tests, so assert the rendering directly.
        $request = Request::create('/api/logout', 'POST', server: ['HTTP_ACCEPT' => 'application/json']);

        $response = $this->app[ExceptionHandler::class]->render($request, new TokenMismatchException);

        $this->assertSame(419, $response->getStatusCode());
        $this->assertSame('CSRF_TOKEN_MISMATCH', json_decode($response->getContent(), true)['code']);
    }
}
