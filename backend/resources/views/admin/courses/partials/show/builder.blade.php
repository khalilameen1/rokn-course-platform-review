<div class="course-studio__layout">
    <div class="course-studio__canvas" aria-label="عرض وتحرير صفحة الكورس">
        @include('admin.courses.partials.show.course-overview')

        @include('admin.courses.partials.show.course-settings-panel')
        @include('admin.courses.partials.show.course-attachments-panel')

        <section class="course-outline" aria-labelledby="courseOutlineTitle">
            <div class="course-outline__header">
                <div><span>خريطة التعلّم</span><h2 id="courseOutlineTitle">محتوى الكورس</h2><p>رتّب المقاطع داخل الوحدات وأضف مشروع عبور عند الحاجة.</p></div>
                @if($course->is_coming_soon)<button type="button" class="course-outline__add-module studio-authoring-control" data-inline-module-open><i class="fa fa-plus" aria-hidden="true"></i> وحدة جديدة</button>@endif
            </div>

            @if($course->is_coming_soon)@include('admin.courses.partials.show.reel-upload-queue')@endif

            @if($course->modules->isEmpty())
                <div class="course-outline__empty" id="studioEmptyCourse"><i class="fa fa-list-alt" aria-hidden="true"></i><h3>ابدأ بأول وحدة</h3><p>أنشئ وحدة، ثم أضف داخلها المقاطع ومشروع العبور عند الحاجة.</p>@if($course->is_coming_soon)<button type="button" class="studio-authoring-control" data-inline-module-open>إضافة أول وحدة</button>@endif</div>
                <div class="course-outline__modules" id="studioModulesList"></div>
            @else
                <div class="course-outline__modules" id="studioModulesList">
                    @foreach($authoringGraph['modules'] as $module)
                        @include('admin.courses.partials.show.module-row', ['module' => $module, 'position' => $loop->iteration, 'editable' => $course->is_coming_soon])
                    @endforeach
                </div>
            @endif

            @include('admin.courses.partials.show.inline-authoring')
        </section>
    </div>

    <aside class="course-studio__rail studio-authoring-control" aria-label="أدوات الكورس">
        @include('admin.courses.partials.show.course-readiness')
        @if($course->is_coming_soon)
        <section class="studio-rail-card">
            <h2>إدارة سريعة</h2>
            <button type="button" data-studio-course-open="details"><i class="fa fa-info-circle" aria-hidden="true"></i><span><strong>بيانات الكورس</strong><small>الغلاف والوصف والمحاضر والفئات</small></span><i class="fa fa-chevron-left" aria-hidden="true"></i></button>
            <a href="#courseOutlineTitle"><i class="fa fa-sitemap" aria-hidden="true"></i><span><strong>الوحدات والمقاطع</strong><small>الترتيب ونقل العناصر هنا</small></span><i class="fa fa-chevron-left" aria-hidden="true"></i></a>
            <button type="button" data-studio-attachments-open><i class="fa fa-paperclip" aria-hidden="true"></i><span><strong>المرفقات والملفات</strong><small>PDF والمواد القابلة للتحميل</small></span><i class="fa fa-chevron-left" aria-hidden="true"></i></button>
        </section>
        @endif
        <p class="course-studio__hint"><i class="fa fa-lightbulb-o" aria-hidden="true"></i> {{ $course->is_coming_soon ? 'اسحب الوحدات والعناصر لترتيبها. الحفظ يتم بعد نجاح الطلب.' : 'حوّل الكورس إلى مسودة من الإعدادات قبل تغيير وحداته أو محتواه.' }}</p>
    </aside>
</div>
