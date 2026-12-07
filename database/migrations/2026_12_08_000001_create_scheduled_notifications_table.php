<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A query on an external database, an e-mail template and a schedule.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduled_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            // The policies refuse to delete a connection or SMTP configuration that a notification uses;
            // the cascade only matters when the owner (and everything of theirs) is deleted.
            $table->foreignId('database_connection_id')->constrained()->cascadeOnDelete();
            $table->foreignId('smtp_configuration_id')->constrained()->cascadeOnDelete();

            // Data
            $table->longText('query');
            $table->json('columns')->nullable(); // column names seen in the last preview, for the form

            // E-mails
            $table->string('send_mode', 16)->default('per_row'); // per_row | per_recipient
            $table->string('group_by_column')->nullable(); // sections inside one e-mail, e.g. PO_NUMBER
            $table->string('unique_key_column')->nullable(); // send each record only once
            $table->string('email_to');
            $table->string('email_cc')->nullable();
            $table->string('email_bcc')->nullable();
            $table->text('email_subject');
            $table->longText('email_body');

            // Schedule
            $table->json('schedule');
            $table->string('cron_expression', 100);
            $table->string('timezone', 64);
            $table->boolean('is_active')->default(false);
            $table->timestamp('next_run_at')->nullable()->index();
            $table->timestamp('last_run_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->string('last_status', 32)->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_notifications');
    }
};
