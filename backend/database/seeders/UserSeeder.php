<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Početni nalozi.
 *
 * Lozinke zaposlenih se NE pišu u kod: čitaju se iz SEED_ADMIN_LOZINKA i
 * SEED_BIBLIOTEKAR_LOZINKA. Samo u lokalnom razvoju i testovima važi poznata
 * demo lozinka; van njih se nalog bez zadate lozinke ne pravi.
 *
 * Postojeći nalog se nikada ne menja (firstOrCreate) — seeder se na serveru
 * može pokretati pri svakom startu, pa bi inače vraćao staru lozinku.
 */
class UserSeeder extends Seeder
{
    private const DEMO_LOZINKA = 'demo1234';

    public function run(): void
    {
        $razvoj = app()->environment(['local', 'testing']);

        $zaposleni = [
            ['admin@example.com', 'Admin', 'Demo', 'admin'],
            ['admin2@example.com', 'Admin', 'Demo Dva', 'admin'],
            ['radmila.zorkic@example.com', 'Radmila', 'Zorkić', 'bibliotekar'],
        ];

        foreach ($zaposleni as [$email, $ime, $prezime, $uloga]) {
            $lozinka = config("nalozi.{$uloga}") ?: ($razvoj ? self::DEMO_LOZINKA : null);

            if (!$lozinka) {
                if (!User::where('email', $email)->exists()) {
                    $this->command?->warn("Nalog {$email} nije napravljen: lozinka nije zadata u okruženju.");
                }
                continue;
            }

            User::firstOrCreate(['email' => $email], [
                'ime'      => $ime,
                'prezime'  => $prezime,
                'password' => Hash::make($lozinka),
                'role'     => $uloga,
            ]);
        }

        if (!$razvoj) {
            return;
        }

        // Izmišljeni članovi — samo za lokalni razvoj.
        foreach ([
            ['CLAN-001', 'Jovana', 'Jovanović', 'jovana@example.com'],
            ['CLAN-002', 'Stefan', 'Stefanović', 'stefan@example.com'],
        ] as [$karta, $ime, $prezime, $email]) {
            User::firstOrCreate(['broj_clanske_karte' => $karta], [
                'ime'      => $ime,
                'prezime'  => $prezime,
                'email'    => $email,
                'password' => Hash::make(self::DEMO_LOZINKA),
                'role'     => 'clan',
                'telefon'  => '+381600000000',
                'adresa'   => 'Primer ulica 1, Niš',
            ]);
        }
    }
}
