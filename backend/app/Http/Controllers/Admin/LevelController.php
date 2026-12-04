<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Resources\LevelResource;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\LevelProfileRequest;
use App\Models\Level;
use App\Services\AdminAuthoringCreateIntentService;
use App\Services\AdminLevelAuthoringService;
use Illuminate\Http\RedirectResponse;

/** LevelResource owns the Filament screens reached through these dashboard routes. */
class LevelController extends Controller
{
    public function __construct(private readonly AdminLevelAuthoringService $authoring) {}

    /** @return RedirectResponse */
    public function index()
    {
        return redirect(LevelResource::getUrl());
    }

    /** @return RedirectResponse */
    public function create()
    {
        return redirect(LevelResource::getUrl('create'));
    }

    /** @return RedirectResponse */
    public function store(LevelProfileRequest $request, AdminAuthoringCreateIntentService $createIntents)
    {
        $validated = $request->validated();

        $this->authoring->create(
            $validated,
            (string) $validated['authoring_request_id'],
            $request->file('badge_image'),
            function (Level $level) use ($request, $createIntents): void {
                $createIntents->completeRedirect(
                    $request, route('admin.levels.index'), 302, Level::class, $level->id
                );
            }
        );

        return redirect()->route('admin.levels.index')
            ->with('success', 'تم إضافة المستوى بنجاح');
    }

    /** @return RedirectResponse */
    public function edit(Level $level)
    {
        return redirect(LevelResource::getUrl('edit', ['record' => $level->id]));
    }

    /** @return RedirectResponse */
    public function update(LevelProfileRequest $request, Level $level)
    {
        $validated = $request->validated();

        $this->authoring->update(
            (int) $level->id, $validated, (string) $validated['editor_version'], $request->file('badge_image')
        );

        return redirect()->route('admin.levels.index')
            ->with('success', 'تم تحديث المستوى بنجاح');
    }

    /** @return RedirectResponse */
    public function destroy(Level $level)
    {
        if (! $this->authoring->deleteIfUnused((int) $level->id)) {
            return redirect()->route('admin.levels.index')
                ->with('error', 'لا يمكن حذف مستوى مرتبط بكورسات أو طلاب');
        }

        return redirect()->route('admin.levels.index')
            ->with('success', 'تم حذف المستوى بنجاح');
    }
}
