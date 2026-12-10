<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\GenerateCourseChatReply;
use App\Models\AiInputAttachment;
use App\Models\AiUsageEvent;
use App\Models\CourseAuthoringRevision;
use App\Models\CourseChatTurn;
use App\Models\Lesson;
use App\Models\Order;
use App\Models\Project;
use App\Models\ProjectSubmission;
use App\Services\AiConsentService;
use App\Services\AiInputAttachmentService;
use App\Services\AiStreamCheckpointService;
use App\Services\AiUsageSettlementService;
use App\Services\CourseChatPromptContextService;
use App\Services\CourseChatTurnService;
use App\Services\CourseHeroSelectionService;
use App\Services\PaidAiCallExecutionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LearningPlatformTestCase;

final class CourseChatLifecycleTest extends LearningPlatformTestCase
{
    public function test_course_chat_capacity_is_scoped_to_the_purchased_plan(): void
    {
        $user = $this->user();
        app(AiConsentService::class)->record($user, true);
        $course = $this->course();
        $order = $this->order($user, $course, Order::PAYMENT_METHOD_WALLET_COINS, 4000, 4000);
        $plan = $this->paidPlanTerms($course);
        DB::table('course_enrollments')->insert([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'order_id' => $order->id,
            'access_plan_id' => $plan['id'],
            'access_plan_snapshot' => json_encode($plan['snapshot'], JSON_THROW_ON_ERROR),
            'is_active' => true,
            'access_granted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        config()->set('openrouter.api_key', 'test-key');
        config()->set('openrouter.default_model', 'test/model');
        config()->set('openrouter.allowed_models', ['test/model']);
        config()->set('openrouter.web_search_enabled', true);
        Http::fake([
            '*' => Http::response(['choices' => [['message' => ['content' => 'رد']]]], 200),
        ]);

        $user->forceFill(['coach_paused' => true])->save();
        $pausedId = (string) Str::uuid();
        $this->actingAs($user, 'api')->getJson('/api/v1/course-chat/messages?course_id='.$course->id)
            ->assertOk()->assertJsonPath('data.coach_paused', true);
        $this->actingAs($user, 'api')->postJson('/api/v1/courses/'.$course->id.'/chat', [
            'message' => 'سؤال أثناء الإيقاف', 'client_request_id' => $pausedId,
        ])->assertForbidden()->assertJsonPath('code', 'student_coach_paused');
        $this->assertDatabaseMissing('course_chat_turns', ['client_request_id' => $pausedId]);
        $user->forceFill(['coach_paused' => false])->save();

        $firstRequestId = (string) Str::uuid();
        $this->actingAs($user, 'api')
            ->postJson('/api/v1/courses/'.$course->id.'/chat', [
                'message' => 'السؤال الأول',
                'client_request_id' => $firstRequestId,
            ])
            ->assertOk()
            ->assertJsonPath('code', 'chat_answer_in_progress');
        $this->actingAs($user, 'api')
            ->postJson('/api/v1/courses/'.$course->id.'/chat', [
                'message' => 'السؤال الأول',
                'client_request_id' => $firstRequestId,
            ])
            ->assertOk()
            ->assertJsonPath('data.unavailable', false);
        $this->actingAs($user, 'api')
            ->postJson('/api/v1/courses/'.$course->id.'/chat', [
                'message' => 'السؤال الثاني',
                'client_request_id' => (string) Str::uuid(),
            ])
            ->assertOk()
            ->assertJsonPath('code', 'chat_answer_in_progress')
            ->assertJsonPath('data.poll_window_seconds', 95);
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            self::assertSame('openrouter:web_search', data_get($request->data(), 'tools.0.type'));
        }
    }

    public function test_course_chat_context_is_server_owned_and_scoped(): void
    {
        $user = $this->user();
        $course = $this->course();
        $turns = app(CourseChatTurnService::class);
        $first = $turns->begin(
            $user->id,
            $course->id,
            null,
            null,
            '1f87903b-6035-4d5d-bb12-c6f796a71f47',
            'أريد كتابة عرض خدمة',
            'ar',
            'prompt-v1'
        );
        $turns->complete($first, 'ابدأ بالنتيجة التي تقدمها');
        $current = $turns->begin(
            $user->id,
            $course->id,
            null,
            null,
            '16e28c35-c2db-437d-aa3a-094111bec808',
            'وماذا أفعل بعدها؟',
            'ar',
            'prompt-v1'
        );

        self::assertSame([
            ['role' => 'user', 'content' => 'أريد كتابة عرض خدمة'],
            ['role' => 'assistant', 'content' => 'ابدأ بالنتيجة التي تقدمها'],
        ], $turns->context(
            $user->id,
            $course->id,
            null,
            'ar',
            'prompt-v1',
            $current->id
        ));
        self::assertSame([], $turns->context(
            $user->id,
            $course->id,
            null,
            'en',
            'prompt-v1',
            $current->id
        ));
    }

    public function test_course_chat_replay_presents_a_settled_answer_without_a_second_provider_call(): void
    {
        $user = $this->user();
        app(AiConsentService::class)->record($user, true);
        $course = $this->course();
        $order = $this->order($user, $course, Order::PAYMENT_METHOD_WALLET_COINS, 4000, 4000);
        $plan = $this->paidPlanTerms($course);
        $enrollmentId = DB::table('course_enrollments')->insertGetId([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'order_id' => $order->id,
            'access_plan_id' => $plan['id'],
            'access_plan_snapshot' => json_encode($plan['snapshot'], JSON_THROW_ON_ERROR),
            'is_active' => true,
            'access_granted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $requestId = '4e52629a-8452-4636-8e8f-84d3ed611cf4';
        $question = 'أعد لي النتيجة المحفوظة';
        $promptVersion = sha1('previous course chat policy');
        $turn = app(CourseChatTurnService::class)->begin(
            $user->id,
            $course->id,
            $enrollmentId,
            null,
            $requestId,
            $question,
            'ar',
            $promptVersion
        );
        $usage = AiUsageEvent::query()->create([
            'request_id' => $requestId,
            'enrollment_id' => $enrollmentId,
            'user_id' => $user->id,
            'course_id' => $course->id,
            'feature' => 'course_chat',
            'status' => 'completed',
            'metadata' => [
                'accepted_response' => 'هذه هي الإجابة المحفوظة',
                'request_context' => [
                    'question_hash' => hash('sha256', $question.'|'),
                    'lesson_id' => null,
                    'language' => 'ar',
                    'prompt_version' => $promptVersion,
                ],
            ],
            'completed_at' => now(),
        ]);
        Http::fake();

        $this->withHeader('Accept-Language', 'ar')
            ->actingAs($user, 'api')
            ->postJson('/api/v1/courses/'.$course->id.'/chat', [
                'message' => $question,
                'client_request_id' => $requestId,
            ])
            ->assertOk()
            ->assertJsonPath('data.message', 'هذه هي الإجابة المحفوظة')
            ->assertJsonPath('data.turn_status', CourseChatTurn::COMPLETED);

        self::assertSame(CourseChatTurn::COMPLETED, $turn->fresh()->status);
        self::assertNull(data_get($usage->fresh()->metadata, 'accepted_response'));
        self::assertNotNull(data_get($usage->fresh()->metadata, 'presentation_completed_at'));

        // Simulate a duplicate left by an older worker that stopped between
        // publishing its answer and erasing the temporary ledger copy.
        $usage->refresh();
        $metadata = $usage->metadata;
        $metadata['accepted_response'] = 'هذه هي الإجابة المحفوظة';
        $usage->forceFill(['metadata' => $metadata])->save();
        $this->freezeSecond(function () use ($course, $question, $requestId, $turn): void {
            $turn->forceFill(['expires_at' => now()])->save();
            $uri = '/api/v1/course-chat/turns/'.$requestId;
            foreach (['retained', 'pruned'] as $state) {
                if ($state === 'pruned') {
                    $turn->delete();
                }
                $this->getJson($uri)->assertStatus(410)->assertJsonPath('code', 'chat_turn_expired')
                    ->assertJsonPath('data', null);
                $this->deleteJson($uri)->assertStatus(410)->assertJsonPath('code', 'chat_turn_expired');
                $this->postJson('/api/v1/courses/'.$course->id.'/chat', [
                    'message' => $question,
                    'client_request_id' => $requestId,
                ])->assertStatus(410)->assertJsonPath('code', 'chat_turn_expired')
                    ->assertJsonPath('data', null);
            }
            $this->assertDatabaseMissing('course_chat_turns', ['client_request_id' => $requestId]);
        });

        Http::assertNothingSent();
    }

    #[DataProvider('queuedChatReturnOrders')]
    public function test_reopening_and_resending_keep_one_question_and_one_reply_in_the_original_course(array $order): void
    {
        Bus::fake();
        Http::preventStrayRequests();
        config([
            'openrouter.api_key' => 'test-key',
            'openrouter.default_model' => 'test/model',
            'openrouter.allowed_models' => ['test/model'],
            'openrouter.fallback_models' => [],
        ]);
        $answer = 'راجع ترتيب المشاهد';
        Http::fake([
            '*' => Http::response(['choices' => [['message' => ['content' => $answer]]]], 200),
        ]);

        $user = $this->user();
        app(AiConsentService::class)->record($user, true);
        $original = $this->course(['name_en' => 'Editing']);
        $other = $this->course(['name_en' => 'Photography']);
        foreach ([$original, $other] as $course) {
            $purchase = $this->order($user, $course, Order::PAYMENT_METHOD_WALLET_COINS, 4000, 4000);
            $plan = $this->paidPlanTerms($course);
            DB::table('course_enrollments')->insert([
                'user_id' => $user->id,
                'course_id' => $course->id,
                'order_id' => $purchase->id,
                'access_plan_id' => $plan['id'],
                'access_plan_snapshot' => json_encode($plan['snapshot'], JSON_THROW_ON_ERROR),
                'is_active' => true,
                'access_granted_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $requestId = (string) Str::uuid();
        $question = 'إزاي أرتب المشاهد';
        $send = fn () => $this->postJson("/api/v1/courses/{$original->id}/chat", [
            'message' => $question, 'client_request_id' => $requestId,
        ]);
        $history = '/api/v1/course-chat/messages?course_id='.$original->id;
        $this->actingAs($user, 'api')->withHeader('Accept-Language', 'ar');
        $send()->assertOk()->assertJsonPath('data.turn_status', 'queued');
        $worker = Bus::dispatched(GenerateCourseChatReply::class)->sole();
        Http::assertNothingSent();

        $expectedStatus = 'queued';
        foreach ($order as $event) {
            if ($event === 'worker') {
                app()->call([$worker, 'handle']);
                $expectedStatus = 'completed';
            } elseif ($event === 'retry') {
                $send()->assertOk()->assertJsonPath('data.turn_status', $expectedStatus);
            } else {
                $this->getJson('/api/v1/course-chat/messages?course_id='.$other->id)
                    ->assertOk()->assertJsonCount(0, 'data.messages');
                $this->getJson($history)->assertOk()
                    ->assertJsonCount(2, 'data.messages')
                    ->assertJsonPath('data.messages.0.text', $question)
                    ->assertJsonPath('data.messages.1.delivery_status', $expectedStatus);
            }
        }

        $this->getJson('/api/v1/course-chat/turns/'.$requestId)->assertOk()
            ->assertJsonPath('data.turn_status', 'completed')->assertJsonPath('data.message', $answer);
        $this->getJson($history)->assertOk()->assertJsonCount(2, 'data.messages')
            ->assertJsonPath('data.messages.0.role', 'user')
            ->assertJsonPath('data.messages.0.text', $question)
            ->assertJsonPath('data.messages.0.client_request_id', $requestId)
            ->assertJsonPath('data.messages.1.role', 'assistant')
            ->assertJsonPath('data.messages.1.text', $answer)
            ->assertJsonPath('data.messages.1.client_request_id', $requestId);
        self::assertSame('completed', AiUsageEvent::query()->where('request_id', $requestId)->sole()->status);
        Bus::assertDispatchedTimes(GenerateCourseChatReply::class, 1);
        Http::assertSentCount(1);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function queuedChatReturnOrders(): iterable
    {
        $events = ['reopen', 'retry', 'worker'];
        foreach ($events as $first) {
            foreach (array_diff($events, [$first]) as $second) {
                $last = array_values(array_diff($events, [$first, $second]))[0];

                yield "$first, $second, $last" => [[$first, $second, $last]];
            }
        }
    }

    public function test_resending_a_queued_question_across_a_retained_lesson_revision_reuses_its_original_turn(): void
    {
        Bus::fake();
        Http::preventStrayRequests();
        config([
            'openrouter.api_key' => 'test-key',
            'openrouter.default_model' => 'test/model',
            'openrouter.allowed_models' => ['test/model'],
            'openrouter.fallback_models' => [],
        ]);
        $answer = 'جرّب تغيير ترتيب المشاهد';
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => $answer]]]], 200)]);
        $user = $this->user();
        app(AiConsentService::class)->record($user, true);
        $course = $this->course();
        $plan = $this->paidPlanTerms($course);
        $order = $this->order($user, $course, Order::PAYMENT_METHOD_WALLET_COINS, 4000, 4000);
        DB::table('course_enrollments')->insert([
            'user_id' => $user->id, 'course_id' => $course->id, 'order_id' => $order->id,
            'access_plan_id' => $plan['id'], 'access_plan_snapshot' => json_encode($plan['snapshot'], JSON_THROW_ON_ERROR),
            'is_active' => true, 'access_granted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $module = $course->modules()->create(['title_ar' => 'الوحدة', 'order' => 1]);
        $reel = fn (string $title) => DB::table('lessons')->insertGetId([
            'list_id' => $course->id, 'title' => $title, 'is_opened' => true,
        ]);
        $oldLesson = $reel('ترتيب المشاهد');
        $section = $course->sections()->create([
            'module_id' => $module->id, 'section_type' => 'lesson',
            'sectionable_type' => Lesson::class, 'sectionable_id' => $oldLesson, 'order' => 1,
        ]);
        $requestId = (string) Str::uuid();
        $question = 'إزاي أرتب المشاهد';
        $send = fn (int $lessonId, string $text) => $this->postJson("/api/v1/courses/{$course->id}/chat", [
            'client_request_id' => $requestId, 'lesson_id' => $lessonId, 'message' => $text,
        ]);
        $this->actingAs($user, 'api')->withHeader('Accept-Language', 'ar');
        $send($oldLesson, $question)->assertOk()->assertJsonPath('data.turn_status', 'queued');
        $worker = Bus::dispatched(GenerateCourseChatReply::class)->sole();
        $turn = CourseChatTurn::query()->sole();

        $currentLesson = $reel('ترتيب المشاهد بعد النشر');
        $section->update(['sectionable_id' => $currentLesson]);
        $otherLesson = $reel('الصوت');
        $course->sections()->create([
            'module_id' => $module->id, 'section_type' => 'lesson',
            'sectionable_type' => Lesson::class, 'sectionable_id' => $otherLesson, 'order' => 2,
        ]);
        DB::table('courses')->where('id', $course->id)->update(['description_ar' => 'الوصف المنشور بعد التعديل']);
        $revision = DB::table('course_authoring_revisions')->insertGetId([
            'canonical_course_id' => $course->id, 'revision_course_id' => $course->id,
            'base_authoring_version' => 1, 'published_authoring_version' => 2,
            'status' => CourseAuthoringRevision::ARCHIVED, 'clone_key' => (string) Str::uuid(), 'published_at' => now(),
        ]);
        DB::table('course_authoring_revision_entities')->insert([
            'course_authoring_revision_id' => $revision, 'entity_type' => Lesson::class,
            'source_entity_id' => $oldLesson, 'revision_entity_id' => $currentLesson,
            'survives_publish' => true, 'carries_learner_state' => true, 'learner_root_entity_id' => $oldLesson,
        ]);

        $history = "/api/v1/course-chat/messages?course_id={$course->id}&lesson_id=$currentLesson";
        $this->getJson($history)->assertOk()->assertJsonCount(2, 'data.messages')
            ->assertJsonPath('data.messages.0.text', $question);
        $send($oldLesson, $question)->assertOk()->assertJsonPath('data.turn_status', 'queued');
        $send($currentLesson, $question)->assertOk()->assertJsonPath('data.turn_status', 'queued');
        $send($currentLesson, 'سؤال تاني')->assertStatus(409)->assertJsonPath('code', 'chat_request_identity_conflict');
        $send($otherLesson, $question)->assertStatus(409)->assertJsonPath('code', 'chat_request_identity_conflict');
        Bus::assertDispatchedTimes(GenerateCourseChatReply::class, 1);

        app()->call([$worker, 'handle']);
        $send($currentLesson, $question)->assertOk()->assertJsonPath('data.message', $answer);
        $this->getJson($history)->assertOk()->assertJsonCount(2, 'data.messages')
            ->assertJsonPath('data.messages.0.client_request_id', $requestId)
            ->assertJsonPath('data.messages.1.text', $answer);
        self::assertSame($turn->getKey(), CourseChatTurn::query()->sole()->getKey());
        self::assertSame($oldLesson, $turn->fresh()->lesson_id);
        self::assertSame('completed', AiUsageEvent::query()->sole()->status);
        Http::assertSentCount(1);

        // A new request using the same old player link must use the currently
        // published lesson while the already accepted job keeps its snapshot.
        $newRequestId = (string) Str::uuid();
        $this->postJson("/api/v1/courses/{$course->id}/chat", [
            'client_request_id' => $newRequestId, 'lesson_id' => $oldLesson, 'message' => 'اشرح المثال الجديد',
        ])->assertOk()->assertJsonPath('data.turn_status', 'queued');
        $newTurn = CourseChatTurn::query()->where('client_request_id', $newRequestId)->sole();
        self::assertSame($currentLesson, $newTurn->lesson_id);
        self::assertNotSame($turn->prompt_version, $newTurn->prompt_version);
        $newPrompt = Bus::dispatched(GenerateCourseChatReply::class)->last()->messages;
        self::assertStringContainsString('ترتيب المشاهد بعد النشر', end($newPrompt)['content']);
        self::assertStringContainsString('الوصف المنشور بعد التعديل', end($newPrompt)['content']);
        $oldPrompt = $worker->messages;
        self::assertStringNotContainsString('ترتيب المشاهد بعد النشر', end($oldPrompt)['content']);
        Http::assertSentCount(1);
    }

    public function test_home_hero_change_keeps_completed_course_chat_in_the_next_prompt(): void
    {
        Schema::table('courses', fn (Blueprint $table) => $table->unsignedBigInteger('authoring_version')->default(1));
        (require database_path('migrations/2026_09_01_000072_add_publication_revision_to_courses.php'))->up();
        $locks = require database_path('migrations/2026_09_01_000084_create_admin_singleton_locks_table.php');
        $locks->up();
        try {
            Bus::fake();
            Http::preventStrayRequests();
            config(['openrouter.default_model' => 'test/model', 'openrouter.allowed_models' => ['test/model']]);
            $user = $this->user();
            app(AiConsentService::class)->record($user, true);
            $course = $this->course(['authoring_version' => 4, 'last_published_authoring_version' => 4]);
            $plan = $this->paidPlanTerms($course);
            $order = $this->order($user, $course, Order::PAYMENT_METHOD_WALLET_COINS, 4000, 4000);
            $enrollmentId = DB::table('course_enrollments')->insertGetId([
                'user_id' => $user->id, 'course_id' => $course->id, 'order_id' => $order->id,
                'access_plan_id' => $plan['id'], 'access_plan_snapshot' => json_encode($plan['snapshot'], JSON_THROW_ON_ERROR),
                'is_active' => true, 'access_granted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $promptContext = app(CourseChatPromptContextService::class);
            $turns = app(CourseChatTurnService::class);
            $question = 'كيف أرتب الدروس؟';
            $answer = 'ابدأ بالمثال المشروح';
            $first = $turns->begin($user->id, $course->id, $enrollmentId, null,
                (string) Str::uuid(), $question, 'ar', $promptContext->version($course));
            self::assertTrue($turns->complete($first, $answer));

            app(CourseHeroSelectionService::class)->synchronize($course, 4, true);
            $course->refresh();
            self::assertSame(5, (int) $course->authoring_version);
            self::assertSame(4, $course->publishedRevision());
            $this->actingAs($user, 'api')->withHeader('Accept-Language', 'ar')
                ->postJson("/api/v1/courses/{$course->id}/chat", [
                    'client_request_id' => (string) Str::uuid(), 'message' => 'ما الخطوة الجاية؟',
                ])->assertOk()->assertJsonPath('data.turn_status', 'queued');
            $job = Bus::dispatched(GenerateCourseChatReply::class)->sole();
            self::assertSame(['system', 'user', 'assistant', 'user'], array_column($job->messages, 'role'));
            self::assertSame($question, $job->messages[1]['content']);
            self::assertSame($answer, $job->messages[2]['content']);
        } finally {
            $locks->down();
        }
    }

    public static function technicalCourseChatQuestions(): array
    {
        return [
            'code within question' => ['Explain <html><body>Example</body></html> using that stack trace.'],
            'markup-only question' => ['<input type="email" required>'],
        ];
    }

    #[DataProvider('technicalCourseChatQuestions')]
    public function test_course_chat_admission_keeps_completed_technical_context_and_excludes_failed_turns(
        string $question
    ): void {
        Bus::fake();
        Http::preventStrayRequests();
        config([
            'openrouter.default_model' => 'test/model',
            'openrouter.allowed_models' => ['test/model'],
            'openrouter.fallback_models' => [],
        ]);
        $user = $this->user();
        $courseDescription = 'Build <form method="post"> with <input type="email" required>.';
        app(AiConsentService::class)->record($user, true);
        $lessonDescription = 'Explain <label for="email"> and <input id="email">.';
        $course = $this->course(['description_ar' => $courseDescription]);
        $module = $course->modules()->create(['title_ar' => 'الوحدة', 'order' => 1]);
        $crossing = Project::query()->create(['requirements_text' => 'نفّذ المطلوب']);
        $course->sections()->whereNull('sectionable_type')->update([
            'module_id' => $module->id, 'section_type' => 'project',
            'sectionable_type' => Project::class, 'sectionable_id' => $crossing->id,
        ]);
        $lessonId = DB::table('lessons')->insertGetId([
            'list_id' => $course->id,
            'title' => 'HTML forms',
            'description' => $lessonDescription,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('course_sections')->insert([
            'course_id' => $course->id,
            'module_id' => $module->id,
            'sectionable_type' => Lesson::class,
            'sectionable_id' => $lessonId,
            'section_type' => 'lesson',
            'title' => 'HTML forms',
            'order' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $order = $this->order($user, $course, Order::PAYMENT_METHOD_WALLET_COINS, 4000, 4000);
        $plan = $this->paidPlanTerms($course);
        $enrollmentId = DB::table('course_enrollments')->insertGetId([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'order_id' => $order->id,
            'access_plan_id' => $plan['id'],
            'access_plan_snapshot' => json_encode($plan['snapshot'], JSON_THROW_ON_ERROR),
            'is_active' => true,
            'access_granted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->actingAs($user, 'api')
            ->postJson('/api/v1/courses/'.$course->id.'/chat', [
                'message' => $question, 'client_request_id' => (string) Str::uuid(), 'lesson_id' => $lessonId,
            ])->assertStatus(403)->assertJsonPath('code', 'chat_lesson_locked');
        Bus::assertNotDispatched(GenerateCourseChatReply::class);
        $this->assertDatabaseCount('ai_usage_events', 0);

        ProjectSubmission::create([
            'public_id' => (string) Str::uuid(), 'user_id' => $user->id, 'project_id' => $crossing->id,
            'idempotency_key' => (string) Str::uuid(), 'effort_status' => 'valid',
            'review_status' => ProjectSubmission::STATUS_PASSED, 'submitted_at' => now(), 'reviewed_at' => now(),
        ]);
        $promptVersion = app(CourseChatPromptContextService::class)->version($course);
        $turns = app(CourseChatTurnService::class);
        $technicalQuestion = 'Why does SQLSTATE appear in the stack trace for <html> output?';
        $technicalAnswer = 'SQLSTATE identifies a database error. Review the stack trace, then render <html><body>Example</body></html> as text.';
        $completed = $turns->begin(
            $user->id, $course->id, $enrollmentId, $lessonId,
            (string) Str::uuid(), $technicalQuestion, 'ar', $promptVersion
        );
        self::assertTrue($turns->complete($completed, $technicalAnswer));
        $failed = $turns->begin(
            $user->id, $course->id, $enrollmentId, $lessonId,
            (string) Str::uuid(), 'Failed question must stay out of context', 'ar', $promptVersion
        );
        $failed->forceFill([
            'status' => CourseChatTurn::FAILED,
            'answer' => 'Incomplete failed checkpoint must stay out of context',
            'error_code' => 'chat_provider_outcome_unknown',
            'completed_at' => now(),
        ])->save();
        $requestId = (string) Str::uuid();

        $this->withHeader('Accept-Language', 'ar')
            ->actingAs($user, 'api')
            ->postJson('/api/v1/courses/'.$course->id.'/chat', [
                'message' => $question,
                'client_request_id' => $requestId,
                'lesson_id' => $lessonId,
            ])
            ->assertOk()
            ->assertJsonPath('data.turn_status', CourseChatTurn::QUEUED);

        $this->postJson('/api/v1/courses/'.$course->id.'/chat', [
            'message' => $question,
            'client_request_id' => $requestId,
            'lesson_id' => $lessonId,
        ])->assertOk();
        $this->postJson('/api/v1/courses/'.$course->id.'/chat', [
            'message' => $question.'<br>',
            'client_request_id' => $requestId,
            'lesson_id' => $lessonId,
        ])->assertStatus(409)->assertJsonPath('code', 'chat_request_identity_conflict');

        config(['openrouter.chat_daily_request_limit_per_user' => 1]);
        $blockedRequest = (string) Str::uuid();
        $this->postJson('/api/v1/courses/'.$course->id.'/chat', [
            'message' => 'ما وظيفة هذا الحقل؟',
            'client_request_id' => $blockedRequest,
            'lesson_id' => $lessonId,
        ])->assertOk()
            ->assertJsonPath('code', 'chat_daily_limit_reached')
            ->assertJsonPath('data.can_retry', false);
        $this->getJson('/api/v1/course-chat/turns/'.$blockedRequest)->assertOk()
            ->assertJsonPath('code', 'chat_daily_limit_reached')
            ->assertJsonPath('data.message', "استخدمت رسائل اليوم\nيمكنك إرسال رسائل جديدة غدًا");

        Bus::assertDispatched(GenerateCourseChatReply::class, function ($job) use (
            $technicalQuestion, $technicalAnswer, $question, $courseDescription, $lessonDescription
        ): bool {
            self::assertSame(['system', 'user', 'assistant', 'user'], array_column($job->messages, 'role'));
            $instructions = $job->messages[0]['content'];
            self::assertStringContainsString(
                'بالعامية المصرية الطبيعية حتى لو الطالب كتب فصحى',
                $instructions
            );
            self::assertStringContainsString('ما تكتبش فاصلة ولا نقطة', $instructions);
            self::assertStringContainsString(
                'الردود اللي فاتت مرجع للمعلومة مش للطول ولا للشكل',
                $instructions
            );
            self::assertStringContainsString(
                'الكود والمصطلحات والروابط والمعادلات اكتبها بعلاماتها الصحيحة',
                $instructions
            );
            self::assertStringNotContainsString($courseDescription, $instructions);
            self::assertStringNotContainsString($lessonDescription, $instructions);
            self::assertStringNotContainsString('HTML forms', $instructions);
            self::assertSame([
                ['role' => 'user', 'content' => $technicalQuestion],
                ['role' => 'assistant', 'content' => $technicalAnswer],
            ], array_slice($job->messages, 1, 2));

            $data = json_decode($job->messages[3]['content'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($courseDescription, $data['course']['description']);
            self::assertStringContainsString('HTML forms', $data['course']['outline']);
            self::assertSame(['title' => 'HTML forms', 'description' => $lessonDescription], $data['lesson']);
            self::assertSame($question, $data['question']);

            return true;
        });
        Bus::assertDispatchedTimes(GenerateCourseChatReply::class, 1);
        $newCrossing = Project::query()->create(['requirements_text' => 'نفّذ مشروع العبور الجديد']);
        $course->sections()->create([
            'module_id' => $module->id, 'section_type' => 'project',
            'sectionable_type' => Project::class, 'sectionable_id' => $newCrossing->id, 'order' => 1,
        ]);
        app()->call([Bus::dispatched(GenerateCourseChatReply::class)->sole(), 'handle']);
        $this->getJson('/api/v1/course-chat/turns/'.$requestId)->assertOk()
            ->assertJsonPath('code', 'chat_lesson_locked');
        self::assertSame('failed', AiUsageEvent::query()->where('request_id', $requestId)->sole()->status);
        Http::assertNothingSent();
    }

    public function test_stalled_course_chat_turns_are_closed_without_touching_live_turns(): void
    {
        $user = $this->user();
        $course = $this->course();
        $turns = app(CourseChatTurnService::class);
        $stalled = $turns->begin(
            $user->id,
            $course->id,
            null,
            null,
            '4bb3c73d-2e28-4f0c-8ca6-c5dc244944f0',
            'طلب انقطع أثناء الإجابة',
            'ar',
            'prompt-v1'
        );
        $live = $turns->begin(
            $user->id,
            $course->id,
            null,
            null,
            '7fbde4e9-2252-49f1-a791-b00308163be9',
            'طلب جارٍ الآن',
            'ar',
            'prompt-v1'
        );
        $turns->markStreaming($stalled);
        $stalled->forceFill(['updated_at' => now()->subMinutes(10)])->save();
        $stalledAt = $stalled->fresh()->updated_at;

        // A recovery poll observes the lease; it is not worker progress and
        // must not refresh an abandoned turn forever.
        $turns->markStreaming($stalled);
        self::assertTrue($stalledAt->equalTo($stalled->fresh()->updated_at));

        self::assertSame(1, $turns->failStalled());
        self::assertSame('failed', $stalled->fresh()->status);
        self::assertSame('chat_request_abandoned', $stalled->fresh()->error_code);
        self::assertSame('queued', $live->fresh()->status);
    }

    public function test_course_chat_polling_does_not_claim_or_refresh_the_worker_lease(): void
    {
        $user = $this->user();
        $course = $this->course();
        $requestId = 'c367557e-8cc7-428e-8735-60ada7d5d54d';
        $turn = app(CourseChatTurnService::class)->begin(
            $user->id,
            $course->id,
            null,
            null,
            $requestId,
            'هل بدأ العامل؟',
            'ar',
            'prompt-v1'
        );
        $turn->forceFill(['updated_at' => now()->subSeconds(10)])->save();
        $observedAt = $turn->fresh()->updated_at;

        $this->actingAs($user, 'api')
            ->getJson('/api/v1/course-chat/turns/'.$requestId)
            ->assertOk()
            ->assertJsonPath('code', 'chat_answer_in_progress')
            ->assertJsonPath('data.turn_status', CourseChatTurn::QUEUED);

        $turn->refresh();
        self::assertSame(CourseChatTurn::QUEUED, $turn->status);
        self::assertTrue($observedAt->equalTo($turn->updated_at));
    }

    public function test_recovery_reaches_a_stalled_turn_behind_a_live_one(): void
    {
        $user = $this->user();
        $course = $this->course();
        $turns = app(CourseChatTurnService::class);
        $start = fn (string $id) => $turns->begin($user->id, $course->id, null, null, $id, 'سؤال', 'ar', 'prompt-v1');
        $live = $start((string) Str::uuid());
        $stalled = $start((string) Str::uuid());
        $stalled->forceFill(['updated_at' => now()->subHour()])->save();

        $this->assertSame(0, $turns->recoverOpenTurns(1));
        $this->assertSame(1, $turns->recoverOpenTurns(1));
        $this->assertSame(CourseChatTurn::QUEUED, $live->fresh()->status);
        $this->assertSame(CourseChatTurn::FAILED, $stalled->fresh()->status);
    }

    public function test_course_chat_poll_never_recovers_a_stalled_turn_and_the_scheduler_does(): void
    {
        $user = $this->user();
        $course = $this->course();
        $requestId = '9a3c1f7e-5b2d-4c8e-9f10-2d3e4f5a6b7c';
        $turns = app(CourseChatTurnService::class);
        $turn = $turns->begin(
            $user->id,
            $course->id,
            null,
            null,
            $requestId,
            'سؤال انقطع عامله',
            'ar',
            'prompt-v1'
        );
        $turn->forceFill(['updated_at' => now()->subMinutes(10)])->save();
        $before = (array) DB::table('course_chat_turns')->where('id', $turn->id)->first();

        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });
        $this->actingAs($user, 'api')
            ->getJson('/api/v1/course-chat/turns/'.$requestId)
            ->assertOk()
            ->assertJsonPath('code', 'chat_answer_in_progress')
            ->assertJsonPath('data.turn_status', CourseChatTurn::QUEUED);
        self::assertSame([], $writes);
        self::assertEquals($before, (array) DB::table('course_chat_turns')->where('id', $turn->id)->first());

        $this->artisan('ai:recover-chat-turns')->assertSuccessful();

        self::assertSame(CourseChatTurn::FAILED, $turn->fresh()->status);
        self::assertSame('chat_request_abandoned', $turn->fresh()->error_code);
        $this->actingAs($user, 'api')
            ->getJson('/api/v1/course-chat/turns/'.$requestId)
            ->assertOk()
            ->assertJsonPath('data.turn_status', CourseChatTurn::FAILED);
    }

    public static function settledCourseChatDeliveryPaths(): array
    {
        return [
            'regular worker completion' => [false],
            'stalled turn recovery' => [true],
        ];
    }

    #[DataProvider('settledCourseChatDeliveryPaths')]
    public function test_course_chat_delivers_a_settled_answer_and_scrubs_its_temporary_copy(bool $stalled): void
    {
        $user = $this->user();
        $course = $this->course();
        $order = $this->order($user, $course, Order::PAYMENT_METHOD_WALLET_COINS, 4000, 4000);
        $enrollmentId = DB::table('course_enrollments')->insertGetId([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'order_id' => $order->id,
            'is_active' => true,
            'access_granted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $requestId = 'b1644f1f-21ff-4a52-bfc3-cf98fd87a388';
        $turns = app(CourseChatTurnService::class);
        $turn = $turns->begin(
            $user->id,
            $course->id,
            $enrollmentId,
            null,
            $requestId,
            'هل اكتملت الإجابة؟',
            'ar',
            'prompt-v1'
        );
        $turns->markStreaming($turn);
        $usageId = DB::table('ai_usage_events')->insertGetId([
            'request_id' => $requestId,
            'enrollment_id' => $enrollmentId,
            'user_id' => $user->id,
            'course_id' => $course->id,
            'feature' => 'course_chat',
            'status' => 'completed',
            'total_tokens' => 80,
            'cost_usd' => '0.012500',
            'metadata' => json_encode([
                'accepted_response' => 'الإجابة محفوظة بالفعل',
                'provider_file_annotations' => [['name' => 'learner attachment']],
                'usage_source' => 'provider',
            ], JSON_THROW_ON_ERROR),
            'completed_at' => now()->subMinutes(5),
            'created_at' => now()->subMinutes(6),
            'updated_at' => now()->subMinutes(5),
        ]);
        $usageEvent = AiUsageEvent::query()->findOrFail($usageId);
        if ($stalled) {
            $turn->forceFill(['updated_at' => now()->subMinutes(10)])->save();
            self::assertSame(1, $turns->failStalled());
        } else {
            $simulateWriteFailure = true;
            AiUsageEvent::updating(static function (AiUsageEvent $event) use ($usageId, &$simulateWriteFailure): void {
                if ((int) $event->id === $usageId && $simulateWriteFailure) {
                    throw new \RuntimeException('Test ledger write failure');
                }
            });
            try {
                $turns->complete($turn, 'الإجابة محفوظة بالفعل', $usageEvent);
                self::fail('Expected ledger cleanup to fail');
            } catch (\RuntimeException $exception) {
                self::assertSame('Test ledger write failure', $exception->getMessage());
            }
            self::assertSame(CourseChatTurn::STREAMING, $turn->fresh()->status);
            self::assertSame('الإجابة محفوظة بالفعل', $usageEvent->fresh()->metadata['accepted_response']);

            $simulateWriteFailure = false;
            self::assertTrue($turns->complete($turn, 'الإجابة محفوظة بالفعل', $usageEvent));
        }
        $recovered = $turn->fresh();
        self::assertSame('completed', $recovered->status);
        self::assertSame('الإجابة محفوظة بالفعل', $recovered->answer);
        self::assertSame($usageId, (int) $recovered->usage_event_id);
        self::assertNull($recovered->error_code);
        $usageEvent->refresh();
        self::assertArrayNotHasKey('accepted_response', $usageEvent->metadata);
        self::assertArrayNotHasKey('provider_file_annotations', $usageEvent->metadata);
        self::assertSame('provider', $usageEvent->metadata['usage_source']);
        self::assertSame(80, $usageEvent->total_tokens);
        self::assertSame('0.012500', $usageEvent->cost_usd);
        self::assertSame(
            'completed',
            $turns->begin(
                $user->id,
                $course->id,
                $enrollmentId,
                null,
                $requestId,
                'هل اكتملت الإجابة؟',
                'ar',
                'prompt-v1'
            )->status
        );
        self::assertSame(
            'الإجابة محفوظة بالفعل',
            $turns->page($user->id, $course->id, null)->items()[0]->answer
        );
    }

    public function test_stalled_course_chat_does_not_close_a_live_entitlement_lease(): void
    {
        $user = $this->user();
        $course = $this->course();
        $order = $this->order($user, $course, Order::PAYMENT_METHOD_WALLET_COINS, 4000, 4000);
        $enrollmentId = DB::table('course_enrollments')->insertGetId([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'order_id' => $order->id,
            'is_active' => true,
            'access_granted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $requestId = '0354f9a0-f2b4-4670-9bf7-e30430374097';
        $turns = app(CourseChatTurnService::class);
        $turn = $turns->begin(
            $user->id,
            $course->id,
            $enrollmentId,
            null,
            $requestId,
            'طلب ما زال داخل مهلة المزود',
            'ar',
            'prompt-v1'
        );
        $turns->markStreaming($turn);
        DB::table('ai_usage_events')->insert([
            'request_id' => $requestId,
            'enrollment_id' => $enrollmentId,
            'user_id' => $user->id,
            'course_id' => $course->id,
            'feature' => 'course_chat',
            'status' => 'reserved',
            'metadata' => json_encode([
                'provider_call_state' => 'started',
                'provider_call_started_at' => now()->toIso8601String(),
            ], JSON_THROW_ON_ERROR),
            'reservation_expires_at' => now()->addMinute(),
            'created_at' => now()->subMinutes(10),
            'updated_at' => now()->subMinutes(10),
        ]);
        $turn->forceFill(['updated_at' => now()->subMinutes(10)])->save();

        self::assertSame(0, $turns->failStalled());
        self::assertSame('streaming', $turn->fresh()->status);
    }

    public function test_unknown_course_chat_provider_outcome_releases_the_reservation_without_using_a_message(): void
    {
        $user = $this->user();
        $course = $this->course();
        $order = $this->order($user, $course, Order::PAYMENT_METHOD_WALLET_COINS, 4000, 4000);
        $enrollmentId = DB::table('course_enrollments')->insertGetId([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'order_id' => $order->id,
            'is_active' => true,
            'access_granted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('ai_entitlement_usages')->insert([
            'enrollment_id' => $enrollmentId,
            'feature' => 'course_chat',
            'used_requests' => 0,
            'reserved_requests' => 1,
            'used_tokens' => 0,
            'reserved_tokens' => 320,
            'used_cost_usd' => 0,
            'reserved_cost_usd' => 0.02,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $event = AiUsageEvent::query()->create([
            'request_id' => 'f1a86104-3287-4497-af62-f02c773795e2',
            'enrollment_id' => $enrollmentId,
            'user_id' => $user->id,
            'course_id' => $course->id,
            'feature' => 'course_chat',
            'status' => 'reserved',
            'reserved_tokens' => 320,
            'reserved_cost_usd' => 0.02,
            'reservation_expires_at' => now()->addMinute(),
            'metadata' => [
                'provider_call_state' => 'started',
                'provider_call_started_at' => now()->toIso8601String(),
            ],
        ]);

        app(AiUsageSettlementService::class)->settleUnknown(
            $event,
            ['course_id' => $course->id],
            'stream_disconnected_after_provider_start'
        );

        $usage = DB::table('ai_entitlement_usages')
            ->where('enrollment_id', $enrollmentId)
            ->where('feature', 'course_chat')
            ->first();
        self::assertSame(0, (int) $usage->used_requests);
        self::assertSame(0, (int) $usage->reserved_requests);
        self::assertSame(0, (int) $usage->used_tokens);
        self::assertSame(0, (int) $usage->reserved_tokens);
        self::assertSame('completed', $event->fresh()->status);
        self::assertFalse((bool) data_get($event->fresh()->metadata, 'entitlement_delivered'));
    }

    public function test_failed_course_chat_keeps_its_partial_response_and_owner_attachment(): void
    {
        Storage::fake('local');
        config()->set('projects.submission_disk', 'local');
        $user = $this->user();
        $course = $this->course();
        $order = $this->order($user, $course, Order::PAYMENT_METHOD_WALLET_COINS, 4000, 4000);
        $plan = $this->paidPlanTerms($course);
        $enrollmentId = DB::table('course_enrollments')->insertGetId([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'order_id' => $order->id,
            'access_plan_id' => $plan['id'],
            'access_plan_snapshot' => json_encode($plan['snapshot'], JSON_THROW_ON_ERROR),
            'is_active' => true,
            'access_granted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $requestId = '3951a571-53db-43b6-84d6-4af2a77162d5';
        $turns = app(CourseChatTurnService::class);
        $turn = $turns->begin(
            $user->id,
            $course->id,
            $enrollmentId,
            null,
            $requestId,
            'اشرح الخطوة التالية',
            'ar',
            'prompt-v1'
        );
        $uploads = app(AiInputAttachmentService::class);
        $contents = 'Course question context';
        $attachment = $uploads->store(
            $user,
            $course,
            UploadedFile::fake()->createWithContent('question.txt', $contents),
            AiInputAttachment::PURPOSE_COURSE_CHAT,
            (string) Str::uuid()
        );
        $uploads->claim(
            $user,
            $course,
            [$attachment->public_id],
            AiInputAttachment::PURPOSE_COURSE_CHAT,
            AiInputAttachment::OWNER_COURSE_CHAT_TURN,
            $turn->id
        );
        $turns->markStreaming($turn);
        app(AiStreamCheckpointService::class)->courseChat(
            $turn->fresh(),
            'ابدأ بتجهيز الملف ثم راجع'
        );
        $turns->fail($turn->fresh(), 'chat_provider_outcome_unknown');
        $expected = "ابدأ بتجهيز الملف ثم راجع\n\nتوقف الرد قبل أن يكتمل";

        $this->actingAs($user, 'api')
            ->getJson('/api/v1/course-chat/turns/'.$requestId)
            ->assertOk()
            ->assertJsonPath('data.turn_status', CourseChatTurn::FAILED)
            ->assertJsonPath('data.message', $expected)
            ->assertJsonPath('data.partial', true)
            ->assertJsonPath('data.can_retry', false);

        $history = $this->actingAs($user, 'api')
            ->getJson('/api/v1/course-chat/messages?course_id='.$course->id)
            ->assertOk()
            ->assertJsonPath('data.messages.1.delivery_status', CourseChatTurn::FAILED)
            ->assertJsonPath('data.messages.1.text', $expected)
            ->assertJsonPath('data.messages.1.partial', true)
            ->assertJsonPath('data.messages.1.context_eligible', false);
        $history->assertJsonPath('data.messages.0.attachments.0.id', $attachment->public_id);
        $link = $history->json('data.messages.0.attachments.0.download_url');
        self::assertSame($contents, $this->get($link)->assertOk()->streamedContent());
        $this->get($link.'&user=0')->assertForbidden();
        $this->travel(31)->minutes(function () use ($link): void {
            $this->get($link)->assertForbidden();
        });
    }

    public function test_cancelled_course_chat_status_remains_a_clean_terminal_result(): void
    {
        $user = $this->user();
        $course = $this->course();
        $requestId = '0d2210e7-13fa-4f03-893d-adca70606274';
        $turns = app(CourseChatTurnService::class);
        $turn = $turns->begin(
            $user->id,
            $course->id,
            null,
            null,
            $requestId,
            'أوقف هذا الرد',
            'ar',
            'prompt-v1'
        );

        $this->actingAs($user, 'api')
            ->deleteJson('/api/v1/course-chat/turns/'.$requestId)
            ->assertOk()
            ->assertJsonPath('code', 'chat_turn_cancelled');

        $stream = $this->get('/api/v1/course-chat/turns/'.$requestId.'/events')->assertOk()->streamedContent();
        self::assertStringContainsString('event: update', $stream);
        self::assertStringContainsString('"turn_status":"cancelled"', $stream);
        $this->actingAs($this->user(), 'api')->getJson('/api/v1/course-chat/turns/'.$requestId.'/events')->assertNotFound();
        $this->actingAs($user, 'api');

        self::assertFalse($turns->markStreaming($turn->fresh()));
        self::assertFalse($turns->complete($turn->fresh(), 'رد وصل بعد الإلغاء'));
        $turns->fail($turn->fresh(), 'late_worker_failure');

        $this->actingAs($user, 'api')
            ->getJson('/api/v1/course-chat/turns/'.$requestId)
            ->assertOk()
            ->assertJsonPath('data.turn_status', CourseChatTurn::CANCELLED)
            ->assertJsonPath('data.message', 'تم إيقاف الرد')
            ->assertJsonPath('data.can_retry', false);
    }

    public static function paidCourseChatCancellationStates(): array
    {
        return [
            'landed provider answer' => [false, 'provider_call_in_progress'],
            'settled answer awaiting presentation' => [true, 'chat_turn_completed'],
        ];
    }

    #[DataProvider('paidCourseChatCancellationStates')]
    public function test_cancelling_a_paid_course_chat_answer_preserves_delivery_and_quota(
        bool $settled,
        string $expectedCode
    ): void {
        Http::preventStrayRequests();
        $user = $this->user();
        app(AiConsentService::class)->record($user, true);
        $course = $this->course();
        $order = $this->order($user, $course, Order::PAYMENT_METHOD_WALLET_COINS, 4000, 4000);
        $enrollmentId = DB::table('course_enrollments')->insertGetId([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'order_id' => $order->id,
            'is_active' => true,
            'access_granted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('ai_entitlement_usages')->insert([
            'enrollment_id' => $enrollmentId,
            'feature' => 'course_chat',
            'used_requests' => 0,
            'reserved_requests' => 1,
            'used_tokens' => 0,
            'reserved_tokens' => 320,
            'used_cost_usd' => 0,
            'reserved_cost_usd' => 0.02,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $requestId = (string) Str::uuid();
        $turns = app(CourseChatTurnService::class);
        $turn = $turns->begin(
            $user->id, $course->id, $enrollmentId, null,
            $requestId, 'Explain the next step', 'en', 'prompt-v1'
        );
        $turns->markStreaming($turn);
        $event = AiUsageEvent::query()->create([
            'request_id' => $requestId,
            'enrollment_id' => $enrollmentId,
            'user_id' => $user->id,
            'course_id' => $course->id,
            'feature' => 'course_chat',
            'status' => 'reserved',
            'reserved_tokens' => 320,
            'reserved_cost_usd' => 0.02,
            'reservation_expires_at' => now()->addMinute(),
        ]);
        $paidCalls = app(PaidAiCallExecutionService::class);
        $settlements = app(AiUsageSettlementService::class);
        $result = [
            'message' => 'The paid answer is ready.',
            'provider_request_id' => 'generation-cancel-race',
            'usage' => [
                'prompt_tokens' => 80,
                'completion_tokens' => 40,
                'total_tokens' => 120,
                'cost' => 0.015,
                'cost_reported' => true,
            ],
        ];
        self::assertSame(PaidAiCallExecutionService::START,
            $paidCalls->beginForActiveUser($event, 'cancel-race-worker', $user->id));
        self::assertSame(PaidAiCallExecutionService::LANDED,
            $paidCalls->landSuccessfulResultForActiveUser(
                $event, 'cancel-race-worker', $user->id, $result
            ));
        if ($settled) {
            self::assertSame(AiUsageSettlementService::SETTLEMENT_ACCEPTED,
                $settlements->settleForActiveUser($event, $result, $user->id));
        }
        $usageBefore = DB::table('ai_entitlement_usages')->where('enrollment_id', $enrollmentId)->first();

        $this->actingAs($user, 'api')
            ->deleteJson('/api/v1/course-chat/turns/'.$requestId)
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', $expectedCode);

        self::assertSame(CourseChatTurn::STREAMING, $turn->fresh()->status);
        self::assertSame($settled ? 'completed' : 'reserved', $event->fresh()->status);
        self::assertEquals($usageBefore,
            DB::table('ai_entitlement_usages')->where('enrollment_id', $enrollmentId)->first());
        // The poll only reads; the scheduled recovery presents the answer.
        $this->getJson('/api/v1/course-chat/turns/'.$requestId)
            ->assertOk()
            ->assertJsonPath('data.turn_status', CourseChatTurn::STREAMING);
        self::assertSame($settled ? 'completed' : 'reserved', $event->fresh()->status);
        $this->artisan('ai:recover-chat-turns')->assertSuccessful();
        foreach ([1, 2] as $poll) {
            $this->getJson('/api/v1/course-chat/turns/'.$requestId)
                ->assertOk()
                ->assertJsonPath('data.turn_status', CourseChatTurn::COMPLETED)
                ->assertJsonPath('data.message', $result['message'])
                ->assertJsonPath('data.unavailable', false);
        }
        $usage = DB::table('ai_entitlement_usages')->where('enrollment_id', $enrollmentId)->first();
        self::assertSame(1, (int) $usage->used_requests);
        self::assertSame(0, (int) $usage->reserved_requests);
        self::assertSame(120, (int) $usage->used_tokens);
        self::assertSame(0, (int) $usage->reserved_tokens);
        self::assertSame(0.015, (float) $usage->used_cost_usd);
        self::assertSame(0.0, (float) $usage->reserved_cost_usd);
        self::assertSame('completed', $event->fresh()->status);
        self::assertTrue((bool) data_get($event->fresh()->metadata, 'entitlement_delivered'));
        Http::assertNothingSent();
    }

    public function test_failed_course_chat_turn_cannot_be_reopened_or_rewritten_as_cancelled(): void
    {
        $user = $this->user();
        $course = $this->course();
        $requestId = '54989560-b545-4eb2-a8ea-a2f2fdc6a095';
        $turns = app(CourseChatTurnService::class);
        $turn = $turns->begin(
            $user->id,
            $course->id,
            null,
            null,
            $requestId,
            'محاولة انتهت قبل وصول العامل',
            'ar',
            'prompt-v1'
        );
        $turns->failBeforeDispatch($turn, 'chat_dispatch_failed');

        self::assertFalse($turns->markStreaming($turn->fresh()));
        self::assertFalse($turns->complete($turn->fresh(), 'رد متأخر'));
        self::assertSame('terminal', $turns->cancelForUser($user->id, $requestId));
        self::assertSame(CourseChatTurn::FAILED, $turn->fresh()->status);
        self::assertSame('chat_dispatch_failed', $turn->fresh()->error_code);
    }

    public function test_course_chat_poll_repairs_a_terminal_provider_event_immediately(): void
    {
        $user = $this->user();
        $course = $this->course();
        $order = $this->order($user, $course, Order::PAYMENT_METHOD_WALLET_COINS, 4000, 4000);
        $enrollmentId = DB::table('course_enrollments')->insertGetId([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'order_id' => $order->id,
            'is_active' => true,
            'access_granted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $requestId = 'de1480ea-4560-4eeb-9394-16d8526be593';
        $turns = app(CourseChatTurnService::class);
        $turn = $turns->begin(
            $user->id,
            $course->id,
            $enrollmentId,
            null,
            $requestId,
            'هل ستظل المحاولة معلقة؟',
            'ar',
            'prompt-v1'
        );
        $turns->markStreaming($turn);
        DB::table('ai_usage_events')->insert([
            'request_id' => $requestId,
            'enrollment_id' => $enrollmentId,
            'user_id' => $user->id,
            'course_id' => $course->id,
            'feature' => 'course_chat',
            'status' => 'failed',
            'metadata' => json_encode(['reason' => 'provider_unavailable'], JSON_THROW_ON_ERROR),
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $reconciled = $turns->reconcileTerminalUsage($turn->fresh());

        self::assertSame(CourseChatTurn::FAILED, $reconciled?->status);
        self::assertSame('ai_temporarily_unavailable', $reconciled?->error_code);
        self::assertNotNull($reconciled?->completed_at);
    }
}
