<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('form_submissions', function (Blueprint $table) {
            $table->index(['tenant_id', 'status', 'submitted_at', 'id'], 'form_submissions_tenant_status_submitted_idx');
            $table->index(['tenant_id', 'submitted_by', 'status', 'created_at'], 'form_submissions_tenant_user_status_idx');
            $table->index(['tenant_id', 'form_version_id', 'status'], 'form_submissions_tenant_version_status_idx');
        });

        Schema::table('form_submission_values', function (Blueprint $table) {
            $table->unique(['form_submission_id', 'form_field_id'], 'form_submission_values_submission_field_unique');
            $table->index('form_field_id', 'form_submission_values_field_idx');
        });

        Schema::table('form_fields', function (Blueprint $table) {
            $table->index(['form_version_id', 'order', 'id'], 'form_fields_version_order_idx');
        });
    }

    public function down(): void
    {
        Schema::table('form_fields', function (Blueprint $table) {
            $table->dropIndex('form_fields_version_order_idx');
        });

        Schema::table('form_submission_values', function (Blueprint $table) {
            $table->dropUnique('form_submission_values_submission_field_unique');
            $table->dropIndex('form_submission_values_field_idx');
        });

        Schema::table('form_submissions', function (Blueprint $table) {
            $table->dropIndex('form_submissions_tenant_status_submitted_idx');
            $table->dropIndex('form_submissions_tenant_user_status_idx');
            $table->dropIndex('form_submissions_tenant_version_status_idx');
        });
    }
};
