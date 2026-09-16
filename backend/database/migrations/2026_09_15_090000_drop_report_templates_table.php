<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saved templates are granted per user in the ERP (metadata.ReportTemplateUser), so a
 * local mirror keyed only by report and org could never express who may see what — it
 * offered every user's templates to everyone. The dropdown now reads METADATAWEB live,
 * which leaves this table unused and holding stale copies of other users' scopes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('report_templates');
    }

    public function down(): void
    {
        Schema::create('report_templates', function (Blueprint $table) {
            $table->id();

            $table->string('report_key');

            $table->unsignedBigInteger('org_id')->nullable();
            $table->string('name');
            $table->json('filters');
            $table->timestamps();

            $table->index(['report_key', 'org_id']);
        });
    }
};
