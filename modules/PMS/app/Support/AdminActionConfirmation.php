<?php

namespace App\Support;

use Illuminate\Http\Request;

class AdminActionConfirmation
{
    public static function validate(Request $request, string $field = 'admin_password'): void
    {
        if (! $request->user()?->isAdmin()) {
            return;
        }

        $request->validate([$field => ['required', 'string', 'current_password']], [
            $field.'.required' => 'Enter your administrator password to confirm this action.',
            $field.'.current_password' => 'Your administrator password is incorrect.',
        ]);
    }
}
