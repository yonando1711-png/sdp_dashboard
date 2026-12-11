<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('uc_rentcar_services', function (Blueprint $table) {
            $table->index(['import_id', 'chassis_norm', 'harga_total', 'harga_pajak'], 'uc_rc_svc_imp_ch_tot_tax_idx');
            $table->index(['import_id', 'nopol_norm', 'harga_total', 'harga_pajak'], 'uc_rc_svc_imp_pl_tot_tax_idx');
        });

        Schema::table('uc_pure_odoo_repairs', function (Blueprint $table) {
            $table->index(['odoo_lot_id', 'effective_date', 'amount_total', 'amount_tax'], 'uc_pure_odoo_rep_lot_eff_tot_idx');
        });
    }

    public function down(): void
    {
        Schema::table('uc_pure_odoo_repairs', function (Blueprint $table) {
            $table->dropIndex('uc_pure_odoo_rep_lot_eff_tot_idx');
        });

        Schema::table('uc_rentcar_services', function (Blueprint $table) {
            $table->dropIndex('uc_rc_svc_imp_ch_tot_tax_idx');
            $table->dropIndex('uc_rc_svc_imp_pl_tot_tax_idx');
        });
    }
};
