<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;

class ForcePasswordController extends Controller
{
    public function edit()
    {
        return Inertia::render('Auth/ForcePassword');
    }

    public function update(Request $request)
    {
        $data = $request->validate(['password' => ['required', 'confirmed', Password::defaults()]]);
        $request->user()->update(['password' => $data['password'], 'must_change_password' => false]);

        return redirect()->route('dashboard')->with('success', 'Password changed. Welcome!');
    }
}
