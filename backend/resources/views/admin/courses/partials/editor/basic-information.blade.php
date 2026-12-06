<div class="form-section" id="course-editor-details">
    @include('admin.courses.partials.publishing-area-issues', ['area' => 'details'])
    <h2 class="section-title">
        <div class="section-icon"><i class="fa fa-info-circle"></i></div>
        المعلومات الأساسية
    </h2>

    <div class="form-row">
        <div class="form-group-modern{{ isset($enableEnglish) && $enableEnglish ? '' : ' form-group-full' }}">
            <label for="name_ar" class="form-label-modern">
                <i class="fa fa-font label-icon"></i>
                اسم الكورس
                <span class="required-asterisk">*</span>
            </label>
            <input type="text" id="name_ar" name="name_ar" class="form-control-modern{{ $errors->has('name_ar') ? ' is-invalid' : '' }}" placeholder="أدخل اسم الكورس باللغة العربية" required value="{{ old('name_ar', $course->name_ar ?? '') }}">
            @if ($errors->has('name_ar'))
                <div class="invalid-feedback"><i class="fa fa-exclamation-circle"></i>{{ $errors->first('name_ar') }}</div>
            @endif
            <div class="form-help">اختر اسمًا واضحًا ومفهومًا للكورس</div>
        </div>

        @if(isset($enableEnglish) && $enableEnglish)
        <div class="form-group-modern">
            <label for="name_en" class="form-label-modern"><i class="fa fa-font label-icon"></i>اسم الكورس بالإنجليزية</label>
            <input type="text" id="name_en" name="name_en" class="form-control-modern{{ $errors->has('name_en') ? ' is-invalid' : '' }}" placeholder="Enter course name in English" value="{{ old('name_en', $course->name_en ?? '') }}">
            @if ($errors->has('name_en'))
                <div class="invalid-feedback"><i class="fa fa-exclamation-circle"></i>{{ $errors->first('name_en') }}</div>
            @endif
        </div>
        @endif
    </div>

    <div class="form-row">
        <div class="form-group-modern{{ isset($enableEnglish) && $enableEnglish ? '' : ' form-group-full' }}">
            <label for="description_ar" class="form-label-modern"><i class="fa fa-align-left label-icon"></i>وصف الكورس</label>
            <textarea id="description_ar" name="description_ar" class="form-control-modern{{ $errors->has('description_ar') ? ' is-invalid' : '' }}" placeholder="اكتب ما سيتعلمه الطالب" rows="4">{{ old('description_ar', $course->description_ar ?? '') }}</textarea>
            @if ($errors->has('description_ar'))
                <div class="invalid-feedback"><i class="fa fa-exclamation-circle"></i>{{ $errors->first('description_ar') }}</div>
            @endif
        </div>

        @if(isset($enableEnglish) && $enableEnglish)
        <div class="form-group-modern">
            <label for="description_en" class="form-label-modern"><i class="fa fa-align-left label-icon"></i>وصف الكورس بالإنجليزية</label>
            <textarea id="description_en" name="description_en" class="form-control-modern{{ $errors->has('description_en') ? ' is-invalid' : '' }}" placeholder="Write the course description" rows="4">{{ old('description_en', $course->description_en ?? '') }}</textarea>
            @if ($errors->has('description_en'))
                <div class="invalid-feedback"><i class="fa fa-exclamation-circle"></i>{{ $errors->first('description_en') }}</div>
            @endif
        </div>
        @endif
    </div>

    <div class="form-row">
        <div class="form-group-modern">
            <label for="search_keywords_ar" class="form-label-modern">كلمات البحث العربية</label>
            <textarea id="search_keywords_ar" name="search_keywords_ar" class="form-control-modern" placeholder="مرادفات وعبارات يبحث بها الطالب" rows="2" data-max-codepoints="{{ \App\Http\Requests\Admin\CourseRequest::SEARCH_KEYWORDS_MAX_LENGTH }}">{{ old('search_keywords_ar', $course->search_keywords_ar ?? '') }}</textarea>
            <div class="form-help">افصل الكلمات والعبارات بمسافة أو فاصلة</div>
        </div>
        <div class="form-group-modern">
            <label for="search_keywords_en" class="form-label-modern">كلمات البحث الإنجليزية</label>
            <textarea id="search_keywords_en" name="search_keywords_en" class="form-control-modern" rows="2" data-max-codepoints="{{ \App\Http\Requests\Admin\CourseRequest::SEARCH_KEYWORDS_MAX_LENGTH }}">{{ old('search_keywords_en', $course->search_keywords_en ?? '') }}</textarea>
        </div>
    </div>
</div>
