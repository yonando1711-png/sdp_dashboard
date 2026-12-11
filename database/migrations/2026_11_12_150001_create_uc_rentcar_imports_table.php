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
        Schema::create('uc_rentcar_imports', function (Blueprint $table) {
            $table->id();
            $table->string('filename');
            $table->string('file_hash', 64);
            $table->string('status', 20)->default('active'); // active, archived
            $table->unsignedInteger('total_rows')->default(0);
            $table->text('sheet_counts_json')->nullable();
            $table->longText('warnings_json')->nullable();
            $table->unsignedBigInteger('imported_by_id')->nullable();
            $table->string('imported_by_name')->nullable();
            $table->timestamp('imported_at')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('file_hash');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('uc_rentcar_imports');
    }
};

