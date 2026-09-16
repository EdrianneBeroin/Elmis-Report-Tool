<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The ERP pre-fills a report's warehouse filter from admin.User.WarehouseId, which is why
 * a run with the template dropdown on --None-- still comes back scoped to one warehouse
 * rather than the whole country. We store the same default so our reports behave the same.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('warehouse_id')->nullable()->after('erp_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('warehouse_id');
        });
    }
};
