<?php

namespace App\Support\Geo;

use Illuminate\Support\Facades\Log;

class CityResolver
{
    /**
     * In-memory cache keyed by resolved file path and modification time.
     *
     * @var array<string, list<array{name: string, bbox: array{0: float, 1: float, 2: float, 3: float}, polygons: list<list<list<array{0: float, 1: float}>>>}>>
     */
    private static array $cache = [];

    private string $dataPath;

    public function __construct(?string $dataPath = null)
    {
        $this->dataPath = $dataPath ?? storage_path('app/geo/cities.json');
    }

    /**
     * Resolve the province name containing the given latitude and longitude.
     */
    public function resolve(float $latitude, float $longitude): ?string
    {
        if (! is_finite($latitude) || ! is_finite($longitude)) {
            return null;
        }

        foreach ($this->loadRegions() as $region) {
            [$minLng, $minLat, $maxLng, $maxLat] = $region['bbox'];

            if (
                $longitude < $minLng || $longitude > $maxLng ||
                $latitude < $minLat || $latitude > $maxLat
            ) {
                continue;
            }

            foreach ($region['polygons'] as $rings) {
                if ($this->pointInPolygon($longitude, $latitude, $rings)) {
                    return $region['name'];
                }
            }
        }

        return null;
    }

    /**
     * Return all normalized province names available in the geo dataset.
     *
     * @return list<string>
     */
    public function provinces(): array
    {
        $names = array_values(array_unique(array_map(
            fn (array $region): string => $region['name'],
            $this->loadRegions(),
        )));

        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * @return list<array{name: string, bbox: array{0: float, 1: float, 2: float, 3: float}, polygons: list<list<list<array{0: float, 1: float}>>>}>
     */
    private function loadRegions(): array
    {
        if (! is_file($this->dataPath)) {
            Log::warning('Geo data file is missing for province resolution', [
                'path' => $this->dataPath,
            ]);

            return [];
        }

        $mtime = @filemtime($this->dataPath);
        $cacheKey = $this->dataPath.'@'.($mtime !== false ? $mtime : '0');

        if (isset(self::$cache[$cacheKey])) {
            return self::$cache[$cacheKey];
        }

        $contents = file_get_contents($this->dataPath);

        if ($contents === false) {
            Log::warning('Geo data file could not be read for province resolution', [
                'path' => $this->dataPath,
            ]);

            return [];
        }

        $raw = json_decode($contents, true);

        if (! is_array($raw)) {
            Log::warning('Geo data file contains invalid JSON for province resolution', [
                'path' => $this->dataPath,
                'error' => json_last_error_msg(),
            ]);

            return [];
        }

        $regions = [];

        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }

            $name = $this->normalizeName((string) ($item['name'] ?? ''));
            $polygons = $this->parseWktPolygons((string) ($item['geometry'] ?? ''));

            if ($name === '' || $polygons === []) {
                continue;
            }

            $minLng = INF;
            $minLat = INF;
            $maxLng = -INF;
            $maxLat = -INF;

            foreach ($polygons as $rings) {
                foreach ($rings[0] as [$lng, $lat]) {
                    if ($lng < $minLng) {
                        $minLng = $lng;
                    }
                    if ($lng > $maxLng) {
                        $maxLng = $lng;
                    }
                    if ($lat < $minLat) {
                        $minLat = $lat;
                    }
                    if ($lat > $maxLat) {
                        $maxLat = $lat;
                    }
                }
            }

            $regions[] = [
                'name' => $name,
                'bbox' => [$minLng, $minLat, $maxLng, $maxLat],
                'polygons' => $polygons,
            ];
        }

        self::$cache = [$cacheKey => $regions];

        return $regions;
    }

    private function normalizeName(string $name): string
    {
        $trimmed = trim($name);

        return trim((string) preg_replace('/^استان\s+/u', '', $trimmed));
    }

    /**
     * @return list<list<list<array{0: float, 1: float}>>>
     */
    private function parseWktPolygons(string $wkt): array
    {
        $wkt = trim($wkt);
        $open = strpos($wkt, '(');
        $close = strrpos($wkt, ')');

        if ($open === false || $close === false || $close <= $open) {
            return [];
        }

        $body = substr($wkt, $open + 1, $close - $open - 1);

        if (stripos($wkt, 'POLYGON') === 0) {
            $rings = $this->parseRings($body);

            return $rings !== [] ? [$rings] : [];
        }

        if (stripos($wkt, 'MULTIPOLYGON') === 0) {
            preg_match_all('/\((?:\s*\([^()]+\)\s*,?)+\)/s', $body, $polyMatches);

            $polygons = [];

            foreach ($polyMatches[0] as $polygonBody) {
                $inner = substr($polygonBody, 1, -1);
                $rings = $this->parseRings($inner);

                if ($rings !== []) {
                    $polygons[] = $rings;
                }
            }

            return $polygons;
        }

        return [];
    }

    /**
     * @return list<list<array{0: float, 1: float}>>
     */
    private function parseRings(string $body): array
    {
        preg_match_all('/\(([^()]+)\)/', $body, $matches);

        $rings = [];

        foreach ($matches[1] as $ringString) {
            $points = [];

            foreach (explode(',', $ringString) as $pair) {
                $parts = preg_split('/\s+/', trim($pair));

                if ($parts !== false && count($parts) >= 2 && is_numeric($parts[0]) && is_numeric($parts[1])) {
                    $points[] = [(float) $parts[0], (float) $parts[1]];
                }
            }

            if (count($points) >= 3) {
                $rings[] = $points;
            }
        }

        return $rings;
    }

    /**
     * @param  list<list<array{0: float, 1: float}>>  $rings
     */
    private function pointInPolygon(float $lng, float $lat, array $rings): bool
    {
        if (! isset($rings[0]) || ! $this->pointInRing($lng, $lat, $rings[0])) {
            return false;
        }

        $ringCount = count($rings);

        for ($r = 1; $r < $ringCount; $r++) {
            if ($this->pointInRing($lng, $lat, $rings[$r])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<array{0: float, 1: float}>  $ring
     */
    private function pointInRing(float $lng, float $lat, array $ring): bool
    {
        $inside = false;
        $count = count($ring);

        for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
            [$xi, $yi] = $ring[$i];
            [$xj, $yj] = $ring[$j];

            if (($yi > $lat) === ($yj > $lat)) {
                continue;
            }

            $dy = $yj - $yi;

            if ($lng < ($xj - $xi) * ($lat - $yi) / ($dy != 0.0 ? $dy : 1e-12) + $xi) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }
}
