<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounting_backup_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->unique()->constrained('enerjisa_users')->restrictOnDelete();
            $table->boolean('enabled')->default(false);
            $table->string('frequency', 16)->default('weekly');
            $table->unsignedSmallInteger('interval_days')->default(7);
            $table->unsignedSmallInteger('weekday')->default(1);
            $table->unsignedSmallInteger('monthday')->default(1);
            $table->string('send_time', 5)->default('09:00');
            $table->timestampTz('next_send_at')->nullable()->index();
            $table->timestampsTz();
        });
        Schema::create('accounting_backup_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('schedule_id')->constrained('accounting_backup_schedules')->restrictOnDelete();
            $table->timestampTz('scheduled_at');
            $table->string('status', 20)->default('sending');
            $table->string('recipient');
            $table->timestampTz('sent_at')->nullable();
            $table->text('error')->nullable();
            $table->timestampsTz();
            $table->unique(['schedule_id', 'scheduled_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_backup_deliveries');
        Schema::dropIfExists('accounting_backup_schedules');
    }
};
