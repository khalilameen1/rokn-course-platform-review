<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Http\Middleware\WebsiteVisitorCount;
use App\Models\Course;
use App\Models\CourseAccessPlan;
use App\Models\Order;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\CourseAccessPlanService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

abstract class LearningPlatformTestCase extends TestCase
{
    /** @var list<string> */
    private array $tables = [
        'course_authoring_revision_entities', 'course_authoring_revisions',
        'student_section_progress', 'internal_signals', 'ai_input_attachments', 'account_file_deletions',
        'social_oauth_attempts',
        'product_feature_flags',
        'contacts', 'user_level', 'levels', 'user_project_evaluations',
        'project_submission_review_decisions', 'project_submissions',
        'course_grant_claims', 'course_code_usages', 'course_codes',
        'projects', 'wallet_transactions', 'ai_usage_events', 'ai_entitlement_usages',
        'course_enrollments', 'orders', 'course_access_plans',
        'classification_course', 'classifications', 'course_teacher', 'photos',
        'course_ratings', 'grades',
        'course_chat_turns', 'lesson_media_states', 'lessons', 'course_sections', 'course_modules', 'courses', 'paths', 'settings', 'users',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();
        DB::table('product_feature_flags')->insert([
            'key' => 'ai_chat',
            'enabled' => true,
            'rollout_percentage' => 100,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Cache::flush();
        $this->withoutMiddleware(WebsiteVisitorCount::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->tables as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    protected function user(array $overrides = []): User
    {
        $id = DB::table('users')->insertGetId(array_merge([
            'name' => 'Test User',
            'email' => uniqid('student-', true).'@example.com',
            'phone' => null,
            'role' => 'client',
            'active' => true,
            'wallet_coins' => 0,
            'wallet_purchased_coins' => 0,
            'wallet_reward_coins' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));

        $user = User::query()->findOrFail($id);
        $total = (int) $user->wallet_coins;
        $paid = (int) $user->wallet_purchased_coins;
        $reward = (int) $user->wallet_reward_coins;
        if ($total > 0) {
            DB::table('wallet_transactions')->insert([
                'public_id' => (string) Str::uuid(),
                'user_id' => $user->id,
                'direction' => WalletTransaction::DIRECTION_CREDIT,
                'category' => 'test_opening_balance',
                'bucket' => WalletTransaction::BUCKET_MIXED,
                'amount' => $total,
                'paid_amount' => $paid,
                'reward_amount' => $reward,
                'balance_after' => $total,
                'paid_balance_after' => $paid,
                'reward_balance_after' => $reward,
                'source_type' => null,
                'source_id' => null,
                'idempotency_key' => "test-opening:{$user->id}",
                'metadata' => json_encode(['fixture' => true], JSON_THROW_ON_ERROR),
                'occurred_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $user;
    }

    protected function course(array $overrides = []): Course
    {
        $teacher = $this->user([
            'email' => uniqid('teacher-', true).'@example.com',
            'role' => 'teacher',
        ]);
        $id = DB::table('courses')->insertGetId(array_merge([
            'name_ar' => 'كورس تجريبي',
            'name_en' => 'Test course',
            'description_ar' => 'وصف',
            'description_en' => 'Description',
            'price' => 4000,
            'teacher_id' => $teacher->id,
            'is_main_course' => false,
            'is_coming_soon' => false,
            'is_catalog_visible' => true,
            'image' => 'courses/test-cover.jpg',
            'ai_model_type' => null,
            'chat_ai_prompt' => 'اشرح مباشرة',
            'tokens_number' => 200,
            'temperature' => 0.3,
            'level_id' => null,
            'awards_badge' => false,
            'badge_track' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));

        DB::table('course_sections')->insert([
            'course_id' => $id,
            'section_type' => 'project',
            'title_ar' => 'محتوى الكورس',
            'order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('photos')->insert([
            'photoable_type' => Course::class,
            'photoable_id' => $id,
            'path' => 'courses/test-cover.jpg',
            'type' => 'featured',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('course_teacher')->insert([
            'course_id' => $id,
            'teacher_id' => $teacher->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $classificationId = DB::table('classifications')->insertGetId([
            'name_ar' => 'التعلّم',
            'name_en' => 'Learning',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('classification_course')->insert([
            'classification_id' => $classificationId,
            'course_id' => $id,
        ]);
        DB::table('course_access_plans')->insert([
            'course_id' => $id,
            'code' => CourseAccessPlan::GUIDED,
            'name_ar' => 'التعلّم بإرشاد',
            'name_en' => 'Guided learning',
            'price_coins' => 4000,
            'minimum_paid_coins' => 1,
            'chat_enabled' => true,
            'chat_message_limit' => 25,
            'chat_token_budget' => 12000,
            'ai_budget_usd' => '0.450000',
            'request_reserve_usd' => '0.015000',
            'project_feedback_token_budget' => 0,
            'project_feedback_budget_usd' => '0.000000',
            'project_feedback_reserve_usd' => '0.000000',
            'project_followup_message_limit' => 0,
            'project_followup_token_budget' => 0,
            'project_followup_budget_usd' => '0.000000',
            'project_followup_reserve_usd' => '0.000000',
            'max_output_tokens' => 320,
            'project_feedback_level' => CourseAccessPlan::FEEDBACK_PASS_ONLY,
            'project_output_enabled' => false,
            'certificate_enabled' => true,
            'is_active' => true,
            'sort_order' => 20,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Course::query()->findOrFail($id);
    }

    /** @return array{id:int,snapshot:array<string,mixed>} */
    protected function paidPlanTerms(Course $course): array
    {
        $plan = CourseAccessPlan::query()
            ->where('course_id', $course->id)
            ->where('code', CourseAccessPlan::GUIDED)
            ->firstOrFail();

        return [
            'id' => (int) $plan->id,
            'snapshot' => app(CourseAccessPlanService::class)->snapshot($plan),
        ];
    }

    protected function order(User $user, Course $course, string $method, int $amount, int $coins): Order
    {
        $id = DB::table('orders')->insertGetId([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'payment_method' => $method,
            'amount' => $amount,
            'final_amount' => $amount,
            'total_coins' => $coins,
            'paid_coins' => $coins,
            'reward_coins' => 0,
            'status' => Order::STATUS_APPROVED,
            'financial_status' => Order::FINANCIAL_SETTLED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Order::query()->findOrFail($id);
    }

    private function createSchema(): void
    {
        Schema::create('product_feature_flags', function (Blueprint $table): void {
            $table->id();
            $table->string('key')->unique();
            $table->boolean('enabled')->default(false);
            $table->unsignedTinyInteger('rollout_percentage')->default(100);
            $table->string('owner')->nullable();
            $table->text('reason')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
        Schema::create('social_oauth_attempts', function (Blueprint $table): void {
            $table->id();
            $table->char('state_hash', 64)->unique();
            $table->char('completion_hash', 64)->nullable()->unique();
            $table->string('provider', 24);
            $table->string('return_to');
            $table->string('code_challenge', 128)->nullable();
            $table->text('encrypted_token')->nullable();
            $table->text('encrypted_session_response')->nullable();
            $table->timestamp('state_expires_at');
            $table->timestamp('state_consumed_at')->nullable();
            $table->timestamp('completion_expires_at')->nullable();
            $table->timestamp('completion_processing_at')->nullable();
            $table->uuid('completion_claim_id')->nullable();
            $table->timestamp('completion_consumed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->string('name_ar')->nullable();
            $table->string('name_en')->nullable();
            $table->string('email')->nullable()->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('phone')->nullable()->unique();
            $table->string('password')->nullable();
            $table->string('role')->default('client');
            $table->boolean('active')->default(true);
            $table->unsignedInteger('wallet_coins')->default(0);
            $table->unsignedInteger('wallet_purchased_coins')->default(0);
            $table->unsignedInteger('wallet_reward_coins')->default(0);
            $table->string('api_token')->nullable();
            $table->string('ai_consent_version', 64)->nullable();
            $table->timestamp('ai_consent_accepted_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('settings', function (Blueprint $table): void {
            $table->id();
            $table->boolean('enforce_course_section_order')->default(true);
            $table->json('ai_plan_policy')->nullable();
            $table->timestamps();
        });
        Schema::create('course_chat_turns', function (Blueprint $table): void {
            $table->boolean('trainer_requested')->default(false);
            $table->id();
            $table->uuid('public_id')->unique();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('enrollment_id')->nullable();
            $table->unsignedBigInteger('lesson_id')->nullable();
            $table->unsignedBigInteger('usage_event_id')->nullable();
            $table->uuid('client_request_id');
            $table->char('request_fingerprint', 64);
            $table->char('prompt_version', 40);
            $table->string('language', 12)->default('ar');
            $table->string('status', 16)->default('queued');
            $table->string('error_code', 64)->nullable();
            $table->unsignedTinyInteger('attachment_count')->default(0);
            $table->text('question');
            $table->text('answer')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->unique(['user_id', 'client_request_id']);
        });
        Schema::create('paths', function (Blueprint $table): void {
            $table->id();
            $table->string('title_ar')->nullable();
            $table->string('title_en')->nullable();
            $table->timestamps();
        });
        Schema::create('grades', function (Blueprint $table): void {
            $table->id();
            $table->string('name_ar')->nullable();
            $table->string('name_en')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('courses', function (Blueprint $table): void {
            $table->id();
            $table->string('name_ar')->nullable();
            $table->string('name_en')->nullable();
            $table->text('description_ar')->nullable();
            $table->text('description_en')->nullable();
            $table->string('image')->nullable();
            $table->unsignedBigInteger('teacher_id')->nullable();
            $table->decimal('price', 10, 2)->nullable();
            $table->decimal('price_before_discount', 10, 2)->nullable();
            $table->unsignedBigInteger('path_id')->nullable();
            $table->unsignedBigInteger('grade_id')->nullable();
            $table->string('type')->default('course');
            $table->string('course_type')->default('online');
            $table->boolean('is_main_course')->default(false);
            $table->unsignedInteger('home_sort_order')->default(0);
            $table->boolean('is_coming_soon')->default(false);
            $table->boolean('is_catalog_visible')->default(false);
            $table->string('ai_model_type')->nullable();
            $table->text('chat_ai_prompt')->nullable();
            $table->float('temperature')->nullable();
            $table->integer('tokens_number')->nullable();
            $table->boolean('ai_chat_enabled')->default(true);
            $table->unsignedBigInteger('level_id')->nullable();
            $table->boolean('awards_badge')->default(false);
            $table->string('badge_track')->nullable();
            $table->unsignedInteger('students_count')->default(0);
            $table->unsignedInteger('video_count')->default(0);
            $table->unsignedInteger('hours_count')->default(0);
            $table->unsignedInteger('home_work_count')->default(0);
            $table->unsignedInteger('files_count')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('course_authoring_revisions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('canonical_course_id');
            $table->unsignedBigInteger('revision_course_id')->unique();
            $table->unsignedBigInteger('base_authoring_version');
            $table->unsignedBigInteger('published_authoring_version')->nullable();
            $table->string('status', 16)->default('draft');
            $table->string('active_slot', 80)->nullable()->unique();
            $table->uuid('clone_key')->unique();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('retain_until')->nullable();
            $table->timestamps();
        });
        Schema::create('course_authoring_revision_entities', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('course_authoring_revision_id');
            $table->string('entity_type', 120);
            $table->unsignedBigInteger('source_entity_id');
            $table->unsignedBigInteger('revision_entity_id');
            $table->boolean('survives_publish')->default(false);
            $table->boolean('carries_learner_state')->default(false);
            $table->unsignedBigInteger('learner_root_entity_id')->nullable();
            $table->unique(
                ['course_authoring_revision_id', 'entity_type', 'source_entity_id'],
                'course_revision_source_entity_unique'
            );
            $table->unique(
                ['course_authoring_revision_id', 'entity_type', 'revision_entity_id'],
                'course_revision_working_entity_unique'
            );
        });
        Schema::create('course_modules', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('course_id');
            $table->string('title')->nullable();
            $table->text('description')->nullable();
            $table->string('title_ar')->nullable();
            $table->string('title_en')->nullable();
            $table->text('description_ar')->nullable();
            $table->text('description_en')->nullable();
            $table->unsignedInteger('order')->default(0);
            $table->timestamps();
        });
        Schema::create('course_sections', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('module_id')->nullable();
            $table->string('sectionable_type')->nullable();
            $table->unsignedBigInteger('sectionable_id')->nullable();
            $table->string('section_type')->nullable();
            $table->string('title')->nullable();
            $table->string('title_ar')->nullable();
            $table->string('title_en')->nullable();
            $table->unsignedInteger('order')->default(1);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('student_section_progress', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('course_section_id');
            $table->boolean('is_completed')->default(false);
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'course_section_id']);
        });
        Schema::create('course_ratings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('course_id');
            $table->unsignedTinyInteger('rating')->default(5);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('course_codes', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name')->nullable();
            $table->string('type')->default('course');
            $table->unsignedBigInteger('course_id')->nullable();
            $table->json('lesson_ids')->nullable();
            $table->unsignedBigInteger('lesson_id')->nullable();
            $table->timestamp('start_date')->nullable();
            $table->timestamp('expiry_date')->nullable();
            $table->unsignedInteger('max_uses')->default(1);
            $table->unsignedInteger('used_count')->default(0);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_grant')->default(false);
            $table->text('description')->nullable();
            $table->json('allowed_email_domains')->nullable();
            $table->timestamps();
        });
        Schema::create('course_code_usages', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('course_code_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamp('used_at');
            $table->string('ip_address')->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();
            $table->unique(['course_code_id', 'user_id']);
        });
        Schema::create('course_grant_claims', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->char('normalized_email_hash', 64)->unique();
            $table->string('email_hint')->nullable();
            $table->unsignedBigInteger('course_code_id');
            $table->unsignedBigInteger('course_code_usage_id')->nullable();
            $table->unsignedBigInteger('course_id');
            $table->string('status')->default('active');
            $table->timestamp('claimed_at');
            $table->timestamp('reassigned_at')->nullable();
            $table->unsignedBigInteger('reassigned_by')->nullable();
            $table->text('support_note')->nullable();
            $table->timestamps();
        });
        Schema::create('lessons', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('list_id')->nullable();
            $table->string('title')->nullable();
            $table->unsignedInteger('duration_minutes')->nullable();
            $table->text('description')->nullable();
            $table->string('bunny_video_id')->nullable();
            $table->boolean('is_opened')->default(false);
            $table->timestamps();
        });
        Schema::create('lesson_media_states', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('lesson_id')->unique();
            $table->string('provider', 32)->default('bunny');
            $table->string('provider_media_id')->nullable();
            $table->string('status', 24)->default('unknown');
            $table->string('protocol', 16)->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->json('available_qualities')->nullable();
            $table->json('manifest')->nullable();
            $table->timestamp('last_probe_at')->nullable();
            $table->timestamp('last_reconciled_at')->nullable();
            $table->string('integrity_status', 24)->default('unknown');
            $table->string('last_error_code', 64)->nullable();
            $table->text('last_error_message')->nullable();
            $table->unsignedSmallInteger('retry_count')->default(0);
            $table->timestamps();
        });
        Schema::create('photos', function (Blueprint $table): void {
            $table->id();
            $table->string('photoable_type');
            $table->unsignedBigInteger('photoable_id');
            $table->string('url')->nullable();
            $table->string('path')->nullable();
            $table->string('type')->default('gallery');
            $table->timestamps();
        });
        Schema::create('course_teacher', function (Blueprint $table): void {
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('teacher_id');
            $table->timestamps();
        });
        Schema::create('classifications', function (Blueprint $table): void {
            $table->id();
            $table->string('name_ar');
            $table->string('name_en')->nullable();
            $table->timestamps();
        });
        Schema::create('classification_course', function (Blueprint $table): void {
            $table->unsignedBigInteger('classification_id');
            $table->unsignedBigInteger('course_id');
        });
        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('course_id')->nullable();
            $table->unsignedBigInteger('access_plan_id')->nullable();
            $table->json('access_plan_snapshot')->nullable();
            $table->unsignedBigInteger('parent_order_id')->nullable();
            $table->unsignedBigInteger('course_code_id')->nullable();
            $table->unsignedBigInteger('package_id')->nullable();
            $table->unsignedInteger('package_coins')->nullable();
            $table->string('payment_method');
            $table->string('order_ref')->nullable();
            $table->string('checkout_request_key')->nullable();
            $table->decimal('amount', 10, 2)->default(0);
            $table->decimal('discount_amount', 10, 2)->default(0);
            $table->decimal('final_amount', 10, 2)->default(0);
            $table->unsignedInteger('total_coins')->nullable();
            $table->unsignedInteger('paid_coins')->nullable();
            $table->unsignedInteger('reward_coins')->nullable();
            $table->string('status');
            $table->string('financial_status')->default(Order::FINANCIAL_SETTLED);
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('course_enrollments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('access_plan_id')->nullable();
            $table->json('access_plan_snapshot')->nullable();
            $table->unsignedBigInteger('access_plan_order_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('enrolled_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('access_granted_at')->nullable();
            $table->timestamps();
        });
        Schema::create('course_access_plans', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('course_id');
            $table->string('code', 32);
            $table->string('name_ar', 120);
            $table->string('name_en', 120)->nullable();
            $table->unsignedInteger('price_coins');
            $table->unsignedInteger('minimum_paid_coins')->default(0);
            $table->boolean('chat_enabled')->default(false);
            $table->unsignedInteger('chat_message_limit')->default(0);
            $table->unsignedBigInteger('chat_token_budget')->default(0);
            $table->boolean('chat_attachments_enabled')->default(false);
            $table->unsignedTinyInteger('chat_attachment_max_files')->default(0);
            $table->decimal('ai_budget_usd', 12, 6)->default(0);
            $table->decimal('request_reserve_usd', 12, 6)->default(0);
            $table->unsignedBigInteger('project_feedback_token_budget')->default(0);
            $table->decimal('project_feedback_budget_usd', 12, 6)->default(0);
            $table->decimal('project_feedback_reserve_usd', 12, 6)->default(0);
            $table->unsignedInteger('project_followup_message_limit')->default(0);
            $table->unsignedBigInteger('project_followup_token_budget')->default(0);
            $table->decimal('project_followup_budget_usd', 12, 6)->default(0);
            $table->decimal('project_followup_reserve_usd', 12, 6)->default(0);
            $table->boolean('project_followup_attachments_enabled')->default(false);
            $table->unsignedTinyInteger('project_followup_attachment_max_files')->default(0);
            $table->unsignedInteger('max_output_tokens')->default(320);
            $table->string('model_override')->nullable();
            $table->string('project_feedback_level', 24)->default('pass_only');
            $table->boolean('project_output_enabled')->default(false);
            $table->boolean('certificate_enabled')->default(true);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(10);
            $table->timestamps();
            $table->unique(['course_id', 'code']);
        });
        Schema::create('ai_entitlement_usages', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('enrollment_id');
            $table->unsignedBigInteger('access_plan_id')->nullable();
            $table->string('feature', 40);
            $table->unsignedInteger('used_requests')->default(0);
            $table->unsignedInteger('reserved_requests')->default(0);
            $table->unsignedBigInteger('used_tokens')->default(0);
            $table->unsignedBigInteger('reserved_tokens')->default(0);
            $table->decimal('used_cost_usd', 12, 6)->default(0);
            $table->decimal('reserved_cost_usd', 12, 6)->default(0);
            $table->timestamps();
            $table->unique(['enrollment_id', 'feature']);
        });
        Schema::create('ai_usage_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('request_id')->unique();
            $table->unsignedBigInteger('enrollment_id');
            $table->unsignedBigInteger('access_plan_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('course_id');
            $table->string('feature', 40);
            $table->string('model')->nullable();
            $table->string('status', 20)->default('reserved');
            $table->timestamp('reservation_expires_at')->nullable();
            $table->unsignedInteger('reserved_tokens')->default(0);
            $table->decimal('reserved_cost_usd', 12, 6)->default(0);
            $table->unsignedInteger('prompt_tokens')->default(0);
            $table->unsignedInteger('completion_tokens')->default(0);
            $table->unsignedInteger('total_tokens')->default(0);
            $table->decimal('cost_usd', 12, 6)->default(0);
            $table->string('provider_request_id')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('wallet_transactions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->unsignedBigInteger('user_id');
            $table->string('direction');
            $table->string('category');
            $table->string('bucket');
            $table->unsignedInteger('amount');
            $table->unsignedInteger('paid_amount');
            $table->unsignedInteger('reward_amount');
            $table->integer('balance_after');
            $table->unsignedInteger('paid_balance_after');
            $table->unsignedInteger('reward_balance_after');
            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('idempotency_key');
            $table->json('metadata')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();
            $table->unique(['user_id', 'idempotency_key']);
        });
        Schema::create('projects', function (Blueprint $table): void {
            $table->id();
            $table->text('requirements_text')->nullable();
            $table->text('requirements_text_ar')->nullable();
            $table->text('requirements_text_en')->nullable();
            $table->text('ai_prompt')->nullable();
            $table->string('ai_model_type')->nullable();
            $table->float('temperature')->nullable();
            $table->unsignedInteger('tokens_number')->nullable();
            $table->unsignedInteger('passing_score')->default(50);
            $table->unsignedInteger('fallback_review_delay_seconds')->default(8);
            $table->boolean('is_graduation_project')->default(false);
            $table->timestamps();
        });
        Schema::create('project_submissions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('project_id');
            $table->string('idempotency_key');
            $table->text('submission_text')->nullable();
            $table->string('submission_file')->nullable();
            $table->string('original_file_name')->nullable();
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->json('submission_metadata')->nullable();
            $table->string('effort_status');
            $table->string('review_status');
            $table->string('review_source')->nullable();
            $table->unsignedInteger('score')->nullable();
            $table->text('feedback')->nullable();
            $table->timestamp('submitted_at');
            $table->timestamp('auto_pass_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'project_id', 'idempotency_key']);
        });
        Schema::create('user_project_evaluations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('project_id');
            $table->integer('score')->default(0);
            $table->boolean('passed')->default(false);
            $table->json('evaluation_data')->nullable();
            $table->text('submission_text')->nullable();
            $table->string('submission_file')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'project_id']);
        });
        Schema::create('levels', function (Blueprint $table): void {
            $table->id();
            $table->string('name_ar');
            $table->string('name_en');
            $table->unsignedInteger('order')->default(1);
            $table->timestamps();
        });
        Schema::create('user_level', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('level_id');
            $table->unsignedBigInteger('course_id');
            $table->timestamp('earned_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'level_id', 'course_id']);
        });
        Schema::create('contacts', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->text('message')->nullable();
            $table->boolean('read')->default(false);
            $table->string('request_type')->nullable();
            $table->string('resolution_status')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->unsignedBigInteger('resolved_user_id')->nullable();
            $table->json('resolution_metadata')->nullable();
            $table->timestamps();
        });

        (require database_path('migrations/2026_08_07_000022_create_account_file_deletions_table.php'))->up();
        (require database_path('migrations/2026_09_01_000066_create_ai_input_attachments.php'))->up();
        (require database_path('migrations/2026_09_01_000078_create_internal_signals_table.php'))->up();
        (require database_path('migrations/2026_09_02_000001_snapshot_project_reviews.php'))->up();
    }
}
