<?php

namespace Tests\Feature;

use App\Filament\Resources\EmailBatchResource\Pages\CreateEmailBatch;
use App\Models\EmailBatch;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\CreatesBatches;
use Tests\TestCase;

class CreateEmailBatchTest extends TestCase
{
    use CreatesBatches, RefreshDatabase;

    public function test_batch_is_created_with_csv_rows_parsed_on_the_server(): void
    {
        Storage::fake('private');
        Filament::setCurrentPanel('admin');
        config(['massmess.panel_allowed_email_domains' => []]);

        $user = User::factory()->create();
        $smtp = $this->makeSmtp($user);
        $this->actingAs($user);

        $csv = UploadedFile::fake()->createWithContent('recipients.csv', "name,email\nAlice,alice@example.test\nBob,bob@example.test\n");

        Livewire::test(CreateEmailBatch::class)
            ->set('data.csv_file_path', $csv)
            ->assertSet('data.total_recipients', 2)
            ->assertSet('data.data_headers', ['name', 'email'])
            ->set('data.name', 'Newsletter')
            ->set('data.email_to', '[[email]]')
            ->set('data.email_subject', 'Hi [[name]]')
            ->set('data.email_body', '<p>Hi [[name]]</p>')
            ->set('data.smtp_configuration_id', $smtp->id)
            ->call('create')
            ->assertHasNoFormErrors();

        $batch = EmailBatch::sole();
        $this->assertSame($user->id, $batch->user_id);
        $this->assertSame('draft', $batch->status);
        $this->assertSame(2, $batch->total_recipients);
        $this->assertSame(['name', 'email'], $batch->data_headers);
        $this->assertSame('Alice', array_values($batch->data_rows)[0]['name']);
        $this->assertStringStartsWith("csv-uploads/{$user->id}/", $batch->csv_file_path);
        Storage::disk('private')->assertExists($batch->csv_file_path);
    }
}
