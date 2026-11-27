<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Course;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

abstract class EnrolledCourseWorkflowTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->string('name_ar')->nullable();
            $table->string('name_en')->nullable();
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('role')->default('client');
            $table->boolean('active')->default(true);
            $table->boolean('notifications_status')->default(true);
            $table->boolean('marketing_notifications_enabled')->default(true);
            $table->string('portfolio_slug')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('courses', function (Blueprint $table): void {
            $table->id();
            $table->string('name_ar')->nullable();
            $table->string('name_en')->nullable();
            $table->boolean('awards_badge')->default(false);
            $table->string('certificate_text_template_key', 32)->default('completion');
            $table->boolean('is_coming_soon')->default(false);
            $table->boolean('is_catalog_visible')->default(true);
            $table->unsignedBigInteger('authoring_version')->default(1);
            $table->unsignedBigInteger('last_published_authoring_version')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->string('badge_track')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('course_teacher', function (Blueprint $table): void {
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('teacher_id');
            $table->timestamps();
        });
        Schema::create('classification_course', function (Blueprint $table): void {
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('classification_id');
        });
        Schema::create('photos', function (Blueprint $table): void {
            $table->id();
            $table->string('path');
            $table->string('type')->default('featured');
            $table->string('photoable_type');
            $table->unsignedBigInteger('photoable_id');
            $table->timestamps();
        });
        Schema::create('course_enrollments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('order_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('expires_at')->nullable();
            $table->unsignedBigInteger('completed_curriculum_revision')->nullable();
            $table->timestamp('curriculum_completed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('course_modules', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('course_id');
            $table->string('title_ar')->nullable();
            $table->unsignedInteger('order')->default(1);
            $table->timestamps();
        });
        Schema::create('financial_entitlement_holds', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('enrollment_id')->nullable();
            $table->string('status', 24)->default('active');
            $table->string('entitlement_scope', 16)->default('course');
            $table->timestamps();
        });
        Schema::create('course_sections', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('module_id');
            $table->string('sectionable_type')->nullable();
            $table->unsignedBigInteger('sectionable_id')->nullable();
            $table->string('section_type')->nullable();
            $table->unsignedInteger('order')->default(1);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('student_notifications', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('delivery_key', 64)->nullable();
            $table->string('notification_type');
            $table->string('notifiable_type')->nullable();
            $table->unsignedBigInteger('notifiable_id')->nullable();
            $table->string('title_ar');
            $table->string('title_en');
            $table->text('message_ar');
            $table->text('message_en');
            $table->string('link')->nullable();
            $table->string('image_url')->nullable();
            $table->string('action_label_ar')->nullable();
            $table->string('action_label_en')->nullable();
            $table->boolean('is_read')->default(false);
            $table->timestamp('read_at')->nullable();
            $table->timestamp('push_attempted_at')->nullable();
            $table->unsignedSmallInteger('push_attempts')->default(0);
            $table->timestamp('push_sent_at')->nullable();
            $table->timestamp('push_failed_at')->nullable();
            $table->string('push_failure_code', 64)->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'delivery_key']);
        });
        Schema::create('admin_notifications', function (Blueprint $table): void {
            $table->id();
            $table->string('system_key')->nullable()->unique();
            $table->string('surface')->default('announcement');
            $table->string('title_ar')->nullable();
            $table->string('title_en')->nullable();
            $table->text('description_ar')->nullable();
            $table->text('description_en')->nullable();
            $table->string('action_label_ar')->nullable();
            $table->string('action_label_en')->nullable();
            $table->string('secondary_action_label_ar')->nullable();
            $table->string('secondary_action_label_en')->nullable();
            $table->text('link')->nullable();
            $table->string('image')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_dismissible')->default(true);
            $table->unsignedInteger('priority')->default(0);
            $table->unsignedInteger('cooldown_hours')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->uuid('authoring_request_id')->nullable();
            $table->timestamps();
        });
        Schema::create('user_device_tokens', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('device_token')->unique();
            $table->string('device_type')->nullable();
            $table->timestamps();
        });
        Schema::create('notification_push_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('student_notification_id');
            $table->unsignedBigInteger('user_device_token_id');
            $table->string('token_fingerprint', 64);
            $table->string('device_os', 20)->nullable();
            $table->string('status', 24)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('attempted_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('failure_code', 64)->nullable();
            $table->timestamps();
            $table->unique(['student_notification_id', 'user_device_token_id']);
        });
    }

    protected function user(string $email): User
    {
        $id = DB::table('users')->insertGetId([
            'name' => 'Student',
            'email' => $email,
            'role' => 'client',
            'active' => true,
            'notifications_status' => true,
            'marketing_notifications_enabled' => true,
            'portfolio_slug' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    protected function course(): Course
    {
        $id = DB::table('courses')->insertGetId([
            'name_ar' => 'كورس تجريبي',
            'name_en' => 'Test course',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $moduleId = DB::table('course_modules')->insertGetId([
            'course_id' => $id,
            'title_ar' => 'محتوى الكورس',
            'order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('course_sections')->insert([
            'course_id' => $id,
            'module_id' => $moduleId,
            'section_type' => 'lesson',
            'order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Course::query()->findOrFail($id);
    }

    protected function tearDown(): void
    {
        foreach ([
            'notification_push_deliveries',
            'user_device_tokens',
            'admin_notifications',
            'student_notifications',
            'classification_course',
            'course_teacher',
            'photos',
            'financial_entitlement_holds',
            'course_sections',
            'course_enrollments',
            'courses',
            'users',
            'course_modules',
        ] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }
}
