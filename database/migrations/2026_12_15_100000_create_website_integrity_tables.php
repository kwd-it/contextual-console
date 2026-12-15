<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Website integrity monitoring: per-source monitor configuration, inspection runs, page captures
 * (evidence), durable findings, their observation history and per-check baselines. Additive only; existing tables are
 * not changed, so sources without a monitor behave exactly as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('website_monitors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('monitored_source_id')->unique()->constrained('monitored_sources')->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->string('mode')->default('observe');
            $table->json('config');
            $table->string('config_hash', 64);
            $table->timestamps();
        });

        Schema::create('website_inspection_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('monitored_source_id')->constrained('monitored_sources')->cascadeOnDelete();
            $table->string('trigger')->default('manual');
            $table->string('scope')->default('full');
            $table->string('mode');
            $table->string('status');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('pages_planned')->default(0);
            $table->unsignedInteger('pages_inspected')->default(0);
            $table->unsignedInteger('pages_failed')->default(0);
            $table->unsignedInteger('checks_passed')->default(0);
            $table->unsignedInteger('checks_failed')->default(0);
            $table->unsignedInteger('checks_inconclusive')->default(0);
            $table->foreignId('plot_snapshot_id')->nullable()->constrained('dataset_snapshots')->nullOnDelete();
            $table->string('feed_status')->nullable();
            $table->json('summary')->nullable();
            $table->text('error_message')->nullable();
            $table->string('config_hash', 64)->nullable();
            $table->timestamps();

            $table->index(['monitored_source_id', 'started_at']);
            $table->index(['monitored_source_id', 'scope']);
            $table->index('status');
        });

        Schema::create('website_page_captures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('website_inspection_run_id')->constrained('website_inspection_runs')->cascadeOnDelete();
            $table->foreignId('monitored_source_id')->constrained('monitored_sources')->cascadeOnDelete();
            $table->string('page_key');
            $table->unsignedTinyInteger('attempt')->default(1);
            $table->text('url');
            $table->text('final_url')->nullable();
            $table->string('outcome');
            $table->string('failure_type')->nullable();
            $table->text('failure_message')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->boolean('settled')->default(false);
            $table->unsignedSmallInteger('jsonld_server_count')->default(0);
            $table->unsignedSmallInteger('jsonld_rendered_count')->default(0);
            $table->unsignedSmallInteger('jsonld_injected_count')->default(0);
            $table->unsignedSmallInteger('jsonld_modified_count')->default(0);
            $table->unsignedSmallInteger('jsonld_invalid_count')->default(0);
            $table->json('evidence')->nullable();
            $table->timestamp('captured_at')->nullable();
            $table->timestamps();

            $table->index(['monitored_source_id', 'page_key', 'captured_at']);
            $table->index('captured_at');
        });

        Schema::create('website_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('monitored_source_id')->constrained('monitored_sources')->cascadeOnDelete();
            $table->string('identity');
            $table->string('entity_type');
            $table->string('entity_key');
            $table->string('entity_label');
            $table->string('rule');
            $table->string('field')->nullable();
            $table->string('kind');
            $table->string('severity');
            $table->string('state');
            $table->string('review_status')->default('open');
            $table->text('review_note')->nullable();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->boolean('excepted')->default(false);
            $table->text('exception_reason')->nullable();
            $table->boolean('is_baseline')->default(false);
            $table->text('message');
            $table->string('expected_value')->nullable();
            $table->string('expected_origin')->nullable();
            $table->string('observed_value')->nullable();
            $table->string('observed_origin')->nullable();
            $table->text('page_url')->nullable();
            $table->json('context')->nullable();
            $table->json('verification')->nullable();
            $table->unsignedInteger('observation_count')->default(0);
            $table->unsignedInteger('failure_streak')->default(0);
            $table->unsignedInteger('pass_streak')->default(0);
            $table->unsignedInteger('recurrence_count')->default(0);
            $table->unsignedInteger('change_count')->default(0);
            $table->timestamp('first_detected_at')->nullable();
            $table->timestamp('last_detected_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('materially_changed_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('last_evaluated_at')->nullable();
            $table->timestamp('state_changed_at')->nullable();
            $table->foreignId('first_run_id')->nullable()->constrained('website_inspection_runs')->nullOnDelete();
            $table->foreignId('last_run_id')->nullable()->constrained('website_inspection_runs')->nullOnDelete();
            $table->foreignId('last_capture_id')->nullable()->constrained('website_page_captures')->nullOnDelete();
            $table->timestamps();

            $table->unique(['monitored_source_id', 'identity']);
            $table->index(['monitored_source_id', 'state']);
            $table->index(['state', 'review_status']);
            $table->index('rule');
        });

        Schema::create('website_finding_observations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('website_finding_id')->constrained('website_findings')->cascadeOnDelete();
            $table->foreignId('website_inspection_run_id')->constrained('website_inspection_runs')->cascadeOnDelete();
            $table->foreignId('website_page_capture_id')->nullable()->constrained('website_page_captures')->nullOnDelete();
            $table->string('outcome');
            $table->string('kind')->nullable();
            $table->string('severity')->nullable();
            $table->string('reason')->nullable();
            $table->string('expected_value')->nullable();
            $table->string('expected_origin')->nullable();
            $table->string('observed_value')->nullable();
            $table->string('observed_origin')->nullable();
            $table->string('transition')->nullable();
            $table->timestamp('observed_at');
            $table->timestamps();

            $table->index(['website_finding_id', 'observed_at']);
            $table->index('website_inspection_run_id');
        });

        // The first conclusive evaluation of each check (source, entity and rule), whatever the
        // inspection's scope. A finding is "present from the start" only when its check had no
        // earlier conclusive evaluation; everything later counts as new.
        Schema::create('website_check_baselines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('monitored_source_id')->constrained('monitored_sources')->cascadeOnDelete();
            $table->string('identity');
            $table->string('entity_key');
            $table->string('first_outcome');
            $table->foreignId('first_run_id')->nullable()->constrained('website_inspection_runs')->nullOnDelete();
            $table->timestamp('established_at');
            $table->timestamps();

            $table->unique(['monitored_source_id', 'identity']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_check_baselines');
        Schema::dropIfExists('website_finding_observations');
        Schema::dropIfExists('website_findings');
        Schema::dropIfExists('website_page_captures');
        Schema::dropIfExists('website_inspection_runs');
        Schema::dropIfExists('website_monitors');
    }
};
