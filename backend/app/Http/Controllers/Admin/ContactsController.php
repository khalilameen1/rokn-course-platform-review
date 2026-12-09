<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Filament\Resources\ContactResource;
use App\Http\Controllers\Controller;
use App\Models\Contact;
use Illuminate\Http\RedirectResponse;

class ContactsController extends Controller
{
    public function index(): RedirectResponse
    {
        return redirect(ContactResource::getUrl());
    }

    public function show(Contact $contact): RedirectResponse
    {
        return redirect(ContactResource::getUrl('view', ['record' => $contact->id]));
    }
}
