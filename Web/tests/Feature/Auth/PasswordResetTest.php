<?php

use App\Models\User;
use App\Notifications\SetPasswordNotification;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Features;

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::resetPasswords());
});

test('reset password link screen can be rendered', function () {
    $response = $this->get(route('password.request'));

    $response->assertOk();
});

test('reset password link can be requested', function () {
    Notification::fake();

    $user = User::factory()->withOrganization()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, SetPasswordNotification::class);
});

test('reset password screen can be rendered', function () {
    Notification::fake();

    $user = User::factory()->withOrganization()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, SetPasswordNotification::class, function ($notification) {
        $response = $this->get(route('password.reset', $notification->token));

        $response->assertOk();

        return true;
    });
});

test('password can be reset with valid token', function () {
    Notification::fake();

    $user = User::factory()->withOrganization()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, SetPasswordNotification::class, function ($notification) use ($user) {
        $response = $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'));

        return true;
    });
});

test('password cannot be reset with invalid token', function () {
    $user = User::factory()->withOrganization()->create();

    $response = $this->post(route('password.update'), [
        'token' => 'invalid-token',
        'email' => $user->email,
        'password' => 'newpassword123',
        'password_confirmation' => 'newpassword123',
    ]);

    $response->assertSessionHasErrors('email');
});

test('el correo de contraseña va en español, con el logo de Mr. Clock y el usuario', function () {
    $user = User::factory()->create(['name' => 'Jesús Arizmendi', 'username' => 'Jesús Arizmendi', 'last_login_at' => null]);

    $mail = (new SetPasswordNotification('token-de-prueba'))->locale('es')->toMail($user);
    $html = (string) $mail->render();

    expect($mail->subject)->toBe('Crea tu contraseña de Mr. Clock')
        ->and($html)->toContain('¡Hola, Jesús!')
        ->and($html)->toContain('Crear mi contraseña')
        ->and($html)->toContain('/brand/mrclock.png')
        ->and($html)->toContain('Jesús Arizmendi')
        ->and($html)->not->toContain('Reset Password')
        ->and($html)->not->toContain('Hello!');

    $user->forceFill(['last_login_at' => now()])->save();
    expect((new SetPasswordNotification('t'))->toMail($user->fresh())->subject)->toBe('Restablece tu contraseña de Mr. Clock');
});
