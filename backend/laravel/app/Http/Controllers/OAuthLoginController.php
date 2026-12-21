<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class OAuthLoginController extends Controller
{
    public function show(): View
    {
        return view('oauth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credenciales = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $usuario = User::with('role')->where('email', $credenciales['email'])->first();

        if (! $usuario || ! Hash::check($credenciales['password'], (string) $usuario->password)) {
            return back()
                ->withInput($request->only('email'))
                ->withErrors(['email' => 'Email o contraseña incorrectos.']);
        }

        if (! $usuario->isAdmin()) {
            return back()
                ->withInput($request->only('email'))
                ->withErrors(['email' => 'Solo los administradores pueden autorizar el acceso MCP.']);
        }

        Auth::guard('web')->login($usuario);
        $request->session()->regenerate();

        return redirect()->intended('/oauth/login');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
