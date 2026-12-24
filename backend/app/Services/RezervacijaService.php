<?php

namespace App\Services;

use App\Exceptions\PoslovnaGreska;
use App\Models\{Rezervacija, PrimerakKnjige, Zaduzivanje};
use Illuminate\Support\Facades\DB;
use App\Enums\RezervacijaStatus;
use App\Enums\PrimerakStatus;
use App\Enums\ArhivaTip;
use App\Enums\TipObavestenja;
use App\Support\PorukeObavestenja;
use App\Services\FeaturedKnjigeService;

class RezervacijaService
{
    // Koliko dana korisnik ima da preuzme odobrenu rezervaciju. Datum isteka
    // se čuva u postojećoj koloni `rok_preuzimanja` (rezervacije.rok_preuzimanja).
    public const DANA_ZA_PREUZIMANJE = 5;

    public function __construct(
        private ArhivaService       $arhiva,
        private NotifikacijaService $notifikacije,
        private FeaturedKnjigeService $featured  // DODATO
    ) {}

    /**
     * Ponovo učitava rezervaciju UNUTAR transakcije i proverava da li joj je
     * status još uvek dozvoljen za traženu radnju. Dva brza klika (ili dva
     * bibliotekara) inače bi istu rezervaciju obradila dvaput.
     */
    private function osveziIProveri(Rezervacija $rezervacija, array $dozvoljeni, string $radnja): void
    {
        $status = Rezervacija::whereKey($rezervacija->id)->lockForUpdate()->first()?->status;

        if (!in_array($status, $dozvoljeni, true)) {
            throw new PoslovnaGreska(
                "Rezervacija se ne može {$radnja}, jer joj je status „" . ($status?->label() ?? 'obrisana') . '“.'
            );
        }

        $rezervacija->refresh();
    }

    public function kreiraj(int $userId, int $knjigaId): Rezervacija
    {
        // Provere i upis su u istoj transakciji, da dva istovremena zahteva ne
        // bi oba prošla proveru „nema aktivne rezervacije".
        return DB::transaction(fn () => $this->proveriIKreiraj($userId, $knjigaId), 3);
    }

    private function proveriIKreiraj(int $userId, int $knjigaId): Rezervacija
    {
        $postojeca = Rezervacija::where('user_id', $userId)
            ->where('knjiga_id', $knjigaId)
            ->whereIn('status', [RezervacijaStatus::NaCekanju, RezervacijaStatus::Odobrena])
            ->first();

        if ($postojeca) {
            throw new PoslovnaGreska('Već imate aktivnu rezervaciju za ovu knjigu.');
        }

        // provera aktivnog zaduzenja
        $aktivnoZaduzenje = Zaduzivanje::where('user_id', $userId)
            ->whereNull('datum_vracanja')
            ->exists();

        if ($aktivnoZaduzenje) {
            throw new PoslovnaGreska('Ne možete rezervisati knjigu dok ne vratite trenutno zaduženu knjigu.');
        }

        // Provera aktivne rezervacije za BILO KOJU knjigu
        $aktivnaRezervacija = Rezervacija::where('user_id', $userId)
            ->whereIn('status', [RezervacijaStatus::NaCekanju, RezervacijaStatus::Odobrena])
            ->exists();

        if ($aktivnaRezervacija) {
            throw new PoslovnaGreska('Ne možete rezervisati više od jedne knjige istovremeno.');
        }

        $rezervacija = Rezervacija::create([
            'user_id'           => $userId,
            'knjiga_id'         => $knjigaId,
            'status' => RezervacijaStatus::NaCekanju,
            'datum_rezervacije' => now(),
        ]);

        $rezervacija->load('user', 'knjiga');
        $this->arhiva->arhivirajRezervaciju($rezervacija, ArhivaTip::Zahtev);

        return $rezervacija;
    }

    public function odobri(Rezervacija $rezervacija): void
    {
        DB::transaction(function () use ($rezervacija) {
        $this->osveziIProveri($rezervacija, [RezervacijaStatus::NaCekanju], 'odobriti');

        // 1. Zaključaj slobodan primerak za ovu knjgu – niko drugi ne može
        // da pročita/izmeni ovaj red dok transakcija ne završi
        $primerak = PrimerakKnjige::where('knjiga_id', $rezervacija->knjiga_id)
            ->where('status', PrimerakStatus::Slobodna)
            ->whereDoesntHave('aktivnoZaduzivanje')
            ->lockForUpdate()   // ← ključna izmena
            ->first();

        // 2. Ako nema slobodnog primerka, odmah bacamo izuzetak
        // pre nego što išta promenimo
        if (!$primerak) {
            throw new PoslovnaGreska('Nema slobodnih primeraka za ovu knjigu. Rezervacija ne može biti odobrena.');
        }

        // 3. Tek sada menjamo status rezervacije. Rok isteka se računa IZ
        // datuma odobrenja (isti trenutak, ne dva odvojena now()), pa je
        // rok_preuzimanja uvek tačno DANA_ZA_PREUZIMANJE dana posle njega.
        $odobreno = now();

        $rezervacija->update([
            'status'          => RezervacijaStatus::Odobrena,
            'datum_odobrenja' => $odobreno,
            'rok_preuzimanja' => $odobreno->copy()->addDays(self::DANA_ZA_PREUZIMANJE),
            'primerak_id'     => $primerak->id,
        ]);

        // 4. Zaključavamo primerak
        $primerak->update(['status' => PrimerakStatus::Rezervisana]);

        $rezervacija->load('user', 'knjiga');
        $this->arhiva->arhivirajRezervaciju($rezervacija, ArhivaTip::Odobrena);
        $this->notifikacije->posalji(
            $rezervacija,
            TipObavestenja::RezervacijaOdobrena,
            PorukeObavestenja::rezervacijaOdobrena(
                $rezervacija->knjiga?->naziv_knjige,
                $rezervacija->datum_rezervacije,
                self::DANA_ZA_PREUZIMANJE,
            ),
        );
        });
    }

