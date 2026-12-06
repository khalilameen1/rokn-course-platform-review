            @php
                $classificationSelectionWasSubmitted = old('classification_ids_present') !== null;
                $selectedClassificationIds = collect($classificationSelectionWasSubmitted
                    ? old('classification_ids', [])
                    : $course->classifications->modelKeys())
                    ->map(fn ($id) => (string) $id)
                    ->all();
                $teacherSelectionWasSubmitted = old('teacher_ids_present') !== null;
                $selectedTeacherIds = collect($teacherSelectionWasSubmitted
                    ? old('teacher_ids', [])
                    : $course->teachers->modelKeys())
                    ->map(fn ($id) => (string) $id)
                    ->all();
                $selectedLevelId = (string) old('level_id', $course->level_id ?? '');
                $selectedPathId = (string) old('path_id', $course->path_id ?? '');
            @endphp
            <!-- Course Settings Section -->
            <div class="form-section" id="course-editor-settings">
                @include('admin.courses.partials.publishing-area-issues', ['area' => 'settings'])
                <h2 class="section-title">
                    <div class="section-icon">
                        <i class="fa fa-cog"></i>
                    </div>

                    إعدادات الكورس
                </h2>

                <div class="form-row">

                    <div class="form-group-modern">
                        <label for="classification_ids" class="form-label-modern">
                            <i class="fa fa-tags label-icon"></i>
                            التصنيفات
                        </label>
                        <input type="hidden" name="classification_ids_present" value="1">
                        <select name="classification_ids[]" id="classification_ids" class="form-control-modern select2" multiple>
                            @foreach($classifications as $classification)
                                <option value="{{ $classification->id }}" {{ in_array((string) $classification->id, $selectedClassificationIds, true) ? 'selected' : '' }}>
                                    {{ $classification->name_ar }}
                                </option>
                            @endforeach
                        </select>
                        <div class="form-help">اختر التصنيفات المناسبة للكورس</div>
                    </div>

                    <div class="form-group-modern">
                        <label for="level_id" class="form-label-modern">
                            <i class="fa fa-signal label-icon"></i>
                            مستوى الكورس
                        </label>
                        <select name="level_id" id="level_id" class="form-control-modern select2">
                            <option value="">اختر المستوى...</option>
                            @foreach($levels as $level)
                                <option value="{{ $level->id }}" {{ $selectedLevelId === (string) $level->id ? 'selected' : '' }}>
                                    {{ $level->name_ar }} ({{ $level->name_en }})
                                </option>
                            @endforeach
                        </select>
                        <div class="form-help">حدد مستوى صعوبة الكورس</div>
                    </div>

                    <div class="form-group-modern">
                        <label for="path_id" class="form-label-modern">
                            <i class="fa fa-road label-icon"></i>
                            المسار (Path)
                        </label>
                        <select name="path_id" id="path_id" class="form-control-modern select2">
                            <option value="">لا يوجد مسار</option>
                            @foreach($paths as $path)
                                <option value="{{ $path->id }}" {{ $selectedPathId === (string) $path->id ? 'selected' : '' }}>
                                    {{ $path->title_ar }} ({{ $path->title_en }})
                                </option>
                            @endforeach
                        </select>
                        <div class="form-help">اختر المسار الذي يتبع له هذا الكورس</div>
                    </div>
                </div>

                <div class="form-section">
                    <h2 class="section-title">
                        <div class="section-icon"><i class="fa fa-paperclip"></i></div>
                        تنبيه اكتشاف المرفقات أثناء المشاهدة
                    </h2>
                    <div class="form-help course-editor__section-help">يستخدم نفس الملفات وزر التنزيل الذي يراه الطالب.</div>
                    <input type="hidden" name="attachment_prompt_enabled" value="0">
                    <label class="course-editor__inline-check course-editor__inline-check--spaced">
                        <input type="checkbox" name="attachment_prompt_enabled" value="1" {{ old('attachment_prompt_enabled', $course->attachment_prompt_enabled ?? true) ? 'checked' : '' }}>
                        إظهار التنبيه داخل المشاهدة
                    </label>
                    <div class="form-row">
                        <div class="form-group-modern">
                            <label class="form-label-modern">يظهر بعد كم ثانية؟</label>
                            <input class="form-control-modern" type="number" min="0" max="3600" name="attachment_prompt_at_seconds" value="{{ old('attachment_prompt_at_seconds', $course->attachment_prompt_at_seconds ?? config('course_attachments.prompt.at_seconds')) }}">
                        </div>
                        <div class="form-group-modern">
                            <label class="form-label-modern">عنوان النافذة</label>
                            <input class="form-control-modern" type="text" data-max-codepoints="{{ \App\Http\Requests\Admin\CourseRequest::ATTACHMENT_TITLE_MAX_LENGTH }}" name="attachment_prompt_title" value="{{ old('attachment_prompt_title', $course->attachment_prompt_title ?: config('learner_contracts.attachment_prompt_copy.title')) }}">
                        </div>
                    </div>
                    <div class="form-group-modern">
                        <label class="form-label-modern">التكرار</label>
                        <select class="form-control-modern" name="attachment_prompt_frequency">
                            @foreach((array) config('course_attachments.prompt.frequencies', []) as $frequency => $label)
                                <option value="{{ $frequency }}" {{ old('attachment_prompt_frequency', $course->attachment_prompt_frequency ?: config('course_attachments.prompt.default_frequency')) === $frequency ? 'selected' : '' }}>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group-modern">
                        <label class="form-label-modern">نص النافذة</label>
                        <textarea class="form-control-modern" rows="3" data-max-codepoints="{{ \App\Http\Requests\Admin\CourseRequest::ATTACHMENT_BODY_MAX_LENGTH }}" name="attachment_prompt_body">{{ old('attachment_prompt_body', $course->attachment_prompt_body ?: config('learner_contracts.attachment_prompt_copy.body')) }}</textarea>
                    </div>
                    <div class="form-group-modern">
                        <label class="form-label-modern">نص زر الفتح</label>
                        <input class="form-control-modern" type="text" data-max-codepoints="{{ \App\Http\Requests\Admin\CourseRequest::ATTACHMENT_BUTTON_MAX_LENGTH }}" name="attachment_prompt_button_text" value="{{ old('attachment_prompt_button_text', $course->attachment_prompt_button_text ?: config('learner_contracts.attachment_prompt_copy.button_text')) }}">
                    </div>
                </div>
                    <div class="form-group-modern">
                        <label class="form-label-modern">سياسة الشارة المهنية</label>
                        <input type="hidden" name="awards_badge" value="0">
                        <label class="course-editor__inline-check course-editor__inline-check--spaced">
                            <input type="checkbox" name="awards_badge" value="1" {{ old('awards_badge', $course->awards_badge) ? 'checked' : '' }}>
                            يمنح هذا الكورس شارة مهنية
                        </label>
                        <select name="badge_track" class="form-control-modern">
                            <option value="">بدون شارة (الديني واللغات وغيرهما)</option>
                            @foreach (\App\Models\Course::BADGE_TRACKS as $track => $label)
                                <option value="{{ $track }}" @selected(old('badge_track', $course->badge_track) === $track)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <div class="form-help">لن تُمنح الشارة إلا عند تفعيل الخيار واختيار مسار للشارة.</div>
                    </div>

                    @include('admin.courses.partials.certificate-text-template')

                    <div class="form-group-modern">
                        <label for="teacher_ids" class="form-label-modern">
                            <i class="fa fa-user-tie label-icon"></i>
                            المعلمون
                        </label>
                        <input type="hidden" name="teacher_ids_present" value="1">
                        <select name="teacher_ids[]" id="teacher_ids" class="form-control-modern select2" multiple>
                            @foreach($teachers as $teacher)
                                <option value="{{ $teacher->id }}" {{ in_array((string) $teacher->id, $selectedTeacherIds, true) ? 'selected' : '' }}>
                                    {{ $teacher->name }}
                                </option>
                            @endforeach
                        </select>
                        <div class="form-help">يمكنك اختيار أكثر من معلم للإشراف على الكورس</div>
                    </div>
                </div>

                @if($canManageHero)
                <div class="form-row">
                    <div class="form-group-modern">
                        <label class="checkbox-item {{ $mainCourseDefault ? 'selected' : '' }}" for="is_main_course">
                            <div class="custom-checkbox">
                                <i class="fa fa-check{{ $mainCourseDefault ? '' : ' course-editor__check-icon--hidden' }}"></i>
                            </div>
                            <div>
                                <div class="course-editor__option-title">كورس رئيسي</div>
                                <div class="course-editor__option-description">يظهر كبطل الصفحة الوحيد. اختياره يستبدل الكورس الرئيسي السابق تلقائيًا.</div>
                            </div>
                            <input type="hidden" id="is_main_course_fallback" name="is_main_course" value="0">
                            <input type="checkbox" id="is_main_course" name="is_main_course" class="course-editor__native-checkbox" value="1" @checked(old('is_main_course', $mainCourseDefault))>
                        </label>
                    </div>
                </div>
                @endif

                {{-- The update route owns both operations. The clicked submit
                     button supplies the one explicit intent; publication is no
                     longer hidden inside an inverted draft checkbox. --}}
                <div class="form-row">
                    <div class="form-group-modern">
                        <label class="checkbox-item {{ $catalogVisibilityDefault ? 'selected' : '' }}" for="is_catalog_visible">
                            <div class="custom-checkbox">
                                <i class="fa fa-check{{ $catalogVisibilityDefault ? '' : ' course-editor__check-icon--hidden' }}"></i>
                            </div>
                            <div>
                                <div class="course-editor__option-title">
                                    إظهار الكورس في التطبيق والبحث
                                </div>
                                <div class="course-editor__option-description">
                                    {{ $hasPublishedRevision
                                        ? 'إخفاؤه يمنع الاشتراكات الجديدة مع بقاء الدراسة والترقية للطلاب المسجلين'
                                        : 'قبل النشر تظهر بطاقة قريبًا بعد اكتمال بياناتها وبعد النشر يظهر الكورس للطلاب' }}
                                </div>
                            </div>
                            <input type="hidden" id="is_catalog_visible_fallback" name="is_catalog_visible" value="0">
                            <input type="checkbox" id="is_catalog_visible" name="is_catalog_visible" class="course-editor__native-checkbox" value="1" @checked(old('is_catalog_visible', $catalogVisibilityDefault))>
                        </label>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group-modern">
                        <label for="home_sort_order" class="form-label-modern">ترتيب الكورس داخل صفوف الرئيسية</label>
                        <input type="number" id="home_sort_order" name="home_sort_order" class="form-control-modern" min="0" max="10000" required value="{{ old('home_sort_order', $course->home_sort_order ?? 100) }}">
                        <div class="form-help">الرقم الأصغر يظهر أولًا داخل كل صف.</div>
                    </div>
                    <div class="form-group-modern">
                        <label for="catalog_badge_ar" class="form-label-modern">شارة البطاقة</label>
                        <input type="text" id="catalog_badge_ar" name="catalog_badge_ar" class="form-control-modern" placeholder="مثال مجاني أو جديد" data-max-codepoints="{{ \App\Http\Requests\Admin\CourseRequest::CATALOG_BADGE_MAX_LENGTH }}" value="{{ old('catalog_badge_ar', $course->catalog_badge_ar ?? '') }}">
                        <div class="form-help">اتركها فارغة إذا لم تكن لها قيمة حقيقية.</div>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group-modern">
                        <label for="catalog_badge_en" class="form-label-modern">شارة البطاقة بالإنجليزية</label>
                        <input type="text" id="catalog_badge_en" name="catalog_badge_en" class="form-control-modern" data-max-codepoints="{{ \App\Http\Requests\Admin\CourseRequest::CATALOG_BADGE_MAX_LENGTH }}" value="{{ old('catalog_badge_en', $course->catalog_badge_en ?? '') }}">
                    </div>
                    <div class="form-group-modern">
                        <label for="catalog_badge_tone" class="form-label-modern">لون الشارة</label>
                        <select id="catalog_badge_tone" name="catalog_badge_tone" class="form-control-modern">
                            @foreach (\App\Support\CourseBadge::TONES as $tone => $label)
                                <option value="{{ $tone }}" @selected(old('catalog_badge_tone', \App\Support\CourseBadge::tone($course->catalog_badge_tone)) === $tone)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
