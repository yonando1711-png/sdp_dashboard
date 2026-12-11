<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'can_view_uncovered_cost')) {
                $table->boolean('can_view_uncovered_cost')
                    ->default(false)
                    ->after('can_view_uninvoiced_accounting');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'can_view_uncovered_cost')) {
                $table->dropColumn('can_view_uncovered_cost');
            }
        });
    }
};

