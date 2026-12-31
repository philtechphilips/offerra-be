<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cv_tailorings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->onDelete('cascade');
            $table->uuid('job_application_id')->nullable()->index();
            $table->uuid('user_profile_id')->nullable();
            $table->uuid('saved_profile_id')->nullable();
            $table->string('job_title')->nullable();
            $table->string('company')->nullable();
            $table->longText('job_description');
            $table->json('result');
            $table->json('decisions')->nullable();
            $table->unsignedTinyInteger('score_before')->default(0);
            $table->unsignedTinyInteger('score_after')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cv_tailorings');
    }
};
