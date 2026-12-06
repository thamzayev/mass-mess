<?php

namespace Tests\Feature;

use App\Filament\Resources\EmailBatchResource;
use App\Filament\Resources\EmailResource;
use App\Filament\Resources\EmailTrackingEventResource;
use App\Filament\Resources\SmtpConfigurationResource;
use App\Filament\Resources\SmtpConfigurationResource\Pages\EditSmtpConfiguration;
use App\Filament\Resources\UserResource;
use App\Models\EmailTrackingEvent;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesBatches;
use Tests\TestCase;

class PanelAuthorizationTest extends TestCase
{
    use CreatesBatches, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['massmess.panel_allowed_email_domains' => ['example.test']]);
        Filament::setCurrentPanel('admin');
    }

    private function user(array $attributes = []): User
    {
        return User::factory()->create(['email' => fake()->unique()->userName().'@example.test'] + $attributes);
    }

    private function admin(): User
    {
        $admin = $this->user();
        $admin->forceFill(['is_admin' => true])->save();

        return $admin;
    }

    public function test_panel_access_is_limited_to_allowed_domains(): void
    {
        $outsider = User::factory()->create(['email' => 'someone@other.test']);

        $this->actingAs($outsider)->get('/admin')->assertForbidden();
        $this->actingAs($this->user())->get('/admin')->assertOk();
    }

    public function test_admins_can_sign_in_from_any_domain(): void
    {
        $admin = User::factory()->create(['email' => 'boss@other.test']);
        $admin->forceFill(['is_admin' => true])->save();

        $this->actingAs($admin)->get('/admin')->assertOk();
    }

    public function test_every_resource_page_renders_for_a_regular_user(): void
    {
        $user = $this->user();
        $batch = $this->makeBatch($user);
        $email = $this->makeEmail($batch);
        $smtp = $batch->smtpConfiguration;

        $this->actingAs($user);

        foreach ([
            EmailBatchResource::getUrl('index'),
            EmailBatchResource::getUrl('create'),
            EmailBatchResource::getUrl('view', ['record' => $batch]),
            EmailBatchResource::getUrl('edit', ['record' => $batch]),
            EmailResource::getUrl('index'),
            EmailResource::getUrl('edit', ['record' => $email]),
            SmtpConfigurationResource::getUrl('index'),
            SmtpConfigurationResource::getUrl('create'),
            SmtpConfigurationResource::getUrl('edit', ['record' => $smtp]),
            EmailTrackingEventResource::getUrl('index'),
        ] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_dashboard_widgets_render(): void
    {
        $user = $this->user();
        $this->makeBatch($user);
        $this->actingAs($user);

        foreach (glob(app_path('Filament/Widgets/*.php')) as $file) {
            Livewire::test('App\\Filament\\Widgets\\'.basename($file, '.php'))->assertOk();
        }
    }

    public function test_user_management_is_admin_only(): void
    {
        $this->actingAs($this->user())->get(UserResource::getUrl('index'))->assertForbidden();

        $admin = $this->admin();
        $this->actingAs($admin)->get(UserResource::getUrl('index'))->assertOk();
        $this->actingAs($admin)->get(UserResource::getUrl('create'))->assertOk();
        $this->actingAs($admin)->get(UserResource::getUrl('edit', ['record' => $this->user()]))->assertOk();
    }

    public function test_users_cannot_open_other_users_records(): void
    {
        $owner = $this->user();
        $batch = $this->makeBatch($owner);
        $email = $this->makeEmail($batch);

        $this->actingAs($this->user());

        $this->get(EmailBatchResource::getUrl('view', ['record' => $batch]))->assertNotFound();
        $this->get(EmailBatchResource::getUrl('edit', ['record' => $batch]))->assertNotFound();
        $this->get(EmailResource::getUrl('edit', ['record' => $email]))->assertNotFound();
        $this->get(SmtpConfigurationResource::getUrl('edit', ['record' => $batch->smtpConfiguration]))->assertNotFound();
    }

    public function test_tracking_events_are_scoped_to_the_owner(): void
    {
        $owner = $this->user();
        $batch = $this->makeBatch($owner);
        EmailTrackingEvent::create([
            'email_batch_id' => $batch->id,
            'recipient_identifier' => 'private-recipient@example.test',
            'type' => 'open',
            'tracked_at' => now(),
        ]);

        $this->actingAs($this->user())
            ->get(EmailTrackingEventResource::getUrl('index'))
            ->assertOk()
            ->assertDontSee('private-recipient@example.test');

        $this->actingAs($owner)
            ->get(EmailTrackingEventResource::getUrl('index'))
            ->assertSee('private-recipient@example.test');
    }

    public function test_smtp_password_is_never_sent_to_the_browser_and_kept_when_blank(): void
    {
        $user = $this->user();
        $smtp = $this->makeSmtp($user);

        $this->actingAs($user)
            ->get(SmtpConfigurationResource::getUrl('edit', ['record' => $smtp]))
            ->assertOk()
            ->assertDontSee('super-secret-smtp-password');

        Livewire::test(EditSmtpConfiguration::class, ['record' => $smtp->getRouteKey()])
            ->assertSet('data.password', null)
            ->set('data.name', 'Renamed')
            ->call('save')
            ->assertHasNoFormErrors();

        $smtp->refresh();
        $this->assertSame('Renamed', $smtp->name);
        $this->assertSame('super-secret-smtp-password', $smtp->password);
    }
}
