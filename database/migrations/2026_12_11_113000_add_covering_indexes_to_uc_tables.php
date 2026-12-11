<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('uc_rentcar_services', function (Blueprint $table) {
            $table->index(['import_id', 'chassis_norm', 'harga_total'], 'uc_rc_svc_import_chassis_amt_idx');
            $table->index(['import_id', 'nopol_norm', 'harga_total'], 'uc_rc_svc_import_nopol_amt_idx');
        });

        Schema::table('uc_pure_odoo_invoices', function (Blueprint $table) {
            $table->index(
                ['odoo_lot_id', 'payment_date', 'price_subtotal', 'rental_qty', 'invoice_date', 'start_rental_period', 'end_rental_period'],
                'uc_pure_odoo_inv_lot_pay_cov_idx'
            );
            $table->index(['payment_date', 'id'], 'uc_pure_odoo_inv_paydate_id_idx');
        });

        Schema::table('uc_pure_odoo_repairs', function (Blueprint $table) {
            $table->index(
                ['odoo_lot_id', 'effective_date', 'amount_untaxed', 'amount_tax'],
                'uc_pure_odoo_rep_lot_eff_cov_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('uc_pure_odoo_repairs', function (Blueprint $table) {
            $table->dropIndex('uc_pure_odoo_rep_lot_eff_cov_idx');
        });

        Schema::table('uc_pure_odoo_invoices', function (Blueprint $table) {
            $table->dropIndex('uc_pure_odoo_inv_lot_pay_cov_idx');
            $table->dropIndex('uc_pure_odoo_inv_paydate_id_idx');
        });

        Schema::table('uc_rentcar_services', function (Blueprint $table) {
            $table->dropIndex('uc_rc_svc_import_chassis_amt_idx');
            $table->dropIndex('uc_rc_svc_import_nopol_amt_idx');
        });
    }
};
