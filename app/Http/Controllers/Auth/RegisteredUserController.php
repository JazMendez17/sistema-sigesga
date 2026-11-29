<?php

// Controlador de registro de nuevos usuarios

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\Empresa;
use App\Models\Usuario;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RegisteredUserController extends Controller
{
    // Muestra el formulario de registro
    public function create(): Response
    {
        return Inertia::render('Auth/Register');
    }

    // Registra un nuevo usuario en el sistema
    public function store(Request $request): RedirectResponse
    {
        $this->ensureRegistrationIsNotRateLimited($request);

        $request->merge([
            'name' => is_string($request->name) ? trim(strip_tags($request->name)) : $request->name,
            'email' => is_string($request->email) ? trim(strip_tags($request->email)) : $request->email,
        ]);

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|lowercase|email:rfc|max:254|unique:'.Usuario::class,
            'password' => ['required', 'confirmed', Rules\Password::min(8)->letters()->mixedCase()->numbers()->symbols()],
        ], [
            'email.unique' => 'No se pudo completar el registro.',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
        ]);

        $empresaId = Empresa::query()->orderBy('id')->value('id');
        if (!$empresaId) {
            throw ValidationException::withMessages([
                'email' => 'El sistema aún no tiene una empresa configurada.',
            ]);
        }

        RateLimiter::hit($this->registrationThrottleKey($request), 3600);

        $user = Usuario::create([
            'empresa_id' => $empresaId,
            'name' => $request->name,
            'email' => $request->email,
            'password' => $request->password,
            'rol' => 'cliente',
        ]);

        Cliente::firstOrCreate(
            ['empresa_id' => $empresaId, 'usuario_id' => $user->id],
            [
                'nombre' => $user->name,
                'email' => $user->email,
                'telefono' => $user->telefono,
                'tipo_cliente' => 'persona_fisica',
                'nacionalidad' => 'Mexicana',
            ]
        );

        event(new Registered($user));

        Auth::login($user);

        return redirect(route('panel.dashboard', absolute: false));
    }

    // Verifica que no se exceda el límite de intentos de registro
    protected function ensureRegistrationIsNotRateLimited(Request $request): void
    {
        $key = $this->registrationThrottleKey($request);

        if (RateLimiter::tooManyAttempts($key, 3)) {
            $seconds = RateLimiter::availableIn($key);
            throw ValidationException::withMessages([
                'email' => "Demasiados intentos de registro. Intenta de nuevo en {$seconds} segundos.",
            ]);
        }
    }

    // Genera la clave de limitación por IP
    protected function registrationThrottleKey(Request $request): string
    {
        return 'register:' . $request->ip();
    }
}
