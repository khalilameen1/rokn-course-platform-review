<div class="course-studio__layout">
    <div class="course-studio__canvas" aria-label="عرض وتحرير صفحة الكورس">
        @include('admin.courses.partials.show.course-overview')

        @include('admin.courses.partials.show.course-settings-panel')
        @include('admin.courses.partials.show.course-attachments-panel')

        @if($course->is_coming_soon)
            @include('admin.courses.partials.show.reel-upload-queue')
        @endif
        @livewire(\App\Livewire\CourseOutline::class, ['course' => $course], key('course-outline-'.$course->id))
    </div>

    <aside class="course-studio__rail studio-authoring-control" aria-label="أدوات الكورس">
        @include('admin.courses.partials.show.course-readiness')
        @if($course->is_coming_soon)
        <section class="studio-rail-card">
            <h2>إدارة سريعة</h2>
            <button type="button" data-studio-course-open="details"><i class="fa fa-info-circle" aria-hidden="true"></i><span><strong>بيانات الكورس</strong><small>الغلاف والوصف والمحاضر والفئات</small></span><i class="fa fa-chevron-left" aria-hidden="true"></i></button>
            <a href="#courseOutlineTitle"><i class="fa fa-sitemap" aria-hidden="true"></i><span><strong>الوحدات والمقاطع</strong><small>الترتيب ونقل العناصر هنا</small></span><i class="fa fa-chevron-left" aria-hidden="true"></i></a>
            @if(app(\App\Auth\AdminPermissionMatrix::class)->allows(auth('web')->user(), 'admin.courses.pdfs.index', 'GET'))
            <button type="button" data-studio-attachments-open><i class="fa fa-paperclip" aria-hidden="true"></i><span><strong>المرفقات والملفات</strong><small>PDF والمواد القابلة للتحميل</small></span><i class="fa fa-chevron-left" aria-hidden="true"></i></button>
            @endif
        </section>
        @endif
        <p class="course-studio__hint"><i class="fa fa-lightbulb-o" aria-hidden="true"></i> {{ $course->is_coming_soon ? 'اسحب الوحدات والعناصر لترتيبها. الحفظ يتم بعد نجاح الطلب.' : 'اضغط بدء تعديل الكورس في بطاقة حالة الكورس قبل تغيير الوحدات أو المحتوى.' }}</p>
    </aside>
</div>
