<?php

namespace App\Services;

use App\Exceptions\PoslovnaGreska;
use App\Models\{Zaduzivanje, PrimerakKnjige, Rezervacija};
use App\Enums\PrimerakStatus;
use App\Enums\RezervacijaStatus;
use Illuminate\Support\Facades\DB;
use App\Enums\ArhivaTip;
use App\Services\FeaturedKnjigeService;


class ZaduzivanjeService
{
    public function __construct(
        private ArhivaService $arhiva,
        private FeaturedKnjigeService $featured  // ← DODATO
    ) {}

    public function zaduzi(int $userId, int $primerakId, string $rokVracanja): void
    {
        DB::transaction(function () use ($userId, $primerakId, $rokVracanja) {
            // Stanje se čita unutar transakcije, da dva istovremena zahteva ne
            // bi zadužila isti primerak ili istom članu dve knjige.
            $primerak = PrimerakKnjige::lockForUpdate()->findOrFail($primerakId);

            if (!in_array($primerak->status, [PrimerakStatus::Slobodna, PrimerakStatus::Rezervisana], true)) {
                throw new PoslovnaGreska('Primerak nije dostupan za zadužavanje.');
            }

            if (Zaduzivanje::where('user_id', $userId)->whereNull('datum_vracanja')->exists()) {
                throw new PoslovnaGreska('Korisnik već ima zaduženu knjigu. Mora je vratiti pre novog zaduženja.');
            }

            $tudja = Rezervacija::where('primerak_id', $primerak->id)
                ->where('status', RezervacijaStatus::Odobrena)
                ->where('user_id', '!=', $userId)
                ->exists();

            if ($primerak->status === PrimerakStatus::Rezervisana && $tudja) {
                throw new PoslovnaGreska('Primerak je rezervisan za drugog člana.');
            }

            $zaduzivanje = Zaduzivanje::create([
                'user_id'         => $userId,
                'primerak_id'     => $primerak->id,
                'datum_izdavanja' => now(),
                'rok_vracanja'    => $rokVracanja,
            ]);

            $primerak->update(['status' => PrimerakStatus::Zaduzena]);

            $rezervacija = Rezervacija::where('user_id', $userId)
                ->where('knjiga_id', $primerak->knjiga_id)
                ->whereIn('status', [RezervacijaStatus::NaCekanju, RezervacijaStatus::Odobrena, RezervacijaStatus::Preuzeta])
                ->where('vracena', false)
                ->first();

            if ($rezervacija) {
                // Član preuzima drugi primerak od onog koji mu je čuvan:
                // sačuvani se oslobađa, inače ostaje zauvek „rezervisan".
                if ($rezervacija->status === RezervacijaStatus::Odobrena
                    && $rezervacija->primerak_id
                    && $rezervacija->primerak_id !== $primerak->id) {
                    PrimerakKnjige::whereKey($rezervacija->primerak_id)
                        ->where('status', PrimerakStatus::Rezervisana)
                        ->update(['status' => PrimerakStatus::Slobodna]);
                }

                $rezervacija->update([
                    'status'            => RezervacijaStatus::Preuzeta,
                    'primerak_id'       => $primerak->id,
                    'datum_preuzimanja' => now(),
                    'datum_odobrenja'   => $rezervacija->datum_odobrenja ?? now(),
                    'vracena'           => false,
                ]);
            } else {
                Rezervacija::create([
                    'user_id'           => $userId,
                    'knjiga_id'         => $primerak->knjiga_id,
                    'primerak_id'       => $primerak->id,
                    'status'            => RezervacijaStatus::Preuzeta,
                    'datum_rezervacije' => now(),
                    'datum_odobrenja'   => now(),
                    'datum_preuzimanja' => now(),
                    'vracena'           => false,
                ]);
            }

            $zaduzivanje->load('user', 'primerak.knjiga');
            $this->arhiva->arhivirajZaduzivanje($zaduzivanje, ArhivaTip::Zaduzena);
            $this->featured->clearCache(); // ← DODATO
        });
    }

    public function vrati(Zaduzivanje $zaduzivanje): void
    {
        if ($zaduzivanje->datum_vracanja) {
            throw new PoslovnaGreska('Ovo zadužavanje je već vraćeno.');
        }

        $primerak = $zaduzivanje->primerak;
        if (!$primerak) {
            throw new PoslovnaGreska('Primerak nije pronađen.');
        }

        DB::transaction(function () use ($zaduzivanje, $primerak) {
            $zaduzivanje->update(['datum_vracanja' => now()]);
            $primerak->update(['status' => PrimerakStatus::Slobodna]);

            Rezervacija::where('primerak_id', $primerak->id)
                ->where('user_id', $zaduzivanje->user_id)
                ->whereIn('status', [RezervacijaStatus::Preuzeta, RezervacijaStatus::Vracena])
                ->update([
                    'status'         => RezervacijaStatus::Vracena,
                    'vracena'        => true,
                    'datum_vracanja' => now(),
                    'updated_at'     => now(),
                ]);

            $zaduzivanje->load('user', 'primerak.knjiga');
            $this->arhiva->arhivirajZaduzivanje($zaduzivanje, ArhivaTip::Vracena, $zaduzivanje->rok_vracanja);
            
        });
    }
}