<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_profiles', function (Blueprint $table) {
            $table->string('file_path')->nullable();
            $table->uuid('source_profile_id')->nullable();
            $table->uuid('job_application_id')->nullable()->index();
        });

        // Job board links with tracking codes run past 255 characters, which made saving fail.
        Schema::table('job_applications', function (Blueprint $table) {
            $table->text('job_url')->nullable()->change();
            $table->text('company_url')->nullable()->change();
        });

        // A drawn signature is a base64 image and can be larger than TEXT holds.
        Schema::table('user_signatures', function (Blueprint $table) {
            $table->longText('signature_data')->change();
        });
    }

    public function down(): void
    {
        Schema::table('user_profiles', function (Blueprint $table) {
            $table->dropIndex(['job_application_id']);
            $table->dropColumn(['file_path', 'source_profile_id', 'job_application_id']);
        });
    }
};
