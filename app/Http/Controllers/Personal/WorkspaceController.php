<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use Inertia\Inertia;

/** The four workspace screens. Each page loads its own data from the workspace API. */
class WorkspaceController extends Controller
{
    public function calendar()
    {
        return Inertia::render('Personal/Calendar');
    }

    public function tasks()
    {
        return Inertia::render('Personal/Tasks');
    }

    public function contacts()
    {
        return Inertia::render('Personal/Contacts');
    }

    public function pipelines()
    {
        return Inertia::render('Personal/Pipelines');
    }

    public function devices()
    {
        return Inertia::render('Personal/Devices');
    }

    public function texts()
    {
        return Inertia::render('Personal/Texts');
    }

    public function phone()
    {
        return Inertia::render('Personal/Phone');
    }

    public function receptionist()
    {
        return Inertia::render('Personal/Receptionist');
    }

    public function jarvis()
    {
        return Inertia::render('Personal/Jarvis');
    }

    public function questions()
    {
        return Inertia::render('Personal/Questions');
    }

    public function notes()
    {
        return Inertia::render('Personal/Notes');
    }

    public function inbox()
    {
        return Inertia::render('Personal/Inbox');
    }
}
