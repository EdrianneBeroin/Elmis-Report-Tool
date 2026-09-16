<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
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

    public function down(): void
    {
        Schema::dropIfExists('report_templates');
    }
};
