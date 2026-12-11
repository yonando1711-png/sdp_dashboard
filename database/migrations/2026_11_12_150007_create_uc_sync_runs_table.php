<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('uc_sync_runs', function (Blueprint $table) {
            $table->id();
            $table->string('sync_type', 40); // full, units, income, costs
            $table->string('status', 30)->default('running'); // running, completed, failed
            $table->unsignedBigInteger('triggered_by_id')->nullable();
            $table->string('triggered_by_name')->nullable();
            $table->unsignedTinyInteger('progress_pct')->default(0);
            $table->string('current_step')->nullable();
            $table->text('counts_json')->nullable();
            $table->longText('warnings_json')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'started_at'], 'uc_sync_runs_status_started_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('uc_sync_runs');
    }
};

