<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            ZanroviSeeder::class,
            UserSeeder::class,
        ]);

        // Demo knjige samo u lokalnom razvoju — na serveru bi se pri svakom
        // pokretanju vraćale u pravi katalog i posle brisanja.
        if (app()->environment(['local', 'testing'])) {
            $this->call(KnjigaSeeder::class);
        }
    }
}