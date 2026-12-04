<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;

/**
 * /admin has no login page of its own: it uses the app's login. This stands
 * in for the panel's login route so signed-out visitors end up there.
 */
class RedirectToLoginController extends Controller
{
    public function __invoke(): RedirectResponse
    {
        return redirect()->route('login');
    }
}
