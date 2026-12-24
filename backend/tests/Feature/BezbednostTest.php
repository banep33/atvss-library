<?php

namespace Tests\Feature;

use App\Enums\PrimerakStatus;
use App\Enums\RezervacijaStatus;
use App\Models\Knjiga;
use App\Models\PrimerakKnjige;
use App\Models\Rezervacija;
use App\Models\User;
use App\Models\Zaduzivanje;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Regresioni testovi nalaza iz bezbednosne provere: svaki test izvodi konkretan
 * napad (ili pogrešan redosled radnji) i traži da ga aplikacija odbije.
 */
class BezbednostTest extends TestCase
{
    use RefreshDatabase;

    private const LINK = 'https://primer.example/tajna-eknjiga.pdf';

    private int $brojac = 0;

    /** Prijava kao drugi korisnik u ČISTOJ sesiji (AuthenticateSession pamti heš lozinke). */
    private function kao(User $korisnik): static
    {
        $this->flushSession();

        return $this->actingAs($korisnik);
    }

    private function korisnik(string $uloga = 'clan', array $polja = []): User
    {
        $n = ++$this->brojac;

        return User::create(array_merge([
            'ime' => 'Ime' . $n, 'prezime' => 'Prezime' . $n,
            'email' => "korisnik{$n}@example.com",
            'password' => Hash::make('demo1234'),
            'role' => $uloga,
            'broj_clanske_karte' => $uloga === 'clan' ? "CLAN-00{$n}" : null,
        ], $polja));
    }

    private function knjiga(array $polja = [], int $primeraka = 1): Knjiga
    {
        $n = ++$this->brojac;
        $knjiga = Knjiga::create(array_merge([
            'in_broj' => (string) $n, 'signatura' => (string) $n, 'datum' => '2026-01-01',
            'autor' => 'Autor', 'naziv_knjige' => 'Naslov ' . $n,
        ], $polja));

        for ($i = 0; $i < $primeraka; $i++) {
            PrimerakKnjige::create([
                'knjiga_id' => $knjiga->id, 'inventarski_broj' => $n * 100 + $i, 'status' => 'slobodna',
            ]);
        }

        return $knjiga;
    }

    private function rezervacija(User $clan, Knjiga $knjiga, RezervacijaStatus $status, bool $saPrimerkom = false): Rezervacija
    {
        $primerak = $saPrimerkom ? $knjiga->primerci()->first() : null;
        $primerak?->update(['status' => PrimerakStatus::Rezervisana]);

        return Rezervacija::create([
            'user_id' => $clan->id, 'knjiga_id' => $knjiga->id, 'status' => $status,
            'primerak_id' => $primerak?->id, 'datum_rezervacije' => now(),
        ]);
    }

    /* ── KONTROLA PRISTUPA ─────────────────────────────────────────────── */

    public function test_inventarna_knjiga_je_samo_za_bibliotekara_i_admina(): void
    {
        $this->get('/admin/inventarna-knjiga')->assertRedirect('/login');
        $this->kao($this->korisnik())->get('/admin/inventarna-knjiga')->assertRedirect('/');
        $this->kao($this->korisnik('bibliotekar'))->get('/admin/inventarna-knjiga')->assertOk();
        $this->kao($this->korisnik('admin'))->get('/admin/inventarna-knjiga')->assertOk();
    }

    /**
     * Prolazi kroz SVE registrovane rute, pa hvata i one koje se dodaju kasnije:
     * ništa pod /admin ne sme da bude dostupno gostu ni članu.
     */
    public function test_nijedna_admin_ruta_nije_dostupna_gostu_ni_clanu(): void
    {
        $clan = $this->korisnik();
        $provereno = 0;

        foreach (app('router')->getRoutes() as $ruta) {
            if (!preg_match('#^(api/)?admin(/|$)#', $ruta->uri())) {
                continue;
            }
            $putanja = '/' . preg_replace('/\{[^}]+\}/', '1', $ruta->uri());

            foreach (array_diff($ruta->methods(), ['HEAD']) as $metod) {
                $this->app['auth']->forgetGuards();
                $gost = $this->json($metod, $putanja);
                $this->assertSame(401, $gost->status(), "gost: {$metod} {$putanja}");

                $odgovor = $this->kao($clan)->json($metod, $putanja);
                $this->assertSame(403, $odgovor->status(), "član: {$metod} {$putanja}");
                $provereno++;
            }
        }

        $this->assertGreaterThan(10, $provereno);
    }

