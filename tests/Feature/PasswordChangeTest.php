<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PasswordChangeTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(): User
    {
        return User::factory()->create(['role' => UserRole::Resident, 'status' => 'active', 'password' => 'old-password-1']);
    }

    public function test_a_user_can_change_their_password_and_log_in_with_the_new_one(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        $this->patchJson('/api/v1/me/password', [
            'current_password' => 'old-password-1',
            'password' => 'new-password-2',
        ])->assertOk();

        $this->assertDatabaseHas('activity_logs', ['action' => 'auth.password_changed', 'user_id' => $user->id]);

        $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'new-password-2'])->assertOk();
        $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'old-password-1'])->assertUnprocessable();
    }

    public function test_the_current_password_must_be_correct(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        $this->patchJson('/api/v1/me/password', [
            'current_password' => 'not-my-password',
            'password' => 'new-password-2',
        ])->assertUnprocessable()->assertJsonValidationErrors('current_password');

        $this->assertTrue(\Hash::check('old-password-1', $user->fresh()->password));
    }

    public function test_the_new_password_must_be_different_and_long_enough(): void
    {
        Sanctum::actingAs($this->makeUser());

        $this->patchJson('/api/v1/me/password', ['current_password' => 'old-password-1', 'password' => 'old-password-1'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');

        $this->patchJson('/api/v1/me/password', ['current_password' => 'old-password-1', 'password' => 'short'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
    }

    public function test_other_sessions_are_ended_but_the_current_one_stays(): void
    {
        $user = $this->makeUser();
        $user->createToken('other-device');
        $current = $user->createToken('this-device');

        $this->withHeader('Authorization', 'Bearer '.$current->plainTextToken)
            ->patchJson('/api/v1/me/password', ['current_password' => 'old-password-1', 'password' => 'new-password-2'])
            ->assertOk();

        $this->assertSame(1, $user->tokens()->count());
        $this->assertSame($current->accessToken->id, $user->tokens()->first()->id);
    }

    public function test_guests_cannot_change_a_password(): void
    {
        $this->patchJson('/api/v1/me/password', ['current_password' => 'x', 'password' => 'y'])->assertUnauthorized();
    }
}