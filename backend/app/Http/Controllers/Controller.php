<?php

namespace App\Http\Controllers;

use App\Exceptions\PoslovnaGreska;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

abstract class Controller
{
    /**
     * Tekstualni parametar upita. Za `?search[]=x` vraća podrazumevanu vrednost,
     * jer bi niz inače oborio obradu niske (HTTP 500).
     */
    protected function tekst(Request $request, string $kljuc, string $podrazumevano = ''): string
    {
        $vrednost = $request->query($kljuc);

        return is_scalar($vrednost) ? (string) $vrednost : $podrazumevano;
    }

    /**
     * JSON odgovor na neuspelu radnju. Korisniku se prikazuje samo poruka
     * poslovnog pravila; interne greške (SQL, putanje, klase) ostaju u logu.
     */
    protected function neuspeh(\Throwable $e, string $radnja): JsonResponse
    {
        if ($e instanceof PoslovnaGreska) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        Log::error("Greška: {$radnja}", ['izuzetak' => $e]);

        return response()->json([
            'success' => false,
            'message' => 'Došlo je do greške. Pokušajte ponovo.',
        ], 500);
    }
}
