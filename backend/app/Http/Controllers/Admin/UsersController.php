<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Resources\StudentResource;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StudentIndexRequest;
use App\Models\User;
use App\Services\AdminStudentReadService;
use App\Support\CsvCell;
use App\Support\CsvDownload;
use Illuminate\Http\RedirectResponse;
use League\Csv\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

class UsersController extends Controller
{
    public function index(StudentIndexRequest $request): RedirectResponse
    {
        return redirect()->to(StudentResource::listUrl($request->validated(), max(1, $request->integer('page', 1))));
    }

    /** Streamed CSV of the current list filters (UTF-8 BOM so Excel reads Arabic). */
    public function export(StudentIndexRequest $request, AdminStudentReadService $students): StreamedResponse
    {
        $filters = $request->validated();

        $filename = 'students-'.now()->format('Ymd-His').'.csv';

        return CsvDownload::bounded($filename, function (Writer $csv) use ($students, $filters): bool {
            $csv->insertOne(['student_id', 'name', 'email', 'phone', 'active', 'marketing_opt_in', 'created_at']);

            return $students->eachForExport($filters, function (User $user) use ($csv): void {
                $csv->insertOne(CsvCell::row([
                    $user->id,
                    $user->name ?: ($user->name_ar ?: $user->name_en),
                    $user->email,
                    $user->phone,
                    $user->active ? 1 : 0,
                    $user->marketing_notifications_enabled ? 1 : 0,
                    $user->created_at?->toIso8601String(),
                ]));
            });
        });
    }

    public function create(): RedirectResponse
    {
        return redirect()->to(StudentResource::getUrl('create'));
    }

    public function show(User $user): RedirectResponse
    {
        $this->assertStudent($user);

        return redirect()->to(StudentResource::getUrl('view', ['record' => $user->id]));
    }

    public function edit(User $user): RedirectResponse
    {
        $this->assertStudent($user);

        return redirect()->to(StudentResource::getUrl('edit', ['record' => $user->id]));
    }

    private function assertStudent(User $user): void
    {
        abort_unless(strtolower(trim((string) $user->role)) === 'client', 404);
    }
}
