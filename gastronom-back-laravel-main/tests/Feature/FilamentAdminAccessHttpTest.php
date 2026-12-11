<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FilamentAdminAccessHttpTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_access_admin_panel(): void
    {
        $this->get('/admin')
            ->assertRedirect();
    }

    public function test_allowed_user_can_access_admin_panel(): void
    {
        config()->set('admin.allowed_emails', [
            'admin@example.test',
        ]);

        $admin = User::factory()->create([
            'email' => 'admin@example.test',
        ]);

        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk();
    }

    public function test_unlisted_user_cannot_access_admin_panel(): void
    {
        config()->set('admin.allowed_emails', [
            'admin@example.test',
        ]);

        $user = User::factory()->create([
            'email' => 'other@example.test',
        ]);

        $this->actingAs($user)
            ->get('/admin')
            ->assertForbidden();
    }

    public function test_allowed_admin_can_view_transactions_list(): void
    {
        config()->set('admin.allowed_emails', [
            'admin@example.test',
        ]);

        $admin = User::factory()->create([
            'email' => 'admin@example.test',
        ]);

        $this->actingAs($admin)
            ->get('/admin/transactions')
            ->assertOk();
    }

    public function test_admin_cannot_open_transaction_mutation_pages(): void
    {
        config()->set('admin.allowed_emails', [
            'admin@example.test',
        ]);

        $admin = User::factory()->create([
            'email' => 'admin@example.test',
        ]);

        $this->actingAs($admin);

        $this->get('/admin/transactions/create')
            ->assertNotFound();

        $this->get('/admin/transactions/1/edit')
            ->assertNotFound();
    }
}
