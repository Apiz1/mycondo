<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Residency;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ResidentProfileTest extends TestCase
{
    use RefreshDatabase;

    private Residency $residency;
    private User $resident;

    protected function setUp(): void
    {
        parent::setUp();

        $type = UnitType::create(['name' => 'Standard', 'monthly_fee' => 150]);
        $unit = Unit::create(['unit_type_id' => $type->id, 'block' => 'A', 'unit_number' => '1']);

        $this->resident = User::factory()->create(['role' => UserRole::Resident, 'name' => 'password']);
        $this->residency = Residency::create([
            'user_id' => $this->resident->id,
            'unit_id' => $unit->id,
            'relationship' => 'owner',
        ]);
    }

    public function test_committee_can_update_a_residents_name_and_phone(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => UserRole::Committee]));

        $this->patchJson("/api/v1/residencies/{$this->residency->id}/resident", [
            'name' => 'Aina Sofea',
            'phone' => '0123456789',
        ])->assertOk()->assertJsonPath('data.user.name', 'Aina Sofea');

        $this->assertDatabaseHas('users', ['id' => $this->resident->id, 'name' => 'Aina Sofea', 'phone' => '0123456789']);
    }

    public function test_email_and_role_cannot_be_changed_here(): void
    {
        $email = $this->resident->email;
        Sanctum::actingAs(User::factory()->create(['role' => UserRole::Committee]));

        $this->patchJson("/api/v1/residencies/{$this->residency->id}/resident", [
            'name' => 'Aina',
            'email' => 'hacker@example.com',
            'role' => 'admin',
        ])->assertOk();

        $fresh = $this->resident->fresh();
        $this->assertSame($email, $fresh->email);
        $this->assertSame(UserRole::Resident, $fresh->role);
    }

    public function test_a_name_is_required(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => UserRole::Committee]));

        $this->patchJson("/api/v1/residencies/{$this->residency->id}/resident", ['name' => ''])
            ->assertStatus(422);
    }

    public function test_a_resident_cannot_use_it(): void
    {
        Sanctum::actingAs($this->resident);

        $this->patchJson("/api/v1/residencies/{$this->residency->id}/resident", ['name' => 'Me'])
            ->assertForbidden();
    }
}