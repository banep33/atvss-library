<?php

namespace App\Http\Controllers;

use App\Models\{Rezervacija, Zaduzivanje};
use App\Services\RezervacijaService;
use App\Enums\RezervacijaStatus;
use App\Enums\PrimerakStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RezervacijaController extends Controller
{
    public function __construct(
        private RezervacijaService $rezervacijaService
    ) {}

    // POST /rezervacije
    public function store(Request $request)
    {
        $data = $request->validate([
            'user_id'   => 'nullable|integer|exists:users,id',
            'knjiga_id' => 'required|integer|exists:knjige,id',
        ]);

        // Član rezerviše ISKLJUČIVO za sebe; `user_id` iz zahteva važi samo kada
        // ga šalje bibliotekar ili admin. Inače bi svako mogao da rezerviše (i
        // time blokira) nalog drugog člana.
        $korisnik = $request->user();
        $userId   = $korisnik->isAdminOrBibliotekar()
            ? (int) ($data['user_id'] ?? $korisnik->id)
            : $korisnik->id;

        try {
            $rezervacija = $this->rezervacijaService->kreiraj($userId, (int) $data['knjiga_id']);

            return response()->json([
                'success' => true,
                'message' => 'Rezervacija poslata. Čekajte odobrenje bibliotekara.',
                'data'    => $rezervacija,
            ], 201);
        } catch (\Exception $e) {
            return $this->neuspeh($e, 'kreiranje rezervacije');
        }
    }

    // GET /rezervacije
    public function index(Request $request)
    {
        $knjiga_id = $request->get('knjiga_id');

        $query = Rezervacija::query()
            ->whereIn('status', [RezervacijaStatus::NaCekanju, RezervacijaStatus::Odobrena]);

        if ($knjiga_id) {
            $query->where('knjiga_id', $knjiga_id);
        }

        return response()->json([
            'rezervacije' => $query->with('user')->get()
        ]);
    }

    // PATCH /rezervacije/{id}/odobri
    public function odobri($id)
    {
        $rezervacija = Rezervacija::with(['knjiga', 'user'])->findOrFail($id);

        try {
            $this->rezervacijaService->odobri($rezervacija);

            return response()->json([
                'success' => true,
                'message' => "Rezervacija knjige „{$rezervacija->knjiga?->naziv_knjige}“ "
                             . "za {$rezervacija->user?->ime} {$rezervacija->user?->prezime} je odobrena.",
            ]);
        } catch (\Exception $e) {
            return $this->neuspeh($e, 'odobravanje rezervacije');
        }
    }

    // PATCH /rezervacije/{id}/odbij
    public function odbij($id)
    {
        $rezervacija = Rezervacija::with(['knjiga', 'user'])->findOrFail($id);

        try {
            $this->rezervacijaService->odbij($rezervacija);

            return response()->json([
                'success' => true,
                'message' => "Rezervacija knjige „{$rezervacija->knjiga?->naziv_knjige}“ "
                             . "je odbijena i korisnik je obavešten.",
            ]);
        } catch (\Exception $e) {
            return $this->neuspeh($e, 'odbijanje rezervacije');
        }
    }

    // PATCH /rezervacije/{id}/zaduzi
    public function zaduzi(Request $request, $id)
    {
        $data = $request->validate([
            'dana_zaduzenja' => 'nullable|integer|min:1|max:90',
        ]);
        $rezervacija = Rezervacija::findOrFail($id);

        try {
            $this->rezervacijaService->zaduzi($rezervacija, (int) ($data['dana_zaduzenja'] ?? 14));

            return response()->json(['success' => true, 'message' => 'Knjiga uspešno zadužena']);
        } catch (\Exception $e) {
            return $this->neuspeh($e, 'zaduženje rezervacije');
        }
    }

    // PATCH /rezervacije/{id}/vrati
    public function vrati($id)
    {
        $rezervacija = Rezervacija::findOrFail($id);

        try {
            $this->rezervacijaService->vrati($rezervacija);

            return response()->json(['success' => true, 'message' => 'Knjiga uspešno vraćena']);
        } catch (\Exception $e) {
            return $this->neuspeh($e, 'vraćanje knjige');
        }
    }

    // DELETE /rezervacije/{id}/otkazi
    public function otkazi($id)
    {
        $user = auth()->user();
        $rezervacija = Rezervacija::findOrFail($id);

        if ($rezervacija->user_id !== $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Nemate dozvolu za otkazivanje ove rezervacije.',
            ], 403);
        }

        // Korisnik može da otkaže rezervaciju SAMO dok je na čekanju ili odobrena
        // (ne i ako je odbijena, preuzeta, istekla, vraćena ili već otkazana).
        if (!in_array($rezervacija->status, [
            RezervacijaStatus::NaCekanju,
            RezervacijaStatus::Odobrena,
        ], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Rezervaciju možete otkazati samo dok je na čekanju ili odobrena.',
            ], 400);
        }

        DB::transaction(function () use ($rezervacija) {
        if ($rezervacija->status === RezervacijaStatus::Odobrena) {
            $rezervacija->primerak?->update(['status' => PrimerakStatus::Slobodna]);
        }
        $rezervacija->update(['status' => RezervacijaStatus::Otkazana]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Rezervacija je uspešno otkazana.',
        ]);
    }

    // PATCH /rezervacije/{id}/otkazivanje-vidjeno
    // Bibliotekar/admin „pročita" obaveštenje da je korisnik otkazao rezervaciju
    // (obaveštenje se prikazuje u admin tabu Na čekanju/Odobrene dok je vidjena=false).
    // Ruta je u admin/bibliotekar zaštićenoj grupi.
    public function oznaciOtkazivanjeVidjeno($id)
    {
        $rezervacija = Rezervacija::findOrFail($id);
        $rezervacija->update(['otkazana_vidjena' => true]);

        return response()->json(['success' => true]);
    }

    // DELETE /rezervacije/{id}
    // Bibliotekar uklanja red iz tabele (odbijena ili istekla rezervacija).
    // Zapis se BRIŠE, a ne prepisuje u status Otkazana — inače bi istekla
    // rezervacija u istoriji i asistentu izgledala kao da ju je korisnik
    // otkazao. Trag ostaje u arhivi (arhiva.rezervacija_id je onDelete:set null,
    // uz denormalizovana polja) i u obaveštenju koje je korisnik već dobio.
    public function destroy($id)
    {
        $rezervacija = Rezervacija::findOrFail($id);

        // Brisanje je dozvoljeno samo nad rezervacijama koje su završile svoj
        // tok. Odobrena prolazi samo ako joj je rok preuzimanja istekao, a
        // dnevna komanda još nije odradila prolaz.
        $zavrsena = in_array($rezervacija->status, [
            RezervacijaStatus::Odbijena,
            RezervacijaStatus::Istekla,
            RezervacijaStatus::Otkazana,
        ], true);

        $istekaoRok = $rezervacija->status === RezervacijaStatus::Odobrena
            && $rezervacija->rok_preuzimanja
            && $rezervacija->rok_preuzimanja->isPast();

        if (!$zavrsena && !$istekaoRok) {
            return response()->json([
                'success' => false,
                'message' => 'Moguće je obrisati samo odbijenu, isteklu ili otkazanu rezervaciju.',
            ], 400);
        }

        DB::transaction(function () use ($rezervacija, $istekaoRok) {
            // Kada je rok istekao a komanda još nije odradila prolaz, primerak
            // je i dalje zaključan za ovu rezervaciju i bez ovoga bi zauvek
            // ostao „rezervisan". Isto pravilo koje primenjuje i otkazi().
            if ($istekaoRok) {
                $rezervacija->primerak?->update(['status' => PrimerakStatus::Slobodna]);
            }

            $rezervacija->delete();
        });

        return response()->json([
            'success' => true,
            'message' => 'Rezervacija obrisana',
        ]);
    }

    public function mojStatusKnjige($knjigaId)
    {
    $user = auth()->user();

    $rezervacija = Rezervacija::where('user_id', $user->id)
        ->where('knjiga_id', $knjigaId)
        ->whereIn('status', [RezervacijaStatus::NaCekanju, RezervacijaStatus::Odobrena])
        ->first();

    return response()->json([
        'status_ove_rezervacije'  => $rezervacija?->status instanceof \BackedEnum
                                        ? $rezervacija->status->value
                                        : ($rezervacija->status ?? ''),
        'rezervacija_id'          => $rezervacija?->id,
        'rezervisao_ovu_knjigu'   => (bool) $rezervacija,
        'zaduzio_ovu_knjigu'      => Zaduzivanje::where('user_id', $user->id)
                                        ->whereNull('datum_vracanja')
                                        ->whereHas('primerak', fn($q) => $q->where('knjiga_id', $knjigaId))
                                        ->exists(),
        'ima_aktivno_zaduzenje'   => Zaduzivanje::where('user_id', $user->id)
                                        ->whereNull('datum_vracanja')
                                        ->exists(),
        'ima_aktivnu_rezervaciju' => Rezervacija::where('user_id', $user->id)
                                        ->where('status', RezervacijaStatus::Odobrena)
                                        ->exists(),
        'ima_na_cekanju'          => Rezervacija::where('user_id', $user->id)
                                        ->where('status', RezervacijaStatus::NaCekanju)
                                        ->exists(),
    ]);
    }
}