    public function odbij(Rezervacija $rezervacija): void
    {
        DB::transaction(function () use ($rezervacija) {
            $this->osveziIProveri(
                $rezervacija,
                [RezervacijaStatus::NaCekanju, RezervacijaStatus::Odobrena],
                'odbiti'
            );

            if ($rezervacija->status === RezervacijaStatus::Odobrena && $rezervacija->primerak_id) {
                DB::table('primerci_knjiga')
                    ->where('id', $rezervacija->primerak_id)  // ← direktno po ID-u
                    ->update([
                        'status'     => PrimerakStatus::Slobodna,
                        'updated_at' => now(),
                    ]);
            }

            DB::table('rezervacije')
                ->where('id', $rezervacija->id)
                ->update(['status' => RezervacijaStatus::Odbijena, 'updated_at' => now()]);

            $rezervacija->load('user', 'knjiga');
            $this->arhiva->arhivirajRezervaciju($rezervacija, ArhivaTip::Odbijena);
            $this->notifikacije->posalji(
                $rezervacija,
                TipObavestenja::RezervacijaOdbijena,
                PorukeObavestenja::rezervacijaOdbijena(
                    $rezervacija->knjiga?->naziv_knjige,
                    $rezervacija->datum_rezervacije,
                ),
            );
        });
    }

    public function zaduzi(Rezervacija $rezervacija, int $dana): void
    {
    DB::transaction(function () use ($rezervacija, $dana) {
        $this->osveziIProveri(
            $rezervacija,
            [RezervacijaStatus::NaCekanju, RezervacijaStatus::Odobrena],
            'zadužiti'
        );

        if (Zaduzivanje::where('user_id', $rezervacija->user_id)->whereNull('datum_vracanja')->exists()) {
            throw new PoslovnaGreska('Korisnik već ima zaduženu knjigu. Mora je vratiti pre novog zaduženja.');
        }

        // Odobrena rezervacija ima SVOJ primerak. Ranije se uzimao prvi slobodan
        // ILI rezervisan, pa je član mogao da dobije primerak čuvan za drugoga.
        $primerak = PrimerakKnjige::where('knjiga_id', $rezervacija->knjiga_id)
            ->whereDoesntHave('aktivnoZaduzivanje')
            ->when(
                $rezervacija->status === RezervacijaStatus::Odobrena && $rezervacija->primerak_id,
                fn ($q) => $q->whereKey($rezervacija->primerak_id)
                    ->whereIn('status', [PrimerakStatus::Rezervisana, PrimerakStatus::Slobodna]),
                fn ($q) => $q->where('status', PrimerakStatus::Slobodna),
            )
            ->lockForUpdate()
            ->first();

        if (!$primerak) {
            throw new PoslovnaGreska('Nema slobodnih primeraka za ovu knjigu');
        }

        DB::table('rezervacije')->where('id', $rezervacija->id)->update([
            'primerak_id'       => $primerak->id,
            'status' => RezervacijaStatus::Preuzeta,
            'datum_preuzimanja' => now(),
            'updated_at'        => now(),
        ]);

        DB::table('primerci_knjiga')->where('id', $primerak->id)->update([
            'status'     => PrimerakStatus::Zaduzena,
            'updated_at' => now(),
        ]);

        DB::table('zaduzivanja')->insert([
            'user_id'         => $rezervacija->user_id,
            'primerak_id'     => $primerak->id,
            'datum_izdavanja' => now(),
            'rok_vracanja'    => now()->addDays($dana),
            'datum_vracanja'  => null,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        $rezervacija->load('user', 'knjiga');
        $this->arhiva->arhivirajRezervaciju($rezervacija, ArhivaTip::Zaduzena);
        $this->featured->clearCache(); // ← DODATO
    });
}

public function vrati(Rezervacija $rezervacija): void
    {
    DB::transaction(function () use ($rezervacija) {
        $rezervacija->refresh();

        if ($rezervacija->vracena) {
            throw new PoslovnaGreska('Knjiga je već vraćena');
        }
        $this->osveziIProveri($rezervacija, [RezervacijaStatus::Preuzeta], 'vratiti');

        if (!$rezervacija->primerak_id) {
            throw new PoslovnaGreska('Rezervacija nema dodeljen primerak. Molimo kontaktirajte administratora.');
        }

        $zaduzivanje = Zaduzivanje::where('primerak_id', $rezervacija->primerak_id)
            ->where('user_id', $rezervacija->user_id)
            ->whereNull('datum_vracanja')
            ->latest()
            ->first();

        DB::table('zaduzivanja')
            ->where('primerak_id', $rezervacija->primerak_id)
            ->where('user_id', $rezervacija->user_id)
            ->whereNull('datum_vracanja')
            ->update(['datum_vracanja' => now(), 'updated_at' => now()]);

        DB::table('primerci_knjiga')
            ->where('id', $rezervacija->primerak_id)
            ->update(['status' => PrimerakStatus::Slobodna, 'updated_at' => now()]);

        DB::table('rezervacije')
            ->where('id', $rezervacija->id)
            ->update(['vracena' => true, 'datum_vracanja' => now(), 'updated_at' => now()]);

        $rezervacija->load('user', 'knjiga');
        $this->arhiva->arhivirajRezervaciju($rezervacija, ArhivaTip::Vracena, $zaduzivanje?->rok_vracanja);
    });
    }  
}