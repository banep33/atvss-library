<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        // Admini
        User::updateOrCreate(['email' => 'admin@example.com'], [
            'ime'      => 'Admin',
            'prezime'  => 'Demo',
            'password' => Hash::make('demo1234'),
            'role'     => 'admin',
            'telefon'  => '+381600000000',
            'adresa'   => 'Primer ulica 1, Niš',
        ]);

        User::updateOrCreate(['email' => 'admin2@example.com'], [
            'ime'      => 'Admin',
            'prezime'  => 'Demo Dva',
            'password' => Hash::make('demo1234'),
            'role'     => 'admin',
            'telefon'  => '+381600000000',
            'adresa'   => 'Primer ulica 1, Niš',
        ]);

        // Bibliotekar 
        User::updateOrCreate(['email' => 'radmila.zorkic@example.com'], [
            'ime'      => 'Radmila',
            'prezime'  => 'Zorkić',
            'password' => Hash::make('demo1234'),
            'role'     => 'bibliotekar',
            'telefon'  => '+381600000000',
            'adresa'   => 'Primer ulica 1, Niš',
        ]);

        // Članovi
        User::firstOrCreate(['broj_clanske_karte' => 'CLAN-001'], [
            'ime'               => 'Jovana',
            'prezime'           => 'Jovanović',
            'email'             => 'jovana@example.com',
            'password'          => Hash::make('demo1234'),
            'role'              => 'clan',
            'telefon'           => '+381611234567',
            'adresa'            => 'Vojvode Tankosića 5, Niš',
        ]);

        User::firstOrCreate(['broj_clanske_karte' => 'CLAN-002'], [
            'ime'               => 'Stefan',
            'prezime'           => 'Stefanović',
            'email'             => 'stefan@example.com',
            'password'          => Hash::make('demo1234'),
            'role'              => 'clan',
            'telefon'           => '+381621234567',
            'adresa'            => 'Obrenovićeva 20, Niš',
        ]);
    }
}