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

class UnitManagementTest extends TestCase
{
    use RefreshDatabase;

    private UnitType $type;

    protected function setUp(): void
    {
        parent::setUp();

        $this->type = UnitType::create(['name' => 'Standard', 'monthly_fee' => 150]);
    }

    private function as(UserRole $role): User
    {
        $user = User::factory()->create(['role' => $role]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function payload(array $overrides = []): array
    {
        return array_merge(['unit_type_id' => $this->type->id, 'block' => 'B', 'unit_number' => '12'], $overrides);
    }

    public function test_committee_and_admin_can_create_a_unit(): void
    {
        foreach ([UserRole::Committee, UserRole::Admin] as $i => $role) {
            $this->as($role);

            $this->postJson('/api/v1/units', $this->payload(['unit_number' => (string) (10 + $i)]))
                ->assertCreated()
                ->assertJsonPath('data.block', 'B');
        }

        $this->assertDatabaseCount('units', 2);
    }

    public function test_a_resident_cannot_manage_units(): void
    {
        $this->as(UserRole::Resident);

        $this->postJson('/api/v1/units', $this->payload())->assertForbidden();
        $this->assertDatabaseCount('units', 0);
    }

    public function test_a_unit_needs_a_valid_type_and_number(): void
    {
        $this->as(UserRole::Committee);

        $this->postJson('/api/v1/units', ['unit_type_id' => 999])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['unit_type_id', 'unit_number']);
    }

    public function test_the_same_block_and_number_cannot_be_added_twice(): void
    {
        $this->as(UserRole::Committee);

        $this->postJson('/api/v1/units', $this->payload())->assertCreated();
        $this->postJson('/api/v1/units', $this->payload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('unit_number');
    }

    public function test_a_unit_can_be_updated(): void
    {
        $unit = Unit::create(['unit_type_id' => $this->type->id, 'block' => 'A', 'unit_number' => '1']);
        $this->as(UserRole::Committee);

        $this->putJson("/api/v1/units/{$unit->id}", ['block' => 'A', 'unit_number' => '99'])
            ->assertOk()
            ->assertJsonPath('data.unit_number', '99');
    }

    public function test_a_unit_with_residents_cannot_be_deleted_but_an_empty_one_can(): void
    {
        $occupied = Unit::create(['unit_type_id' => $this->type->id, 'block' => 'A', 'unit_number' => '1']);
        $empty = Unit::create(['unit_type_id' => $this->type->id, 'block' => 'A', 'unit_number' => '2']);

        $resident = User::factory()->create(['role' => UserRole::Resident]);
        Residency::create(['user_id' => $resident->id, 'unit_id' => $occupied->id, 'relationship' => 'owner']);

        $this->as(UserRole::Committee);

        $this->deleteJson("/api/v1/units/{$occupied->id}")->assertStatus(409);
        $this->deleteJson("/api/v1/units/{$empty->id}")->assertNoContent();

        $this->assertDatabaseHas('units', ['id' => $occupied->id]);
        $this->assertDatabaseMissing('units', ['id' => $empty->id]);
    }
}