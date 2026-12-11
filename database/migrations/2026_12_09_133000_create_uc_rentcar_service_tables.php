<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('uc_rentcar_service_imports', function (Blueprint $table) {
            $table->id();
            $table->string('filename');
            $table->string('file_hash', 64)->index();
            $table->string('status', 20)->default('active')->index(); // active, archived
            $table->unsignedInteger('total_rows')->default(0);
            $table->decimal('total_amount', 18, 2)->default(0);
            $table->text('year_counts_json')->nullable();
            $table->longText('warnings_json')->nullable();
            $table->unsignedBigInteger('imported_by_id')->nullable();
            $table->string('imported_by_name')->nullable();
            $table->timestamp('imported_at')->nullable();
            $table->timestamps();
        });

        Schema::create('uc_rentcar_services', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('import_id');
            $table->unsignedInteger('source_row');

            $table->string('nomor_job', 64)->nullable();
            $table->date('tanggal_job')->nullable();
            $table->unsignedSmallInteger('service_year')->nullable();

            $table->string('nomor_chassis', 64)->nullable();
            $table->string('chassis_norm', 64)->nullable();
            $table->string('nopol_raw', 64)->nullable();
            $table->string('nopol_norm', 32)->nullable();
            $table->unsignedSmallInteger('tahun_unit')->nullable();
            $table->string('model', 255)->nullable();

            $table->string('nomor_invoice', 64)->nullable();
            $table->string('sup_invoice', 128)->nullable();
            $table->date('tanggal_invoice')->nullable();
            $table->string('kode_sup', 64)->nullable();
            $table->string('nama_supplier', 255)->nullable();
            $table->string('customer', 255)->nullable();
            $table->string('kode_servis', 64)->nullable();
            $table->bigInteger('posisi_km')->nullable();

            $table->decimal('harga_part', 18, 2)->default(0);
            $table->decimal('harga_oli', 18, 2)->default(0);
            $table->decimal('harga_lbr', 18, 2)->default(0);
            $table->decimal('harga_oth', 18, 2)->default(0);
            $table->decimal('harga_total', 18, 2)->default(0);
            $table->decimal('harga_pajak', 18, 2)->default(0);
            $table->text('keterangan')->nullable();

            $table->timestamps();

            $table->index(['import_id', 'chassis_norm'], 'uc_rc_svc_import_chassis_idx');
            $table->index(['import_id', 'nopol_norm'], 'uc_rc_svc_import_nopol_idx');
            $table->index(['import_id', 'service_year'], 'uc_rc_svc_import_year_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('uc_rentcar_services');
        Schema::dropIfExists('uc_rentcar_service_imports');
    }
};
