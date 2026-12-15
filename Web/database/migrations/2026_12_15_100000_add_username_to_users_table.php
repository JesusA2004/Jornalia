<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Acceso sin correo: usuario «Primer nombre Primer apellido» y correo opcional.
 * Se asigna usuario a las cuentas ya vinculadas a un expediente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('username', 120)->nullable()->unique()->after('name');
            $table->string('email')->nullable()->change();
        });

        $taken = [];
        $rows = DB::table('users')
            ->join('employees', 'employees.user_id', '=', 'users.id')
            ->whereNull('users.username')
            ->orderBy('users.id')
            ->get(['users.id', 'employees.first_name', 'employees.last_name', 'employees.second_last_name']);

        foreach ($rows as $row) {
            $first = Str::of((string) $row->first_name)->squish()->explode(' ')->first() ?: 'Colaborador';
            $last = Str::of((string) $row->last_name)->squish()->explode(' ')->first() ?: '';
            $base = trim(Str::title(Str::lower($first.' '.$last)));
            $second = Str::of((string) $row->second_last_name)->squish()->substr(0, 1)->upper()->toString();

            $candidates = [$base];
            if ($second !== '') {
                $candidates[] = $base.' '.$second;
            }
            for ($n = 2; $n < 500; $n++) {
                $candidates[] = $base.' '.$n;
            }
            foreach ($candidates as $candidate) {
                $key = Str::lower(Str::ascii($candidate));
                if (! isset($taken[$key]) && ! DB::table('users')->where('username', $candidate)->exists()) {
                    $taken[$key] = true;
                    DB::table('users')->where('id', $row->id)->update(['username' => $candidate]);
                    break;
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['username']);
            $table->dropColumn('username');
        });
    }
};
