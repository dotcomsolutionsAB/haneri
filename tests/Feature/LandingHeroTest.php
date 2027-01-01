<?php

namespace Tests\Feature;

use App\Http\Controllers\SettingController;
use App\Models\SettingModel;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CheckoutSchema;
use Tests\TestCase;

class LandingHeroTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
        ]);
        CheckoutSchema::build();
    }

    public function test_site_config_defaults_to_the_seasonal_images(): void
    {
        $this->getJson('/api/site/config')
            ->assertOk()
            ->assertJsonPath('data.landing_hero', 'seasonal');
    }

    public function test_admin_can_switch_back_to_the_current_hero(): void
    {
        Sanctum::actingAs($this->user('customer'));
        $this->putJson('/api/settings/landing-hero', ['mode' => 'current'])->assertForbidden();

        Sanctum::actingAs($this->user('admin'));
        $this->putJson('/api/settings/landing-hero', ['mode' => 'banner'])->assertStatus(422);
        $this->putJson('/api/settings/landing-hero', ['mode' => 'current'])
            ->assertOk()
            ->assertJsonPath('data.mode', 'current');

        $this->getJson('/api/site/config')->assertJsonPath('data.landing_hero', 'current');
        $this->getJson('/api/settings/landing-hero')->assertOk()->assertJsonPath('data.mode', 'current');

        $this->putJson('/api/settings/landing-hero', ['mode' => 'seasonal'])->assertOk();
        $this->assertSame('seasonal', SettingController::landingHero()['mode']);
        $this->assertSame(1, SettingModel::where('key', SettingController::LANDING_HERO_KEY)->count());
    }

    private function user(string $role): User
    {
        static $n = 0;
        $n++;

        return User::create([
            'name' => 'User '.$n,
            'email' => "hero{$n}@example.com",
            'password' => 'secret-pass-123',
            'mobile' => '7'.str_pad((string) $n, 9, '0', STR_PAD_LEFT),
            'role' => $role,
        ]);
    }
}
