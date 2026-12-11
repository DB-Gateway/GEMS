<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Support\AdminActionConfirmation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class ProfileController extends Controller
{
    public function edit()
    {
        return view('profile.edit');
    }

    public function update(Request $request)
    {
        AdminActionConfirmation::validate($request, 'current_password');
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'designation' => ['nullable', 'string', 'max:255'],
            'current_password' => ['nullable', 'required_with:password', 'current_password'],
            'password' => ['nullable', 'confirmed', 'min:8'],
        ]);

        $user = $request->user();
        $user->name = $validated['name'];
        $user->designation = $validated['designation'] ?? null;
        if (! empty($validated['password'])) {
            $user->password = Hash::make($validated['password']);
        }
        $user->save();

        AuditLog::record('profile_updated', $user->name.' updated their profile.', $user);

        if ($request->expectsJson()) {
            $request->session()->flash('status', 'Profile updated successfully.');

            return response()->json(['success' => true, 'redirect' => route('profile.edit')]);
        }

        return back()->with('status', 'Profile updated successfully.');
    }
}
