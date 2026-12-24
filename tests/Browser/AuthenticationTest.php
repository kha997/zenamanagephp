<?php

declare(strict_types=1);

namespace Tests\Browser;

use App\Mail\PasswordResetEmail;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Password;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

/**
 * Browser testing cho Authentication.
 */
class AuthenticationTest extends DuskTestCase
{
    use DatabaseMigrations;

    /**
     * Test login with valid credentials.
     */
    public function test_login_with_valid_credentials()
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => 'test@example.com',
        ]);

        $this->browse(function (Browser $browser) use ($user) {
            $browser->visit('/login')
                    ->type('email', $user->email)
                    ->type('password', 'password')
                    ->press('Login')
                    ->waitForLocation('/dashboard')
                    ->assertPathIs('/dashboard')
                    ->assertSee('Dashboard');
        });
    }

    /**
     * Test login with invalid credentials.
     */
    public function test_login_with_invalid_credentials()
    {
        $this->browse(function (Browser $browser) {
            $browser->visit('/login')
                    ->type('email', 'invalid@example.com')
                    ->type('password', 'wrongpassword')
                    ->press('Login')
                    ->waitForText('These credentials do not match our records')
                    ->assertSee('These credentials do not match our records')
                    ->assertPathIs('/login');
        });
    }

    /**
     * Test logout functionality.
     */
    public function test_logout_functionality()
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create(['tenant_id' => $tenant->id]);

        $this->browse(function (Browser $browser) use ($user) {
            $browser->loginAs($user)
                    ->visit('/dashboard')
                    ->clickLink('Logout')
                    ->waitForLocation('/login')
                    ->assertPathIs('/login')
                    ->visit('/dashboard')
                    ->assertPathIs('/login'); // Should redirect to login
        });
    }

    /**
     * Test registration flow.
     */
    public function test_user_registration()
    {
        $this->browse(function (Browser $browser) {
            $browser->visit('/register')
                    ->type('name', 'Test User')
                    ->type('email', 'newuser@example.com')
                    ->type('password', 'password123')
                    ->type('password_confirmation', 'password123')
                    ->press('Register')
                    ->waitForLocation('/dashboard')
                    ->assertPathIs('/dashboard')
                    ->assertSee('Test User');
        });
    }

    /**
     * Test password reset flow.
     */
    public function test_password_reset_flow()
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => 'reset@example.com',
        ]);

        $this->browse(function (Browser $browser) use ($user) {
            $browser->visit('/login')
                    ->clickLink('Forgot Password?')
                    ->waitForLocation('/password/reset')
                    ->type('email', $user->email)
                    ->press('Send Password Reset Link')
                    ->waitForText('We have emailed your password reset link')
                    ->assertSee('We have emailed your password reset link');
        });
    }

    /**
     * Test the link of a forgotten password: the page reads it from the address, keeps it over an error, and it works once.
     */
    public function test_password_reset_link_sets_a_new_password()
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => 'reset+link@example.com',
        ]);
        $this->artisan('production:rbac')->assertExitCode(0);
        $user->roles()->attach(Role::where('name', 'Project Manager')->firstOrFail()->id);
        $link = (new PasswordResetEmail($user->email, Password::createToken($user)))->resetUrl;
        $path = substr($link, strpos($link, '/password/reset/new'));

        $this->browse(function (Browser $browser) use ($user, $path) {
            $browser->visit('/password/reset/new')
                    ->waitForText('This link is incomplete')
                    ->assertMissing('#new-password-form')
                    ->visit('/login')
                    ->visit('/password/reset/new#token=older-link&email=older%40example.com')
                    ->waitFor('#new-password-form')
                    ->assertInputValue('email', 'older@example.com')
                    ->visit($path) // same page: only the part after the # changes
                    ->waitUntil("document.getElementById('email').value === '{$user->email}'")
                    ->assertScript('window.location.hash', '')
                    ->type('password', 'weak')
                    ->type('password_confirmation', 'weak')
                    ->press('Change Password')
                    ->waitForText('Password must be at least 8 characters.')
                    ->assertInputValue('email', $user->email)
                    ->type('password', 'New-pass-22!')
                    ->type('password_confirmation', 'New-pass-22!')
                    ->press('Change Password')
                    ->waitForText('Your password has been changed.')
                    ->assertPathIs('/login')
                    ->type('email', $user->email)
                    ->type('password', 'New-pass-22!')
                    ->press('Login')
                    ->waitForLocation('/app/today')
                    ->assertPathIs('/app/today');
        });
    }

    /**
     * OWN-2026-024 S0.26: an account without a role used to be sent between /login and /app/today until the browser gave up.
     */
    public function test_an_account_without_a_role_gets_a_page_and_can_sign_out(): void
    {
        $user = User::factory()->create([
            'tenant_id' => Tenant::factory()->create()->id,
            'password' => bcrypt('Zs-mat-khau-1'),
            'is_active' => true,
        ]);

        $this->browse(function (Browser $browser) use ($user) {
            $browser->logout()
                ->visit('/login')
                ->type('email', $user->email)
                ->type('password', 'Zs-mat-khau-1')
                ->press('Login')
                ->waitForText('Chưa có quyền truy cập')
                ->assertPathIs('/app/no-access')
                ->visit('/projects')
                ->waitForText('Chưa có quyền truy cập')
                ->clickLink('Về trang Hôm nay')
                ->waitForText('Chưa có quyền truy cập')
                ->screenshot('s26-no-access')
                ->press('Đăng xuất')
                ->waitForLocation('/login')
                ->assertGuest();
        });
    }
}
