<?php

namespace App\Domain\Workforce;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Usuario de acceso para quien no tiene correo: «Primer nombre Primer apellido».
 * La comparación en la base es sin distinguir mayúsculas ni acentos (colación unicode_ci).
 */
final class Usernames
{
    /** Normaliza lo que la persona escribe al entrar: espacios simples y sin bordes. */
    public static function normalize(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    /** ¿Lo escrito es un correo o un usuario? */
    public static function isEmail(string $login): bool
    {
        return str_contains($login, '@');
    }

    public static function findUser(string $login): ?User
    {
        $login = self::normalize($login);
        if ($login === '') {
            return null;
        }

        return self::isEmail($login)
            ? User::query()->where('email', Str::lower($login))->first()
            : User::query()->where('username', $login)->first();
    }

    /** Propuesta base: «Juan Pérez» (primer nombre y primer apellido, en formato título). */
    public static function baseFor(Employee $employee): string
    {
        $first = Str::of((string) $employee->first_name)->squish()->explode(' ')->first() ?: 'Colaborador';
        $last = Str::of((string) $employee->last_name)->squish()->explode(' ')->first() ?: '';

        return self::normalize(Str::title(Str::lower($first.' '.$last)));
    }

    /** Usuario libre para el expediente; si ya existe, agrega la inicial del segundo apellido y luego un número. */
    public static function uniqueFor(Employee $employee, ?int $ignoreUserId = null): string
    {
        $base = self::baseFor($employee);
        $candidates = [$base];
        $second = Str::of((string) $employee->second_last_name)->squish()->substr(0, 1)->upper()->toString();
        if ($second !== '') {
            $candidates[] = $base.' '.$second;
        }
        foreach ($candidates as $candidate) {
            if (! self::taken($candidate, $ignoreUserId)) {
                return $candidate;
            }
        }
        for ($n = 2; ; $n++) {
            $candidate = $base.' '.$n;
            if (! self::taken($candidate, $ignoreUserId)) {
                return $candidate;
            }
        }
    }

    private static function taken(string $username, ?int $ignoreUserId): bool
    {
        return User::query()->where('username', $username)
            ->when($ignoreUserId !== null, fn ($q) => $q->whereKeyNot($ignoreUserId))
            ->exists();
    }
}
