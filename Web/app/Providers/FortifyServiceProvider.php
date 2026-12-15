<?php

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Domain\Security\TwoFactorPolicy;
use App\Domain\Workforce\Usernames;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        // Se entra con correo o con usuario («Nombre Apellido») para quien no tiene correo.
        Fortify::authenticateUsing(function (Request $request): ?User {
            $user = Usernames::findUser((string) $request->input(Fortify::username()));

            return $user !== null && Hash::check((string) $request->input('password'), (string) $user->password) ? $user : null;
        });

        // Quien tiene un rol administrativo no puede desactivar su doble factor ya confirmado
        // (sí se permite limpiar una configuración que nunca se confirmó).
        $this->app->bind(DisableTwoFactorAuthentication::class, fn () => new class extends DisableTwoFactorAuthentication
        {
            public function __invoke($user)
            {
                if ($user instanceof User && $user->two_factor_confirmed_at !== null && app(TwoFactorPolicy::class)->requiredFor($user)) {
                    throw ValidationException::withMessages(['two_factor' => 'Tu rol requiere doble factor: no puede desactivarse.']);
                }
                parent::__invoke($user);
            }
        });
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/Login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/ResetPassword', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/TwoFactorChallenge'));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/ForgotPassword', [
            'status' => $request->session()->get('status'),
        ]));

    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('two-factor', fn (Request $request) => Limit::perMinute(5)->by((string) $request->session()->get('login.id')));

    }
}