    /** Sve što menja podatke mora da odbije gosta (osim prijave, odjave i asistenta). */
    public function test_gost_ne_moze_nista_da_menja(): void
    {
        foreach (app('router')->getRoutes() as $ruta) {
            $metodi = array_intersect($ruta->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']);
            if (!$metodi || preg_match('#^(login|logout|api/ai/(guest|eval)/|storage/)#', $ruta->uri())) {
                continue;
            }
            $putanja = '/' . preg_replace('/\{[^}]+\}/', '1', $ruta->uri());

            foreach ($metodi as $metod) {
                $this->assertSame(401, $this->json($metod, $putanja)->status(), "{$metod} {$putanja}");
            }
        }
    }

    public function test_clan_ne_moze_da_rezervise_u_ime_drugog_clana(): void
    {
        $napadac = $this->korisnik();
        $zrtva   = $this->korisnik();
        $knjiga  = $this->knjiga();

        $this->kao($napadac)->postJson('/api/rezervacije', [
            'user_id' => $zrtva->id, 'knjiga_id' => $knjiga->id,
        ]);

        $this->assertSame(0, Rezervacija::where('user_id', $zrtva->id)->count());
    }

    public function test_clan_ne_moze_da_otkaze_tudju_rezervaciju(): void
    {
        $rez = $this->rezervacija($this->korisnik(), $this->knjiga(), RezervacijaStatus::NaCekanju);

        $this->kao($this->korisnik())->deleteJson("/api/rezervacije/{$rez->id}/otkazi")->assertForbidden();
        $this->assertSame(RezervacijaStatus::NaCekanju, $rez->fresh()->status);
    }

    public function test_clan_ne_moze_sebi_da_dodeli_ulogu(): void
    {
        $clan = $this->korisnik();

        $this->kao($clan)->post('/profil/update', [
            'ime' => 'Novo', 'prezime' => 'Ime', 'email' => $clan->email,
            'role' => 'admin', 'broj_clanske_karte' => 'CLAN-999',
        ]);

        $this->assertTrue($clan->fresh()->isClan());
        $this->assertNotSame('CLAN-999', $clan->fresh()->broj_clanske_karte);
    }

    /* ── CURENJE PODATAKA ──────────────────────────────────────────────── */

    public function test_link_eknjige_ne_curi_gostu(): void
    {
        $knjiga = $this->knjiga(['je_eknjiga' => true, 'eknjiga_link' => self::LINK], 0);
        \App\Models\NajnovijaKnjiga::create(['knjiga_id' => $knjiga->id]);

        foreach ([
            '/api/knjige', "/api/knjige/{$knjiga->id}", '/api/knjige?include_featured=1',
            '/api/najnovije-knjige', '/api/najcitanije-knjige', "/knjige/{$knjiga->id}",
        ] as $putanja) {
            $sadrzaj = str_replace('\/', '/', $this->get($putanja)->assertOk()->getContent());
            $this->assertStringNotContainsString('tajna-eknjiga', $sadrzaj, $putanja);
        }
    }

    public function test_link_eknjige_vide_clan_i_bibliotekar(): void
    {
        $knjiga = $this->knjiga(['je_eknjiga' => true, 'eknjiga_link' => self::LINK], 0);

        $this->kao($this->korisnik())->get("/knjige/{$knjiga->id}")->assertSee(self::LINK, false);
        // Obrazac za izmenu čita link iz API-ja.
        $this->kao($this->korisnik('bibliotekar'))->getJson("/api/knjige/{$knjiga->id}")
            ->assertJsonPath('eknjiga_link', self::LINK);
    }

    public function test_greske_ne_otkrivaju_nazive_klasa_i_sql(): void
    {
        $this->kao($this->korisnik('bibliotekar'));

        foreach (['odobri', 'odbij', 'zaduzi', 'vrati'] as $radnja) {
            $odgovor = $this->patchJson("/api/rezervacije/99999/{$radnja}")->assertNotFound();
            $this->assertStringNotContainsString('App\\\\Models', $odgovor->getContent(), $radnja);
        }
        $odgovor = $this->patchJson('/api/zaduzivanja/99999/vrati')->assertNotFound();
        $this->assertStringNotContainsString('App\\\\Models', $odgovor->getContent());
    }

    /* ── XSS ───────────────────────────────────────────────────────────── */

    /**
     * Član sam menja svoje ime u profilu. Ranije je ime ulazilo u onclick
     * atribut kao JS niska, pa se kod izvršavao kod bibliotekara na „Izmeni".
     */
    public function test_ime_clana_ne_moze_da_ubaci_js_na_stranicu_clanova(): void
    {
        $napad = "x');alert(document.domain);//";
        $clan  = $this->korisnik();
        $this->kao($clan)->post('/profil/update', [
            'ime' => $napad, 'prezime' => 'P', 'email' => $clan->email,
        ]);

        $html = $this->kao($this->korisnik('bibliotekar'))->get('/admin/clanovi')->assertOk()->getContent();

        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        foreach ((new \DOMXPath($dom))->query('//@onclick') as $atribut) {
            $this->assertStringNotContainsString($napad, $atribut->value);
        }
        $this->assertStringContainsString('btn-edit-small', $html);
    }

    /** Podaci sa servera u innerHTML šablonima moraju kroz escapeHtml(). */
    public function test_js_sabloni_ne_ubacuju_sirove_podatke(): void
    {
        $polja = 'naziv_knjige|autor|naziv|slika|ime|prezime|broj_clanske_karte|inventarski_broj|knjiga|korisnik|message|rok_preuzimanja';
        $fajlovi = array_merge(
            glob(public_path('js/*.js')),
            [resource_path('views/admin/rezervacije.blade.php')],
        );

        $propusti = [];
        foreach ($fajlovi as $fajl) {
            // Samo višelinijski/HTML šabloni: niske koje sadrže oznaku.
            preg_match_all('/`[^`]*<[a-z][^`]*`/i', File::get($fajl), $sabloni);
            foreach ($sabloni[0] as $sablon) {
                if (preg_match_all('/\$\{(?!escapeHtml\()[\w.?]*\.(?:' . $polja . ')\b[^}]*\}/', $sablon, $m)) {
                    foreach ($m[0] as $izraz) {
                        $propusti[] = basename($fajl) . ': ' . $izraz;
                    }
                }
            }
        }

        $this->assertSame([], array_values(array_unique($propusti)));
    }

    public function test_link_eknjige_mora_biti_http(): void
    {
        $this->kao($this->korisnik('bibliotekar'));
        $knjiga = $this->knjiga();

        foreach (['javascript://primer.rs/%0aalert(1)', 'data://text/html,x', 'file:///etc/passwd'] as $link) {
            $this->patchJson("/api/knjige/{$knjiga->id}", ['eknjiga_link' => $link])->assertUnprocessable();
        }
        $this->patchJson("/api/knjige/{$knjiga->id}", ['eknjiga_link' => self::LINK])->assertOk();
    }

    /* ── ISPRAVNOST PODATAKA ───────────────────────────────────────────── */

    public function test_brisanje_knjige_ne_brise_zajednicku_sliku(): void
    {
        $slika = public_path('images/default.png');
        $kopija = File::get($slika);

        try {
            $knjiga = $this->knjiga(['slika' => 'images/default.png']);
            $this->kao($this->korisnik('bibliotekar'))->deleteJson("/api/knjige/{$knjiga->id}")->assertOk();
            $this->assertFileExists($slika);
        } finally {
            if (!File::exists($slika)) {
                File::put($slika, $kopija);
            }
        }
    }

    public function test_brisanje_knjige_brise_njenu_sliku_ako_je_niko_vise_ne_koristi(): void
    {
        $ime = '1700000000_' . str_repeat('ab', 8) . '.png';
        $putanja = public_path('images/' . $ime);
        File::put($putanja, 'x');

        try {
            $prva  = $this->knjiga(['slika' => 'images/' . $ime]);
            $druga = $this->knjiga(['slika' => 'images/' . $ime]);
            $this->kao($this->korisnik('bibliotekar'));

            $this->deleteJson("/api/knjige/{$prva->id}")->assertOk();
            $this->assertFileExists($putanja);
            $this->deleteJson("/api/knjige/{$druga->id}")->assertOk();
            $this->assertFileDoesNotExist($putanja);
        } finally {
            File::delete($putanja);
        }
    }

    public function test_zavrsena_rezervacija_ne_moze_ponovo_da_se_odobri_odbije_ni_zaduzi(): void
    {
        $this->kao($this->korisnik('bibliotekar'));

        foreach (['Otkazana', 'Odbijena', 'Istekla', 'Preuzeta', 'Vracena'] as $ime) {
            $status = constant(RezervacijaStatus::class . '::' . $ime);
            $rez = $this->rezervacija($this->korisnik(), $this->knjiga(), $status);

            foreach (['odobri', 'odbij', 'zaduzi'] as $radnja) {
                $odgovor = $this->patchJson("/api/rezervacije/{$rez->id}/{$radnja}");
                $this->assertFalse($odgovor->json('success'), "{$ime} → {$radnja}");
                $this->assertSame($status, $rez->fresh()->status, "{$ime} → {$radnja}");
            }
        }
        $this->assertSame(0, Zaduzivanje::count());
    }

    public function test_dvostruko_odobravanje_ne_zakljucava_dva_primerka(): void
    {
        $knjiga = $this->knjiga([], 2);
        $rez = $this->rezervacija($this->korisnik(), $knjiga, RezervacijaStatus::NaCekanju);
        $this->kao($this->korisnik('bibliotekar'));

        $this->patchJson("/api/rezervacije/{$rez->id}/odobri")->assertOk();
        $this->patchJson("/api/rezervacije/{$rez->id}/odobri")->assertUnprocessable();

        $this->assertSame(1, $knjiga->primerci()->where('status', 'rezervisana')->count());
    }

    public function test_zaduzivanje_rezervacije_daje_bas_rezervisan_primerak(): void
    {
        $knjiga = $this->knjiga([], 2);
        $prvi   = $this->rezervacija($this->korisnik(), $knjiga, RezervacijaStatus::Odobrena, true);
        $drugi  = $this->rezervacija($this->korisnik(), $knjiga, RezervacijaStatus::NaCekanju);
        $slobodan = $knjiga->primerci()->where('status', 'slobodna')->first();
        $drugi->update(['status' => RezervacijaStatus::Odobrena, 'primerak_id' => $slobodan->id]);
        $slobodan->update(['status' => 'rezervisana']);

        $this->kao($this->korisnik('bibliotekar'));
        $this->patchJson("/api/rezervacije/{$drugi->id}/zaduzi")->assertJsonPath('success', true);

        $this->assertSame($slobodan->id, Zaduzivanje::firstOrFail()->primerak_id);
        $this->assertSame(PrimerakStatus::Rezervisana, PrimerakKnjige::find($prvi->primerak_id)->status);
    }

    public function test_primerak_rezervisan_za_drugog_ne_moze_da_se_zaduzi(): void
    {
        $knjiga = $this->knjiga();
        $rez = $this->rezervacija($this->korisnik(), $knjiga, RezervacijaStatus::Odobrena, true);
        $drugi = $this->korisnik();

        $this->kao($this->korisnik('bibliotekar'))->postJson('/api/zaduzivanja', [
            'clan_id' => $drugi->id, 'primerak_id' => $rez->primerak_id,
            'rok_vracanja' => now()->addWeek()->toDateString(),
        ])->assertUnprocessable();

        $this->assertSame(0, Zaduzivanje::count());

        $this->postJson('/api/zaduzivanja', [
            'clan_id' => $rez->user_id, 'primerak_id' => $rez->primerak_id,
            'rok_vracanja' => now()->addWeek()->toDateString(),
        ])->assertCreated();
    }

    public function test_status_primerka_na_zaduzenju_ne_moze_rucno_da_se_menja(): void
    {
        $knjiga = $this->knjiga();
        $primerak = $knjiga->primerci()->first();
        $this->kao($this->korisnik('bibliotekar'));
        $this->postJson('/api/zaduzivanja', [
            'clan_id' => $this->korisnik()->id, 'primerak_id' => $primerak->id,
            'rok_vracanja' => now()->addWeek()->toDateString(),
        ])->assertCreated();

        // Spisak primeraka je ranije pucao (500) čim je neki zadužen.
        $this->getJson("/api/primerci?knjiga_id={$knjiga->id}")->assertOk()->assertJsonCount(1, 'primerci');

        $this->patchJson("/api/primerci/{$primerak->id}", ['status' => 'slobodna'])->assertUnprocessable();
        // „zaduzena" (bez kvačice) nije vrednost enuma i ranije je rušila stranicu.
        $this->patchJson("/api/primerci/{$primerak->id}", ['status' => 'zaduzena'])->assertUnprocessable();
        $this->assertSame(PrimerakStatus::Zaduzena, $primerak->fresh()->status);
    }

    public function test_vracanje_trazi_preuzetu_rezervaciju(): void
    {
        $rez = $this->rezervacija($this->korisnik(), $this->knjiga(), RezervacijaStatus::Odobrena, true);

        $this->kao($this->korisnik('bibliotekar'))
            ->patchJson("/api/rezervacije/{$rez->id}/vrati")->assertJsonPath('success', false);

        $this->assertSame(PrimerakStatus::Rezervisana, $rez->primerak->fresh()->status);
    }

    public function test_clan_sa_zaduzenom_knjigom_ne_moze_da_se_obrise(): void
    {
        $clan = $this->korisnik();
        $primerak = $this->knjiga()->primerci()->first();
        $this->kao($this->korisnik('bibliotekar'));
        $this->postJson('/api/zaduzivanja', [
            'clan_id' => $clan->id, 'primerak_id' => $primerak->id,
            'rok_vracanja' => now()->addWeek()->toDateString(),
        ])->assertCreated();

        $this->deleteJson("/api/clanovi/{$clan->id}")->assertUnprocessable();
        $this->assertSame(1, Zaduzivanje::whereNull('datum_vracanja')->count());
    }

    public function test_brisanje_clana_oslobadja_rezervisan_primerak(): void
    {
        $rez = $this->rezervacija($this->korisnik(), $this->knjiga(), RezervacijaStatus::Odobrena, true);

        $this->kao($this->korisnik('bibliotekar'))
            ->deleteJson("/api/clanovi/{$rez->user_id}")->assertOk();

        $this->assertSame(PrimerakStatus::Slobodna, PrimerakKnjige::find($rez->primerak_id)->status);
    }

    /* ── OTPORNOST NA NEISPRAVAN UNOS ──────────────────────────────────── */

    public function test_neispravan_unos_ne_rusi_javne_rute(): void
    {
        $this->knjiga();

        foreach ([
            '/api/knjige?search[]=x', '/api/knjige?autor[a]=x', '/api/knjige?zanr[]=1',
            '/api/knjige?sort[]=year&dir[]=asc', '/api/knjige?per_page[]=5', '/api/knjige?per_page=-1',
            '/api/najnovije-knjige?search[]=x', '/api/najcitanije-knjige?zanr[]=1',
            '/storage/ne-postoji.png', '/storage/..%2f..%2f.env', '/api/knjige/abc', '/knjige/abc',
        ] as $putanja) {
            $this->assertLessThan(500, $this->get($putanja)->getStatusCode(), $putanja);
        }
    }

    public function test_nepostojeci_zanr_se_odbija(): void
    {
        $knjiga = $this->knjiga();

        $this->kao($this->korisnik('bibliotekar'))
            ->patchJson("/api/knjige/{$knjiga->id}", ['zanrovi' => [99999]])->assertUnprocessable();
    }

    /** fetch() šalje „Accept: * / *"; bez JSON odgovora korisnik ne vidi razlog. */
    public function test_neuspela_validacija_na_api_ju_vraca_json(): void
    {
        $this->kao($this->korisnik('bibliotekar'))
            ->post('/api/zanrovi', [], ['Accept' => '*/*'])
            ->assertStatus(422)->assertJsonStructure(['message', 'errors']);
    }

    public function test_zauzet_inventarski_broj_ne_ostavlja_knjigu_bez_primeraka(): void
    {
        $postojeci = $this->knjiga()->primerci()->first()->inventarski_broj;

        $this->kao($this->korisnik('bibliotekar'))->postJson('/api/knjige', [
            'in_broj' => (string) $postojeci, 'signatura' => '1', 'datum' => '2026-01-01',
            'autor' => 'A', 'naziv_knjige' => 'Nova', 'mesto_izdavanja' => 'Niš',
            'godina_izdavanja' => 2020, 'izdavac' => 'I', 'nacin_nabavke' => 'Kupovina',
        ])->assertUnprocessable();

        $this->assertSame(0, Knjiga::where('naziv_knjige', 'Nova')->count());
    }

    public function test_brisanje_svih_knjiga_trazi_potvrdu_na_serveru(): void
    {
        $this->knjiga();
        $this->kao($this->korisnik('admin'));

        $this->postJson('/api/admin/delete-all-knjige')->assertUnprocessable();
        $this->assertSame(1, Knjiga::count());

        $this->postJson('/api/admin/delete-all-knjige', ['potvrda' => 'OBRIŠI SVE'])->assertOk();
        $this->assertSame(0, Knjiga::count());
    }

    public function test_html_iz_javnog_skladista_se_ne_otvara_u_pregledacu(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public')->put('napad.html', '<script>alert(1)</script>');

        $this->assertStringContainsString(
            'attachment',
            (string) $this->get('/storage/napad.html')->headers->get('Content-Disposition')
        );
    }

    public function test_uvoz_odbija_fajl_koji_nije_excel(): void
    {
        $fajl = \Illuminate\Http\UploadedFile::fake()->create(
            'katalog.xlsx', 5, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
        );

        $this->kao($this->korisnik('bibliotekar'))
            ->post('/admin/knjige/import', ['fajl' => $fajl])->assertSessionHasErrors('fajl');
        $this->assertSame(0, Knjiga::count());
    }

    public function test_bezbednosna_zaglavlja_postoje(): void
    {
        $this->get('/')->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy');
    }

    /* ── POČETNI NALOZI ────────────────────────────────────────────────── */

    public function test_seeder_ne_vraca_staru_lozinku_postojecem_nalogu(): void
    {
        $this->seed(\Database\Seeders\UserSeeder::class);
        $admin = User::where('role', 'admin')->firstOrFail();
        $admin->update(['password' => Hash::make('nova-lozinka-9')]);

        $this->seed(\Database\Seeders\UserSeeder::class);

        $this->assertTrue(Hash::check('nova-lozinka-9', $admin->fresh()->password));
    }

    public function test_seeder_u_produkciji_ne_pravi_naloge_sa_poznatom_lozinkom(): void
    {
        $this->app['env'] = 'production';
        (new \Database\Seeders\UserSeeder())->run();

        $this->assertSame(0, User::count());
    }
}
