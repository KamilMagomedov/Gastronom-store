<?php

namespace Tests\Unit;

use App\Models\User;
use Filament\Panel;
use Tests\TestCase;

class FilamentAdminAccessTest extends TestCase
{
    public function test_only_allowed_user_can_access_admin_panel(): void
    {
        config()->set('admin.allowed_emails', [
            'admin@example.test',
        ]);

        $panel = Panel::make()->id('admin');

        $admin = new User([
            'email' => 'admin@example.test',
        ]);

        $otherUser = new User([
            'email' => 'other@example.test',
        ]);

        $this->assertTrue($admin->canAccessPanel($panel));
        $this->assertFalse($otherUser->canAccessPanel($panel));
    }

    public function test_admin_panel_denies_access_without_allowlist(): void
    {
        config()->set('admin.allowed_emails', []);

        $panel = Panel::make()->id('admin');

        $user = new User([
            'email' => 'admin@example.test',
        ]);

        $this->assertFalse($user->canAccessPanel($panel));
    }

    public function test_admin_access_does_not_grant_other_panel_access(): void
    {
        config()->set('admin.allowed_emails', [
            'admin@example.test',
        ]);

        $otherPanel = Panel::make()->id('other');

        $admin = new User([
            'email' => 'admin@example.test',
        ]);

        $this->assertFalse($admin->canAccessPanel($otherPanel));
    }
}
