<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The original create_emails_table migration named the batch foreign key
 * "batch_id", while the application uses "email_batch_id". This renames it
 * when needed (databases that were already fixed by hand are left alone) and
 * widens error_message, which can hold long SMTP error messages.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('emails', 'batch_id') && ! Schema::hasColumn('emails', 'email_batch_id')) {
            Schema::table('emails', function (Blueprint $table) {
                $table->dropForeign(['batch_id']);
            });

            Schema::table('emails', function (Blueprint $table) {
                $table->renameColumn('batch_id', 'email_batch_id');
            });

            Schema::table('emails', function (Blueprint $table) {
                $table->foreign('email_batch_id')->references('id')->on('email_batches')->cascadeOnDelete();
            });
        }

        Schema::table('emails', function (Blueprint $table) {
            $table->text('error_message')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('emails', function (Blueprint $table) {
            $table->string('error_message')->nullable()->change();
        });
    }
};
