<?php

// Servicio para Google Maps Platform — Routes API v2.
// El frontend NUNCA toca esta API directamente: solo el backend conoce la llave de servidor.

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class GoogleMapsService
{
    private const ENDPOINT = 'https://routes.googleapis.com/directions/v2:computeRoutes';

    private const FIELD_MASK = 'routes.distanceMeters,'
        . 'routes.duration,'
        . 'routes.polyline.encodedPolyline,'
        . 'routes.travelAdvisory.tollInfo';

    private string $apiKey;
    private string $country;
    private string $language;
    private string $emissionType;

    public function __construct()
    {
        $this->apiKey = (string) config('services.google.api_key');
        $this->country = (string) config('services.google.country', 'MX');
        $this->language = (string) config('services.google.language', 'es');
        $this->emissionType = (string) config('services.google.emission_type', 'GASOLINE');
    }

    public function rutas(array $datos): array
    {
        if ($this->apiKey === '') {
            throw new RuntimeException('La API Key de Google Maps no está configurada en el servidor.');
        }

        $payload = [
            'origin' => ['address' => $datos['origen']],
            'destination' => ['address' => $datos['destino']],
            'travelMode' => 'DRIVE',
            'routingPreference' => 'TRAFFIC_AWARE',
            'computeAlternativeRoutes' => true,
            'units' => 'METRIC',
            'languageCode' => $this->language,
            'regionCode' => $this->country,
            'extraComputations' => ['TOLLS'],
            'routeModifiers' => [
                'vehicleInfo' => ['emissionType' => $this->emissionType],
            ],
        ];

        $rutasConPeaje = $this->consultarGoogle($payload);
        $rutasLibres = [];

        try {
            $rutasLibres = $this->consultarGoogle(array_replace_recursive($payload, [
                'routeModifiers' => [
                    'avoidTolls' => true,
                    'vehicleInfo' => ['emissionType' => $this->emissionType],
                ],
            ]));
        } catch (\Throwable $e) {
            Log::warning('Google Routes avoidTolls falló, continuando con rutas principales', ['error' => $e->getMessage()]);
        }

        $rutas = $this->normalizarRutas($rutasConPeaje, $rutasLibres);

        if ($rutas === []) {
            throw new RuntimeException('Google no devolvió rutas viables entre las direcciones indicadas.');
        }

        return ['rutas' => $rutas];
    }

    private function consultarGoogle(array $payload): array
    {
        $caBundle = base_path('certs/cacert.pem');
        $verify = file_exists($caBundle) ? $caBundle : true;

        $respuesta = Http::withOptions(['verify' => $verify])
            ->timeout(15)
            ->withHeaders([
                'X-Goog-Api-Key' => $this->apiKey,
                'X-Goog-FieldMask' => self::FIELD_MASK,
            ])->post(self::ENDPOINT, $payload);

        if ($respuesta->failed()) {
            $mensaje = $respuesta->json('error.message') ?? 'Error al comunicarse con Google Routes API.';
            $mensaje = str_replace('google.invalid_argument', '', $mensaje);

            throw new RuntimeException(
                trim(ucfirst($mensaje)) . ' (HTTP ' . $respuesta->status() . ')'
            );
        }

        return is_array($respuesta->json()) ? $respuesta->json() : [];
    }

    private function normalizarRutas(array $respuestasConPeaje, array $respuestasLibres): array
    {
        $todas = [];

        foreach (($respuestasConPeaje['routes'] ?? []) as $ruta) {
            $todas[] = $this->normalizarRuta($ruta, count($todas), false);
        }

        foreach (($respuestasLibres['routes'] ?? []) as $ruta) {
            $todas[] = $this->normalizarRuta($ruta, count($todas), true);
        }

        $unicas = collect($todas)
            ->unique(fn ($ruta) => $ruta['polyline'] ?: $ruta['distancia_km'] . '|' . $ruta['costo_peaje'])
            ->values();

        // Seleccionar máximo 3 rutas: priorizar la principal, al menos 1 libre (sin peajes) si existe, y hasta 1 alternativa más
        $seleccionadas = collect();

        if ($unicas->isNotEmpty()) {
            $seleccionadas->push($unicas->first());
        }

        $primeraLibre = $unicas->first(fn ($r) => !$r['incluye_peajes'] && !$seleccionadas->contains('polyline', $r['polyline']));
        if ($primeraLibre) {
            $seleccionadas->push($primeraLibre);
        }

        foreach ($unicas as $candidata) {
            if ($seleccionadas->count() >= 3) {
                break;
            }
            if (!$seleccionadas->contains('polyline', $candidata['polyline'])) {
                $seleccionadas->push($candidata);
            }
        }

        return $seleccionadas
            ->take(3)
            ->values()
            ->map(function (array $ruta, int $i): array {
                $ruta['indice'] = $i;

                return $ruta;
            })
            ->all();
    }

    private function normalizarRuta(array $ruta, int $indice, bool $esLibreForzada = false): array
    {
        $peajes = $this->resumirPeajes($ruta['travelAdvisory']['tollInfo']['estimatedPrice'] ?? []);
        $polyline = $ruta['polyline']['encodedPolyline'] ?? null;
        $duracionSegundos = $this->duracionASegundos($ruta['duration'] ?? '0s');
        $incluyePeajes = !$esLibreForzada && ($peajes['total'] > 0);
        $coordenadas = $polyline ? self::decodificarPolyline($polyline) : [];

        return [
            'indice' => $indice,
            'distancia_km' => round(($ruta['distanceMeters'] ?? 0) / 1000, 2),
            'duracion_texto' => $this->formatearDuracion($duracionSegundos),
            'duracion_segundos' => $duracionSegundos,
            'coordenadas' => $coordenadas,
            'polyline' => $polyline,
            'costo_peaje' => $esLibreForzada ? 0.0 : $peajes['total'],
            'moneda_peaje' => $peajes['moneda'],
            'incluye_peajes' => $incluyePeajes,
            'etiqueta_peaje' => $incluyePeajes ? 'Con peajes' : 'Sin peajes (Libre)',
        ];
    }

    private function resumirPeajes(array $precios): array
    {
        $sumas = [];
        $primeraMoneda = 'MXN';

        foreach ($precios as $precio) {
            $moneda = $precio['currencyCode'] ?? $primeraMoneda;
            $monto = (int) ($precio['units'] ?? 0) + ((int) ($precio['nanos'] ?? 0) / 1_000_000_000);
            $sumas[$moneda] = ($sumas[$moneda] ?? 0.0) + $monto;
        }

        unset($sumas['XXX']);

        if ($sumas === []) {
            return ['total' => 0.0, 'moneda' => $this->country === 'MX' ? 'MXN' : $primeraMoneda];
        }

        $monedaLocal = $this->country === 'MX' ? 'MXN' : $primeraMoneda;

        return isset($sumas[$monedaLocal])
            ? ['total' => round($sumas[$monedaLocal], 2), 'moneda' => $monedaLocal]
            : ['total' => round(array_values($sumas)[0], 2), 'moneda' => array_key_first($sumas)];
    }

    private function duracionASegundos(string $duraccion): int
    {
        $segundos = 0.0;
        if (preg_match('/^(\d+(?:\.\d+)?)s$/', $duraccion, $coincidencias)) {
            $segundos = (float) $coincidencias[1];
        }

        return (int) round($segundos);
    }

    private function formatearDuracion(int $segundos): string
    {
        $horas = intdiv($segundos, 3600);
        $minutos = intdiv($segundos % 3600, 60);

        if ($horas > 0) {
            return $minutos > 0 ? "{$horas} h {$minutos} min" : "{$horas} h";
        }

        return $minutos > 0 ? "{$minutos} min" : "{$segundos} s";
    }

    public static function decodificarPolyline(string $polyline): array
    {
        $puntos = [];
        $indice = 0;
        $len = strlen($polyline);
        $lat = 0;
        $lng = 0;

        while ($indice < $len) {
            $b = 0;
            $desplazamiento = 0;
            do {
                if ($indice >= $len) {
                    return $puntos;
                }
                $byte = ord($polyline[$indice++]) - 63;
                $b |= ($byte & 0x1F) << $desplazamiento;
                $desplazamiento += 5;
            } while ($byte >= 0x20);

            $dLat = ($b & 1) ? ~($b >> 1) : ($b >> 1);
            $lat += $dLat;

            $b = 0;
            $desplazamiento = 0;
            do {
                if ($indice >= $len) {
                    return $puntos;
                }
                $byte = ord($polyline[$indice++]) - 63;
                $b |= ($byte & 0x1F) << $desplazamiento;
                $desplazamiento += 5;
            } while ($byte >= 0x20);

            $dLng = ($b & 1) ? ~($b >> 1) : ($b >> 1);
            $lng += $dLng;

            $puntos[] = ['lat' => $lat * 1e-5, 'lng' => $lng * 1e-5];
        }

        return $puntos;
    }

    /**
     * Convierte coordenadas GPS en una dirección legible (calle, número, colonia, CP, municipio, estado).
     * Intenta primero Google Geocoding API y, si no está habilitada o falla, usa OpenStreetMap Nominatim.
     */
    public function reverseGeocode(float $lat, float $lng): array
    {
        $caBundle = base_path('certs/cacert.pem');
        $verify = file_exists($caBundle) ? $caBundle : true;

        if ($this->apiKey !== '') {
            try {
                $resp = Http::withOptions(['verify' => $verify])
                    ->timeout(10)
                    ->get('https://maps.googleapis.com/maps/api/geocode/json', [
                        'latlng' => "{$lat},{$lng}",
                        'language' => $this->language ?: 'es',
                        'region' => $this->country ?: 'MX',
                        'key' => $this->apiKey,
                    ]);

                if ($resp->successful() && $resp->json('status') === 'OK') {
                    $result = $resp->json('results.0');
                    if (is_array($result)) {
                        return $this->parsearGoogleGeocode($result, $lat, $lng);
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('Google Reverse Geocode falló, intentando fallback Nominatim', ['error' => $e->getMessage()]);
            }
        }

        try {
            $resp = Http::withOptions(['verify' => $verify])
                ->timeout(10)
                ->withHeaders([
                    'User-Agent' => 'SIGESGA/1.0 (+https://www.sigesga.com)',
                    'Accept-Language' => 'es-MX,es;q=0.9',
                ])
                ->get('https://nominatim.openstreetmap.org/reverse', [
                    'format' => 'jsonv2',
                    'lat' => $lat,
                    'lon' => $lng,
                    'addressdetails' => 1,
                    'zoom' => 18,
                ]);

            if ($resp->successful() && is_array($resp->json()) && ! empty($resp->json('address'))) {
                return $this->parsearNominatimGeocode($resp->json(), $lat, $lng);
            }
        } catch (\Throwable $e) {
            Log::warning('Nominatim Reverse Geocode falló', ['error' => $e->getMessage()]);
        }

        throw new RuntimeException('No se pudo obtener una dirección legible para tu ubicación actual. Escríbela manualmente.');
    }

    private function parsearGoogleGeocode(array $result, float $lat, float $lng): array
    {
        $componentes = $result['address_components'] ?? [];
        $buscar = function (array $tipos) use ($componentes): string {
            foreach ($tipos as $tipo) {
                foreach ($componentes as $comp) {
                    if (in_array($tipo, $comp['types'] ?? [], true)) {
                        return trim((string) ($comp['long_name'] ?? ''));
                    }
                }
            }

            return '';
        };

        $calle = $buscar(['route']);
        $numero = $buscar(['street_number']);
        $colonia = $buscar(['sublocality_level_1', 'sublocality', 'neighborhood']);
        $cp = preg_replace('/\D/', '', $buscar(['postal_code']));
        $municipio = $buscar(['locality', 'administrative_area_level_2', 'administrative_area_level_3']);
        $estado = $buscar(['administrative_area_level_1']);
        $pais = $buscar(['country']) ?: 'México';

        $direccionCompleta = $this->armarDireccionLegible($calle, $numero, $colonia, $municipio, $estado, $cp)
            ?: trim((string) ($result['formatted_address'] ?? ''));

        return [
            'direccion_completa' => $direccionCompleta,
            'calle' => $calle,
            'numero_exterior' => $numero,
            'colonia' => $colonia,
            'codigo_postal' => strlen($cp) === 5 ? $cp : '',
            'municipio_alcaldia' => $municipio,
            'estado' => $estado,
            'pais' => $pais,
            'lat' => round($lat, 6),
            'lng' => round($lng, 6),
            'fuente' => 'google',
        ];
    }

    private function parsearNominatimGeocode(array $data, float $lat, float $lng): array
    {
        $addr = $data['address'] ?? [];
        $calle = trim((string) ($addr['road'] ?? $addr['pedestrian'] ?? $addr['residential'] ?? $addr['footway'] ?? ''));
        $numero = trim((string) ($addr['house_number'] ?? ''));
        $colonia = trim((string) ($addr['neighbourhood'] ?? $addr['suburb'] ?? $addr['quarter'] ?? $addr['hamlet'] ?? $addr['village'] ?? ''));
        $cp = preg_replace('/\D/', '', (string) ($addr['postcode'] ?? ''));
        $municipio = trim((string) ($addr['city'] ?? $addr['town'] ?? $addr['municipality'] ?? $addr['county'] ?? ''));
        $estado = trim((string) ($addr['state'] ?? ''));
        $pais = trim((string) ($addr['country'] ?? 'México'));

        $direccionCompleta = $this->armarDireccionLegible($calle, $numero, $colonia, $municipio, $estado, $cp)
            ?: trim((string) ($data['display_name'] ?? ''));

        return [
            'direccion_completa' => $direccionCompleta,
            'calle' => $calle,
            'numero_exterior' => $numero,
            'colonia' => $colonia,
            'codigo_postal' => strlen($cp) === 5 ? $cp : '',
            'municipio_alcaldia' => $municipio,
            'estado' => $estado,
            'pais' => $pais,
            'lat' => round($lat, 6),
            'lng' => round($lng, 6),
            'fuente' => 'osm',
        ];
    }

    private function armarDireccionLegible(
        string $calle,
        string $numero,
        string $colonia,
        string $municipio,
        string $estado,
        string $cp
    ): string {
        $calleNum = trim($calle . ($numero !== '' ? ' ' . $numero : ''));
        $partes = array_filter([
            $calleNum,
            $colonia !== '' ? 'Col. ' . $colonia : '',
            $municipio,
            $estado,
            strlen($cp) === 5 ? 'C.P. ' . $cp : '',
        ]);

        return implode(', ', $partes);
    }

    /**
     * Convierte una dirección de texto en coordenadas lat/lng (Google -> fallback Nominatim).
     */
    public function geocodeAddress(string $address): ?array
    {
        $address = trim($address);
        if ($address === '') {
            return null;
        }

        $caBundle = base_path('certs/cacert.pem');
        $verify = file_exists($caBundle) ? $caBundle : true;

        if ($this->apiKey !== '') {
            try {
                $resp = Http::withOptions(['verify' => $verify])
                    ->timeout(10)
                    ->get('https://maps.googleapis.com/maps/api/geocode/json', [
                        'address' => $address,
                        'language' => $this->language ?: 'es',
                        'region' => $this->country ?: 'MX',
                        'key' => $this->apiKey,
                    ]);

                if ($resp->successful() && $resp->json('status') === 'OK') {
                    $loc = $resp->json('results.0.geometry.location');
                    if (is_array($loc) && isset($loc['lat'], $loc['lng'])) {
                        return [
                            'lat' => (float) $loc['lat'],
                            'lng' => (float) $loc['lng'],
                        ];
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('Google Geocode falló, intentando fallback Nominatim', ['error' => $e->getMessage()]);
            }
        }

        try {
            $resp = Http::withOptions(['verify' => $verify])
                ->timeout(10)
                ->withHeaders([
                    'User-Agent' => 'SIGESGA/1.0 (+https://www.sigesga.com)',
                    'Accept-Language' => 'es-MX,es;q=0.9',
                ])
                ->get('https://nominatim.openstreetmap.org/search', [
                    'format' => 'jsonv2',
                    'q' => $address,
                    'limit' => 1,
                    'countrycodes' => strtolower($this->country ?: 'mx'),
                ]);

            if ($resp->successful() && is_array($resp->json()) && ! empty($resp->json('0'))) {
                $first = $resp->json('0');
                if (isset($first['lat'], $first['lon'])) {
                    return [
                        'lat' => (float) $first['lat'],
                        'lng' => (float) $first['lon'],
                    ];
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Nominatim Geocode falló', ['error' => $e->getMessage()]);
        }

        return null;
    }

    /**
     * Distancia geodésica en metros entre dos coordenadas (fórmula de Haversine).
     */
    public function distanciaMetros(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $radioTierra = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) * sin($dLat / 2)
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2))
            * sin($dLng / 2) * sin($dLng / 2);
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $radioTierra * $c;
    }
}
