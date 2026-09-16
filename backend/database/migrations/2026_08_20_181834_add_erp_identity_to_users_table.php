<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('tenant_id')->nullable()->after('id');
            $table->unsignedBigInteger('org_id')->nullable()->after('tenant_id');
            $table->unsignedBigInteger('erp_user_id')->nullable()->after('org_id');
            $table->unique(['tenant_id', 'erp_user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'erp_user_id']);
            $table->dropColumn(['tenant_id', 'org_id', 'erp_user_id']);
        });
    }
};
