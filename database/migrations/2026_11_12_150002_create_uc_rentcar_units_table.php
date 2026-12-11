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
        Schema::create('uc_rentcar_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('import_id');
            $table->string('sheet_name', 50);
            $table->unsignedInteger('source_row');
            $table->unsignedInteger('source_no')->nullable();

            $table->string('keygroup')->nullable();
            $table->string('chassis')->nullable();
            $table->string('chassis_norm')->nullable();
            $table->string('nopol_raw')->nullable();
            $table->string('nopol_norm')->nullable();
            $table->string('type_code')->nullable();
            $table->string('vehicle_type')->nullable();
            $table->unsignedSmallInteger('vehicle_year')->nullable();

            $table->string('customer')->nullable();
            $table->date('start_sewa')->nullable();
            $table->date('end_sewa')->nullable();
            $table->decimal('periode_sewa', 12, 4)->nullable();
            $table->decimal('harga_sewa', 18, 2)->default(0);
            $table->decimal('harga_sewa_dpp', 18, 8)->nullable();

            $table->decimal('service_cost', 18, 2)->default(0);
            $table->decimal('stnk_cost', 18, 2)->default(0);
            $table->decimal('kir_cost', 18, 2)->default(0);
            $table->decimal('insurance_cost', 18, 2)->default(0);
            $table->decimal('total_cost', 18, 2)->default(0);

            $table->date('cut_off_date')->nullable();
            $table->decimal('umur_mobil', 12, 4)->nullable();
            $table->decimal('pct_cost_dpp_year', 18, 8)->nullable();

            $table->string('paid_raw')->nullable();
            $table->date('paid_date')->nullable();
            $table->decimal('n_income_paid', 12, 4)->nullable();
            $table->decimal('income_rentcar', 18, 2)->default(0);
            $table->decimal('income_odoo_raw', 18, 2)->nullable();

            $table->decimal('purchase_value', 18, 2)->default(0);
            $table->decimal('purchase_plus_interest', 18, 2)->default(0);
            $table->date('purchase_date')->nullable();
            $table->decimal('book_value', 18, 2)->default(0);
            $table->date('stnk_date')->nullable();
            $table->date('asr_date')->nullable();

            $table->string('color')->nullable();
            $table->bigInteger('km')->nullable();
            $table->string('location')->nullable();

            $table->text('anomalies_json')->nullable();
            $table->longText('raw_row_json')->nullable();
            $table->timestamps();

            $table->unique(['import_id', 'sheet_name', 'source_row'], 'uc_rc_units_batch_sheet_row_unique');
            $table->index(['import_id', 'nopol_norm'], 'uc_rc_units_import_nopol_idx');
            $table->index(['import_id', 'chassis_norm'], 'uc_rc_units_import_chassis_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('uc_rentcar_units');
    }
};

