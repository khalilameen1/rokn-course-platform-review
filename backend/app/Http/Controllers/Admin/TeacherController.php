<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Resources\TeacherResource;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\TeacherIndexRequest;
use App\Services\AdminTeacherReadService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class TeacherController extends Controller
{
    public function __construct(
        private readonly AdminTeacherReadService $teachers
    ) {}

    public function index(TeacherIndexRequest $request): RedirectResponse
    {
        return redirect(TeacherResource::getUrl('index', ['search' => $request->validated('search', '')]));
    }

    public function create(Request $request): RedirectResponse
    {
        return redirect(TeacherResource::getUrl('create'));
    }

    public function show(Request $request, $id): RedirectResponse
    {
        return redirect(TeacherResource::getUrl('view', ['record' => $this->teachers->existingTeacherId((int) $id)]));
    }

    public function edit(Request $request, $id): RedirectResponse
    {
        return redirect(TeacherResource::getUrl('edit', ['record' => $id]));
    }
}
