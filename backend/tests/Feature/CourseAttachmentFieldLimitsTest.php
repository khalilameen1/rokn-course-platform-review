<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Requests\Admin\CoursePdfRequest;
use App\Livewire\CourseAttachmentFields;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;
use Tests\TestCase;

final class CourseAttachmentFieldLimitsTest extends TestCase
{
    public function test_rendered_fields_and_request_follow_the_same_limits(): void
    {
        config(['course_attachments.title_length' => 21, 'course_attachments.description_length' => 37, 'course_attachments.external_url_length' => 100]);
        Livewire::test(CourseAttachmentFields::class)
            ->assertSeeHtml('maxlength="21"')->assertSeeHtml('data-max-codepoints="37"')->assertSeeHtml('maxlength="100"');
        $input = ['title' => str_repeat('س', 21), 'description' => str_repeat('س', 37),
            'source_type' => 'external', 'external_url' => 'https://example.org/'.str_repeat('a', 80),
            'authoring_version' => 1, 'authoring_request_id' => '00000000-0000-4000-8000-000000000001'];
        $request = CoursePdfRequest::create('/', 'POST', $input);
        self::assertFalse(Validator::make($input, $request->rules())->fails());
        foreach (['title' => 22, 'description' => 38, 'external_url' => 101] as $field => $length) {
            $invalid = $input;
            $invalid[$field] = $field === 'external_url'
                ? 'https://example.org/'.str_repeat('a', $length - 20) : str_repeat('س', $length);
            self::assertTrue(Validator::make($invalid, $request->rules())->errors()->has($field), $field);
        }
        $update = CoursePdfRequest::create('/', 'PATCH', ['authoring_version' => 1]);
        self::assertFalse(Validator::make($update->all(), $update->rules())->errors()->has('title'));
    }
}
