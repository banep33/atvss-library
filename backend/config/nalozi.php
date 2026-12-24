<?php

/*
| Lozinke početnih naloga (UserSeeder), po ulozi. Prazno = van lokalnog razvoja
| se nalog ne pravi. Na serveru se zadaju u okruženju, nikad u kodu.
*/
return [
    'admin'       => env('SEED_ADMIN_LOZINKA'),
    'bibliotekar' => env('SEED_BIBLIOTEKAR_LOZINKA'),
];
