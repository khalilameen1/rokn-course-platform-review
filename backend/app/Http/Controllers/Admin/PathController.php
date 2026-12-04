<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Resources\PathResource;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PathIndexRequest;
use App\Http\Requests\Admin\PathProfileRequest;
use App\Models\Path;
use App\Services\AdminAuthoringCreateIntentService;
use App\Services\AdminPathAuthoringService;
use Illuminate\Http\RedirectResponse;

/** PathResource owns the Filament screens reached through these dashboard routes. */
class PathController extends Controller
{
    public function __construct(
        private readonly AdminPathAuthoringService $authoring
    ) {}

    /** @return RedirectResponse */
    public function index(PathIndexRequest $request)
    {
        return redirect(PathResource::getUrl('index', ['search' => $request->validated('search', '')]));
    }

    /** @return RedirectResponse */
    public function create()
    {
        return redirect(PathResource::getUrl('create'));
    }

    /** @return RedirectResponse */
    public function store(PathProfileRequest $request, AdminAuthoringCreateIntentService $createIntents)
    {
        $validated = $request->validated();

        $this->authoring->create($validated, function (Path $path) use ($request, $createIntents): void {
            $createIntents->completeRedirect($request, route('admin.paths.index'), 302, Path::class, $path->id);
        });

        return redirect()->route('admin.paths.index')->with('success', 'تم إضافة المسار بنجاح');
    }

    /**
     * @param  int  $id
     * @return RedirectResponse
     */
    public function edit($id)
    {
        return redirect(PathResource::getUrl('edit', ['record' => $id]));
    }

    /**
     * @param  int  $id
     * @return RedirectResponse
     */
    public function update(PathProfileRequest $request, $id)
    {
        $validated = $request->validated();

        $this->authoring->update((int) $id, $validated, (string) $validated['editor_version']);

        return redirect()->route('admin.paths.index')->with('success', 'تم تعديل المسار بنجاح');
    }

    /**
     * @param  int  $id
     * @return RedirectResponse
     */
    public function destroy($id)
    {
        if (! $this->authoring->deleteIfUnused((int) $id)) {
            return redirect()->route('admin.paths.index')
                ->with('error', 'انقل الكورسات إلى مسار آخر قبل حذف هذا المسار');
        }

        return redirect()->route('admin.paths.index')->with('success', 'تم حذف المسار بنجاح');
    }
}
