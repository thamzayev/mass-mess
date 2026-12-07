<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One execution of a scheduled notification, and the e-mails it produced.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduled_notification_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('scheduled_notification_id')->constrained()->cascadeOnDelete();
            $table->string('trigger', 16); // schedule | manual
            $table->string('status', 32); // running, sending, completed, completed_with_errors, no_data, failed
            $table->timestamp('scheduled_for')->nullable();
            $table->timestamp('window_start')->nullable(); // value of :last_run_at
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('rows_fetched')->default(0);
            $table->unsignedInteger('rows_skipped')->default(0); // already sent (unique key)
            $table->unsignedInteger('emails_count')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamps();

            // Explicit short name: MySQL limits identifiers to 64 characters.
            $table->index(['scheduled_notification_id', 'started_at'], 'sn_runs_notification_started_index');
        });

        // E-mails now belong either to a CSV batch or to a notification run.
        Schema::table('emails', function (Blueprint $table) {
            $table->unsignedBigInteger('email_batch_id')->nullable()->change();
            // One e-mail can now hold many rows (e.g. several POs with their lines).
            $table->longText('body')->change();
            $table->foreignId('scheduled_notification_run_id')->nullable()->after('email_batch_id')
                ->constrained()->cascadeOnDelete();
        });

        // Records already e-mailed, for "send each record only once".
        Schema::create('scheduled_notification_sent_keys', function (Blueprint $table) {
            $table->id();
            // The default foreign key name would be 66 characters, over MySQL's 64.
            $table->foreignId('scheduled_notification_id');
            $table->foreign('scheduled_notification_id', 'sn_sent_keys_notification_foreign')
                ->references('id')->on('scheduled_notifications')->cascadeOnDelete();
            $table->char('key_hash', 64);
            // Null once the e-mail is pruned: the record then counts as sent.
            $table->foreignId('email_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['scheduled_notification_id', 'key_hash'], 'sn_sent_keys_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_notification_sent_keys');

        Schema::table('emails', function (Blueprint $table) {
            $table->dropConstrainedForeignId('scheduled_notification_run_id');
        });

        Schema::dropIfExists('scheduled_notification_runs');
    }
};
