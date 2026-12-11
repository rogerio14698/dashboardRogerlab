<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Http;

use Illuminate\Contracts\View\View;


class DomainController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(): View
    {
        $zoneId = config('services.cloudflare.zone_id');
        $apiToken = config('services.cloudflare.api_token');
        $urlBase = 'https://api.cloudflare.com/client/v4';

        $urlPeticion = "$urlBase/zones/$zoneId/dns_records";

        $dominios = [];

        // Peticion a la API de Cloudflare para obtener los registros DNS de la zona.
        $response = Http::withToken($apiToken)->get($urlPeticion);
        if ($response->successful()) {
            $rawRecords = $response->json('result', []);

            // Cloudflare responde con los registros dentro de la clave "result".
            // Conservamos A y CNAME y enviamos a React solo los campos que muestra la tabla.
            $dominios = collect($rawRecords)
                ->filter(fn ($record) => in_array($record['type'], ['A', 'CNAME']))
                ->map(fn ($record) => [
                    'id' => $record['id'],
                    'name' => $record['name'],
                    'type' => $record['type'],
                    'content' => $record['content'],
                    'proxied' => $record['proxied'],
                    'created_on' => $record['created_on'],
                ])
                ->values()
                ->all();
        }

        return view('dashboard.domains', ['dominios' => $dominios]);
    }
}
