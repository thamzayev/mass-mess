<?php

namespace Tests\Feature;

use App\Models\ScheduledNotification;
use App\Services\Notifications\AiTemplateException;
use App\Services\Notifications\AiTemplateGenerator;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiTemplateGeneratorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.gemini.key' => 'test-key', 'massmess.scheduled_notifications.ai_sample_rows' => 2]);
    }

    private function answer(string $text, string $finishReason = 'STOP'): void
    {
        Http::fake(['*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => $text]]], 'finishReason' => $finishReason]],
        ])]);
    }

    private function generate(array $rows = [], ?array $current = null): array
    {
        return app(AiTemplateGenerator::class)->generate(
            'Remind them.', ['EMAIL', 'DOC_ID', 'NOTE'], $rows, ScheduledNotification::MODE_PER_ROW, null, ['EMAIL'], $current,
        );
    }

    public function test_accepts_json_in_a_code_fence_and_flags_unknown_placeholders(): void
    {
        $this->answer("```json\n".json_encode([
            'subject' => 'Document [[ DOC_ID ]]',
            'body' => '<p onclick="x()">Hello [[ NAME ]], document [[ doc_id ]] is waiting. [[ IF NOTE ]][[ NOTE ]][[ ENDIF ]] [[ _run_date ]]</p>',
        ])."\n```");

        $result = $this->generate();

        $this->assertSame('Document [[ DOC_ID ]]', $result['subject']);
        $this->assertStringNotContainsString('onclick', $result['body']);
        $this->assertSame(['Placeholders that are not query columns: [[ NAME ]].'], $result['warnings']);
    }

    public function test_sends_only_the_configured_number_of_sample_rows_and_the_current_template(): void
    {
        $this->answer(json_encode(['subject' => 'S', 'body' => '<p>[[ DOC_ID ]]</p>']));
        $rows = [
            ['EMAIL' => 'a@example.test', 'DOC_ID' => 1, 'NOTE' => str_repeat('x', 500), 'SECRET' => 'hidden'],
            ['EMAIL' => 'b@example.test', 'DOC_ID' => 2, 'NOTE' => null, 'SECRET' => 'hidden'],
            ['EMAIL' => 'c@example.test', 'DOC_ID' => 3, 'NOTE' => null, 'SECRET' => 'hidden'],
        ];

        $this->generate($rows, ['subject' => 'Old subject', 'body' => '<p>Old body</p>']);

        Http::assertSent(function (Request $request) {
            $message = $request['contents'][0]['parts'][0]['text'];

            return str_contains($message, 'Sample rows (2 of 3')
                && str_contains($message, 'b@example.test')
                && ! str_contains($message, 'c@example.test')
                && ! str_contains($message, 'hidden') // only query columns
                && ! str_contains($message, str_repeat('x', 201)) // long values shortened
                && str_contains($message, '<p>Old body</p>')
                && $request['generationConfig']['responseMimeType'] === 'application/json';
        });
    }

    public function test_reports_incomplete_answers(): void
    {
        $this->answer('{"subject": "Doc', 'MAX_TOKENS');

        $this->expectException(AiTemplateException::class);
        $this->expectExceptionMessage('too long');

        $this->generate();
    }

    public function test_requires_an_api_key(): void
    {
        config(['services.gemini.key' => '']);
        Http::fake();

        try {
            $this->generate();
            $this->fail('Expected an exception.');
        } catch (AiTemplateException $e) {
            $this->assertStringContainsString('GEMINI_API_KEY', $e->getMessage());
        }

        Http::assertNothingSent();
    }
}
