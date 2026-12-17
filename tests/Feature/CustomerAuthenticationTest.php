<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CustomerAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_register(): void
    {
        $response = $this->postJson('/customer/register', [
            'name' => 'Test Customer',
            'email' => 'customer@example.com',
            'password' => 'Password123',
            'phone' => '9800000001',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'success',
                'message',
                'token',
                'user' => ['id', 'name', 'email', 'phone'],
            ]);

        $this->assertDatabaseHas('users', [
            'email' => 'customer@example.com',
            'status' => 'active',
        ]);

        $user = User::where('email', 'customer@example.com')->firstOrFail();

        $this->assertTrue(
            Hash::check('Password123', $user->password)
        );
    }

    public function test_customer_cannot_register_with_duplicate_email(): void
    {
        User::create([
            'name' => 'Existing Customer',
            'email' => 'existing@example.com',
            'password' => 'Password123',
            'status' => 'active',
        ]);

        $response = $this->postJson('/customer/register', [
            'name' => 'Another Customer',
            'email' => 'existing@example.com',
            'password' => 'Password123',
        ]);

        $response->assertUnprocessable();
    }

    public function test_customer_can_login_with_email(): void
    {
        User::create([
            'name' => 'Test Customer',
            'email' => 'login@example.com',
            'password' => 'Password123',
            'status' => 'active',
        ]);

        $response = $this->postJson('/customer/login', [
            'login' => 'login@example.com',
            'password' => 'Password123',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['token', 'user']);
    }

    public function test_customer_cannot_login_with_wrong_password(): void
    {
        User::create([
            'name' => 'Test Customer',
            'email' => 'wrong-password@example.com',
            'password' => 'Password123',
            'status' => 'active',
        ]);

        $response = $this->postJson('/customer/login', [
            'login' => 'wrong-password@example.com',
            'password' => 'WrongPassword123',
        ]);

        $response->assertUnprocessable();
    }

    public function test_inactive_customer_cannot_login(): void
    {
        User::create([
            'name' => 'Inactive Customer',
            'email' => 'inactive@example.com',
            'password' => 'Password123',
            'status' => 'inactive',
        ]);

        $response = $this->postJson('/customer/login', [
            'login' => 'inactive@example.com',
            'password' => 'Password123',
        ]);

        $response->assertForbidden()
            ->assertJsonPath('success', false);
    }

    public function test_customer_can_logout_and_revoke_current_token(): void
    {
        $user = User::create([
            'name' => 'Logout Customer',
            'email' => 'logout@example.com',
            'password' => 'Password123',
            'status' => 'active',
        ]);

        $plainTextToken = $user->createToken('test-token')->plainTextToken;
        $tokenId = explode('|', $plainTextToken)[0];

        $response = $this->withToken($plainTextToken)
            ->postJson('/customer/logout');

        $response->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('personal_access_tokens', [
            'id' => $tokenId,
        ]);
    }

    public function test_guest_cannot_access_customer_profile(): void
    {
        $response = $this->getJson('/customer/profile');

        $response->assertUnauthorized();
    }

    public function test_inactive_customer_cannot_access_protected_customer_routes(): void
    {
        $user = User::create([
            'name' => 'Suspended Customer',
            'email' => 'suspended@example.com',
            'password' => 'Password123',
            'status' => 'suspended',
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/customer/profile');

        $response->assertForbidden()
            ->assertJsonPath('success', false);
    }
}
