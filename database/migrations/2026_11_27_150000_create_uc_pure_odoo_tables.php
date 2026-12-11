<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('uc_pure_odoo_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('odoo_lot_id')->unique();
            $table->string('lot_name', 64);
            $table->string('nopol_norm', 32)->nullable()->index();
            $table->string('chassis', 64)->nullable();
            $table->string('chassis_norm', 64)->nullable()->index();
            $table->string('keygroup', 64)->nullable()->index();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->string('product_name', 255)->nullable();
            $table->unsignedSmallInteger('vehicle_year')->nullable()->index();
            $table->string('color', 64)->nullable();
            $table->string('vehicle_status', 64)->nullable();
            $table->string('location_branch', 128)->nullable();
            $table->string('location_usage', 128)->nullable();
            $table->decimal('product_qty', 10, 2)->default(0);
            $table->integer('km')->nullable();
            $table->date('stnk_date')->nullable();
            $table->date('asr_date')->nullable();
            $table->string('insurance_number', 128)->nullable();
            $table->date('lot_purchase_date')->nullable();
            $table->date('purchase_date')->nullable()->index();
            $table->decimal('purchase_value', 18, 2)->default(0);
            $table->decimal('book_value', 18, 2)->default(0);
            $table->string('asset_state', 32)->nullable();
            $table->unsignedSmallInteger('asset_count')->default(0);
            $table->boolean('is_car')->default(true);
            $table->boolean('is_vendor_rent')->default(false)->index();
            $table->boolean('is_temp_lot')->default(false)->index();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('uc_pure_odoo_contracts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('odoo_order_id');
            $table->string('odoo_order_name', 64)->nullable()->index();
            $table->unsignedBigInteger('odoo_lot_id')->index();
            $table->string('nopol_norm', 32)->nullable()->index();
            $table->unsignedSmallInteger('vehicle_year')->nullable()->index();
            $table->string('client_order_ref', 128)->nullable();
            $table->string('customer_code', 64)->nullable();
            $table->string('customer_name', 255)->nullable();
            $table->string('order_state', 32)->nullable();
            $table->string('rental_status', 32)->nullable();
            $table->date('start_date')->nullable()->index();
            $table->date('end_date')->nullable()->index();
            $table->date('rental_start_date')->nullable();
            $table->date('rental_return_date')->nullable();
            $table->decimal('duration_months', 10, 2)->nullable();
            $table->decimal('monthly_price', 18, 2)->default(0);
            $table->decimal('price_unit', 18, 2)->default(0);
            $table->boolean('is_switch_unit')->default(false);
            $table->boolean('is_vendor_rent')->default(false);
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['odoo_order_id', 'odoo_lot_id'], 'uc_pure_odoo_contracts_order_lot_uq');
        });

        Schema::create('uc_pure_odoo_invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('odoo_move_line_id');
            $table->unsignedBigInteger('odoo_move_id')->nullable()->index();
            $table->unsignedBigInteger('odoo_lot_id')->index();
            $table->string('nopol_norm', 32)->nullable()->index();
            $table->unsignedSmallInteger('vehicle_year')->nullable()->index();
            $table->string('invoice_name', 64)->nullable()->index();
            $table->date('invoice_date')->nullable()->index();
            $table->date('gl_date')->nullable();
            $table->date('payment_date')->nullable();
            $table->string('payment_state', 32)->nullable();
            $table->string('customer_code', 64)->nullable();
            $table->string('customer_name', 255)->nullable();
            $table->date('start_rental_period')->nullable()->index();
            $table->date('end_rental_period')->nullable()->index();
            $table->decimal('rental_qty', 10, 4)->default(1);
            $table->decimal('duration_price', 18, 2)->default(0);
            $table->decimal('price_unit', 18, 2)->default(0);
            $table->decimal('price_subtotal', 18, 2)->default(0);
            $table->unsignedSmallInteger('serial_count')->default(1);
            $table->string('product_name', 255)->nullable();
            $table->text('line_label')->nullable();
            $table->string('odoo_order_name', 64)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['odoo_move_line_id', 'odoo_lot_id'], 'uc_pure_odoo_invoices_aml_lot_uq');
        });

        Schema::create('uc_pure_odoo_repairs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('odoo_repair_id')->unique();
            $table->string('jo_name', 64)->nullable()->index();
            $table->unsignedBigInteger('odoo_lot_id')->index();
            $table->string('nopol_norm', 32)->nullable()->index();
            $table->unsignedSmallInteger('vehicle_year')->nullable()->index();
            $table->string('repair_type', 20)->default('external'); // external, internal
            $table->string('service_type', 64)->nullable();
            $table->string('state', 32)->nullable();
            $table->date('jo_date')->nullable()->index();
            $table->date('bill_date')->nullable()->index();
            $table->date('effective_date')->nullable()->index();
            $table->string('vendor_name', 255)->nullable();
            $table->string('vendor_bill_names', 255)->nullable();
            $table->unsignedSmallInteger('bill_count')->default(0);
            $table->decimal('amount_untaxed', 18, 2)->default(0);
            $table->decimal('amount_tax', 18, 2)->default(0);
            $table->decimal('amount_total', 18, 2)->default(0);
            $table->integer('km_pickup')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('uc_pure_odoo_other_costs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('odoo_move_line_id')->unique();
            $table->unsignedBigInteger('odoo_move_id')->nullable()->index();
            $table->string('move_name', 64)->nullable();
            $table->date('move_date')->nullable()->index();
            $table->string('cost_category', 20)->index(); // stnk, kir, insurance
            $table->string('account_code', 20)->nullable();
            $table->string('account_name', 128)->nullable();
            $table->unsignedBigInteger('odoo_lot_id')->nullable()->index();
            $table->string('nopol_norm', 32)->nullable()->index();
            $table->unsignedSmallInteger('vehicle_year')->nullable()->index();
            $table->string('partner_name', 255)->nullable();
            $table->text('line_name')->nullable();
            $table->decimal('debit', 18, 2)->default(0);
            $table->decimal('credit', 18, 2)->default(0);
            $table->decimal('amount', 18, 2)->default(0);
            $table->string('match_method', 32)->nullable();
            $table->boolean('is_matched')->default(false)->index();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('uc_pure_odoo_other_costs');
        Schema::dropIfExists('uc_pure_odoo_repairs');
        Schema::dropIfExists('uc_pure_odoo_invoices');
        Schema::dropIfExists('uc_pure_odoo_contracts');
        Schema::dropIfExists('uc_pure_odoo_units');
    }
};
