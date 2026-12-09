<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Resources\PathResource;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PathIndexRequest;
use Illuminate\Http\RedirectResponse;

/** PathResource owns the Filament screens reached through these dashboard routes. */
class PathController extends Controller
{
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

    /**
     * @param  int  $id
     * @return RedirectResponse
     */
    public function edit($id)
    {
        return redirect(PathResource::getUrl('edit', ['record' => $id]));
    }
}
