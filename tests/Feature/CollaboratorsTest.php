<?php

namespace Tests\Feature;

use App\Enums\UserType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class CollaboratorsTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'type' => UserType::Admin->value,
            'email' => 'superadmin@clinigoo.ma',
        ]);
    }

    public function test_admin_can_list_collaborators(): void
    {
        User::factory()->count(3)->create([
            'type' => UserType::Admin->value,
        ]);
        User::factory()->count(2)->create([
            'type' => UserType::Patient->value,
        ]);

        $response = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/collaborators');

        $response->assertOk();
        $data = $response->json('data');
        $this->assertCount(User::where('type', UserType::Admin->value)->count(), $data);
        $this->assertSame(['admin'], array_values(array_unique(array_column($data, 'type'))));
    }

    public function test_admin_can_create_collaborator(): void
    {
        $payload = [
            'name' => 'Dr. Karim Tazi',
            'email' => 'karim.tazi@clinigoo.ma',
            'password' => 'SecurePass123!',
        ];

        $response = $this->actingAs($this->admin, 'admin')
            ->postJson('/api/admin/collaborators', $payload);

        $response->assertCreated();
        $this->assertDatabaseHas('users', [
            'name' => 'Dr. Karim Tazi',
            'email' => 'karim.tazi@clinigoo.ma',
            'type' => UserType::Admin->value,
        ]);
    }

    public function test_admin_can_update_collaborator(): void
    {
        $collaborator = User::factory()->create([
            'name' => 'Old Name',
            'email' => 'old@clinigoo.ma',
            'type' => UserType::Admin->value,
        ]);

        $response = $this->actingAs($this->admin, 'admin')
            ->putJson("/api/admin/collaborators/{$collaborator->id}", [
                'name' => 'Updated Name',
                'email' => 'updated@clinigoo.ma',
            ]);

        $response->assertOk();
        $this->assertDatabaseHas('users', [
            'id' => $collaborator->id,
            'name' => 'Updated Name',
            'email' => 'updated@clinigoo.ma',
        ]);
    }

    public function test_admin_can_delete_other_collaborator(): void
    {
        $collaborator = User::factory()->create([
            'type' => UserType::Admin->value,
        ]);

        $response = $this->actingAs($this->admin, 'admin')
            ->deleteJson("/api/admin/collaborators/{$collaborator->id}");

        $response->assertOk();
        $this->assertDatabaseMissing('users', [
            'id' => $collaborator->id,
        ]);
    }

    public function test_admin_cannot_delete_own_account(): void
    {
        $response = $this->actingAs($this->admin, 'admin')
            ->deleteJson("/api/admin/collaborators/{$this->admin->id}");

        $response->assertStatus(422);
        $this->assertDatabaseHas('users', [
            'id' => $this->admin->id,
        ]);
    }

    public function test_list_supports_the_admin_table_search_and_hides_secrets(): void
    {
        $match = User::factory()->create([
            'name' => 'Karim Tazi',
            'type' => UserType::Admin->value,
        ]);

        foreach (['search=karim', 'search[value]=karim'] as $search) {
            $response = $this->actingAs($this->admin, 'admin')
                ->getJson("/api/admin/collaborators?draw=1&start=0&length=10&{$search}")
                ->assertOk()
                ->assertJsonPath('recordsTotal', User::where('type', UserType::Admin->value)->count())
                ->assertJsonPath('recordsFiltered', 1)
                ->assertJsonPath('data.0.id', $match->id);

            $this->assertArrayNotHasKey('password', $response->json('data.0'));
        }

        foreach (['asc', 'desc'] as $direction) {
            $emails = $this->getJson("/api/admin/collaborators?sortBy=email&sortDir={$direction}")
                ->assertOk()->json('data.*.email');
            $expected = User::where('type', UserType::Admin->value)->orderBy('email', $direction)->pluck('email')->all();
            $this->assertSame($expected, $emails);
        }
    }

    public function test_new_collaborator_can_log_in_and_change_password(): void
    {
        $id = $this->actingAs($this->admin, 'admin')
            ->postJson('/api/admin/collaborators', [
                'name' => 'Dr. Karim Tazi',
                'email' => 'karim.tazi@clinigoo.ma',
                'password' => 'SecurePass123!',
            ])->assertCreated()->json('data.id');

        $login = fn (string $password) => $this->postJson('/api/admin/auth/login', [
            'email' => 'karim.tazi@clinigoo.ma',
            'password' => $password,
        ]);
        $login('SecurePass123!')->assertOk();
        $this->assertNotNull(User::findOrFail($id)->email_verified_at);

        $this->actingAs($this->admin, 'admin')
            ->putJson("/api/admin/collaborators/{$id}", [
                'name' => 'Dr. Karim Tazi',
                'email' => 'karim.tazi@clinigoo.ma',
                'password' => 'AnotherPass456!',
            ])->assertOk();

        $login('SecurePass123!')->assertUnauthorized();
        $login('AnotherPass456!')->assertOk();
    }

    public function test_invalid_collaborators_are_refused(): void
    {
        $this->actingAs($this->admin, 'admin')
            ->postJson('/api/admin/collaborators', [
                'name' => '',
                'email' => $this->admin->email,
                'password' => 'short',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'email', 'password']);
    }

    public function test_other_account_types_cannot_be_managed_as_collaborators(): void
    {
        $patient = User::factory()->create(['type' => UserType::Patient->value]);

        $this->actingAs($this->admin, 'admin');
        $this->getJson("/api/admin/collaborators/{$patient->id}")->assertNotFound();
        $this->putJson("/api/admin/collaborators/{$patient->id}", [])->assertNotFound();
        $this->deleteJson("/api/admin/collaborators/{$patient->id}")->assertNotFound();
        $this->assertModelExists($patient);
    }

    public function test_only_admins_can_access_collaborators(): void
    {
        $requests = [
            ['GET', '/api/admin/collaborators'],
            ['POST', '/api/admin/collaborators'],
            ['GET', "/api/admin/collaborators/{$this->admin->id}"],
            ['PUT', "/api/admin/collaborators/{$this->admin->id}"],
            ['DELETE', "/api/admin/collaborators/{$this->admin->id}"],
        ];
        $patient = User::factory()->create(['type' => UserType::Patient->value]);
        $token = Auth::guard('api')->login($patient);

        foreach ([[], ['Authorization' => "Bearer {$token}"]] as $headers) {
            foreach ($requests as [$method, $uri]) {
                Auth::forgetGuards();
                $this->json($method, $uri, [], $headers)->assertUnauthorized();
            }
        }

        $this->assertModelExists($this->admin);
    }
}
