<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesBatches;
use Tests\TestCase;

class AttachmentDownloadTest extends TestCase
{
    use CreatesBatches, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Storage::disk('private')->put('personalized-attachments/batch_1/row_1/invoice.pdf', '%PDF-test');
    }

    private function emailOwnedBy(User $owner)
    {
        return $this->makeEmail($this->makeBatch($owner), [
            'attachments' => ['personalized-attachments/batch_1/row_1/invoice.pdf'],
        ]);
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $email = $this->emailOwnedBy(User::factory()->create());

        $this->get(route('attachments.download', ['email' => $email, 'index' => 0]))
            ->assertRedirect(route('filament.admin.auth.login'));
    }

    public function test_other_users_cannot_download(): void
    {
        $email = $this->emailOwnedBy(User::factory()->create());

        $this->actingAs(User::factory()->create())
            ->get(route('attachments.download', ['email' => $email, 'index' => 0]))
            ->assertForbidden();
    }

    public function test_owner_can_download(): void
    {
        $owner = User::factory()->create();
        $email = $this->emailOwnedBy($owner);

        $response = $this->actingAs($owner)
            ->get(route('attachments.download', ['email' => $email, 'index' => 0]));

        $response->assertOk();
        $this->assertStringContainsString('invoice.pdf', $response->headers->get('content-disposition'));
    }

    public function test_unknown_index_returns_not_found(): void
    {
        $owner = User::factory()->create();
        $email = $this->emailOwnedBy($owner);

        $this->actingAs($owner)
            ->get(route('attachments.download', ['email' => $email, 'index' => 5]))
            ->assertNotFound();
    }

    public function test_old_path_based_download_route_is_gone(): void
    {
        $this->get('/attachments/download?path=personalized-attachments/batch_1/row_1/invoice.pdf')
            ->assertNotFound();
    }
}
