<?php

declare(strict_types=1);

namespace Prospector;

use Prospector\Support\Settings;

/**
 * Find a business's Google Business Profile when a lead is added by hand.
 *
 * Type the company (and the town, if it is a common name), press Find, pick
 * the right listing from what comes back, and its details fill in the blanks
 * on the form: website, main phone, town and state, and a category. The
 * listing itself is kept on the lead too — address, Google category, rating,
 * review count and a link to it on Maps — as context for whoever works it,
 * and as a starting point for the dig that runs once the lead is saved.
 *
 * Two ways to look:
 *
 *   - Google's Places API, when a key is set under Settings. This is the real
 *     listing data: fast (a second), exact, and about 3 cents a search.
 *   - Otherwise, Claude with web search finds the listing the way a person
 *     would. Slower (20-40 seconds) and occasionally incomplete, but it needs
 *     no Google account. The screen says which one answered.
 *
 * Nothing is written anywhere until somebody picks a listing and saves.
 */
final class GoogleBusiness
{
    private const PLACES_URL = 'https://places.googleapis.com';

    private const FIELDS = [
        'places.id',
        'places.displayName',
        'places.formattedAddress',
        'places.addressComponents',
        'places.nationalPhoneNumber',
        'places.websiteUri',
        'places.googleMapsUri',
        'places.rating',
        'places.userRatingCount',
        'places.primaryTypeDisplayName',
        'places.businessStatus',
    ];

    public static function hasPlacesKey(): bool
    {
        return trim(Settings::get('google_places_key')) !== '';
    }

    public static function available(): bool
    {
        return self::hasPlacesKey() || Settings::anthropicKey() !== '';
    }

    /**
     * @return array{ok: bool, source: string, candidates: list<array<string, mixed>>, message: string}
     */
    public static function search(string $query, string $near = ''): array
    {
        $query = trim($query);
        $near = trim($near);

        if (mb_strlen($query) < 2) {
            return ['ok' => false, 'source' => '', 'candidates' => [], 'message' => 'Type the business name first.'];
        }

        if (self::hasPlacesKey()) {
            return self::viaPlaces($query, $near);
        }

        if (Settings::anthropicKey() !== '') {
            return self::viaWebSearch($query, $near);
        }

        return [
            'ok' => false,
            'source' => '',
            'candidates' => [],
            'message' => 'Looking up Google listings needs a Google Places API key or an Anthropic key under Settings.',
        ];
    }

    /**
     * @return array{ok: bool, source: string, candidates: list<array<string, mixed>>, message: string}
     */
    public static function viaPlaces(string $query, string $near = ''): array
    {
        $base = rtrim(getenv('PROSPECTOR_PLACES_BASE') ?: self::PLACES_URL, '/');
        $payload = json_encode([
            'textQuery' => $near !== '' ? $query . ' ' . $near : $query,
            'pageSize' => 5,
            'regionCode' => 'US',
        ]);

        $handle = curl_init($base . '/v1/places:searchText');
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-Goog-Api-Key: ' . trim(Settings::get('google_places_key')),
                'X-Goog-FieldMask: ' . implode(',', self::FIELDS),
            ],
        ]);

        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        if ($body === false || $status === 0) {
            return self::failed('places', 'Could not reach Google: ' . ($error !== '' ? $error : 'no response') . '.');
        }

        $data = json_decode((string) $body, true);

        if ($status >= 400) {
            $why = (string) ($data['error']['message'] ?? ('HTTP ' . $status));
            if ($status === 403 || $status === 400 && str_contains(strtolower($why), 'api key')) {
                $why .= ' Check the Google Places key under Settings, and that the Places API (New) is enabled for it.';
            }

            return self::failed('places', 'Google said: ' . $why);
        }

        $candidates = [];
        foreach ((array) ($data['places'] ?? []) as $place) {
            if (!is_array($place)) {
                continue;
            }
            $candidates[] = self::fromPlace($place);
        }

        return [
            'ok' => true,
            'source' => 'places',
            'candidates' => $candidates,
            'message' => $candidates === [] ? 'Google has no listing matching that. Try adding the town.' : '',
        ];
    }

    /**
     * One Places API result, flattened to what the form and the lead use.
     *
     * @param array<string, mixed> $place
     * @return array<string, mixed>
     */
    public static function fromPlace(array $place): array
    {
        $city = '';
        $state = '';
        foreach ((array) ($place['addressComponents'] ?? []) as $part) {
            $types = (array) ($part['types'] ?? []);
            if (in_array('locality', $types, true)) {
                $city = (string) ($part['longText'] ?? '');
            } elseif ($city === '' && in_array('postal_town', $types, true)) {
                $city = (string) ($part['longText'] ?? '');
            } elseif (in_array('administrative_area_level_1', $types, true)) {
                $state = (string) ($part['shortText'] ?? '');
            }
        }

        return self::clean([
            'place_id' => (string) ($place['id'] ?? ''),
            'name' => (string) ($place['displayName']['text'] ?? ''),
            'address' => (string) ($place['formattedAddress'] ?? ''),
            'city' => $city,
            'state' => $state,
            'phone' => (string) ($place['nationalPhoneNumber'] ?? ''),
            'website' => (string) ($place['websiteUri'] ?? ''),
            'maps_url' => (string) ($place['googleMapsUri'] ?? ''),
            'category' => (string) ($place['primaryTypeDisplayName']['text'] ?? ''),
            'rating' => isset($place['rating']) ? (string) $place['rating'] : '',
            'reviews' => (int) ($place['userRatingCount'] ?? 0),
            'closed' => in_array((string) ($place['businessStatus'] ?? ''), ['CLOSED_PERMANENTLY', 'CLOSED_TEMPORARILY'], true),
        ]);
    }

    /**
     * No Places key: have Claude find the listing with web search.
     *
     * @return array{ok: bool, source: string, candidates: list<array<string, mixed>>, message: string}
     */
    public static function viaWebSearch(string $query, string $near = ''): array
    {
        $system = 'You look up businesses\' Google Business Profile listings for a sales team. '
            . 'Report only what you actually read on a page you opened or in search results — never guess a '
            . 'phone number, address or website. If several businesses match, list each one (up to 5).';

        $prompt = 'Find the Google Business Profile (Google Maps listing) for: ' . $query
            . ($near !== '' ? ' — in or near ' . $near : '') . ".\n"
            . 'For each matching business give its name, full street address, town, two-letter state, main phone, '
            . 'website, Google category, star rating and review count, and its Google Maps URL if you saw one.';

        try {
            $claude = new Claude(Enrich::model(), 'low');
            $research = $claude->research($system, $prompt, [
                'max_searches' => 3,
                'max_fetches' => 2,
                'max_content_tokens' => 2500,
                'max_continuations' => 2,
                'max_tokens' => 2500,
            ]);

            $extract = $claude->extract(
                $system,
                "Here is what you found. Turn it into the structured list; leave a field empty if you did not see it.\n\n"
                    . $research['text'],
                self::schema()
            );
        } catch (\Throwable $e) {
            return self::failed('web', 'The lookup failed: ' . $e->getMessage());
        }

        $candidates = [];
        foreach ((array) (($extract['data'] ?? [])['listings'] ?? []) as $row) {
            if (!is_array($row) || trim((string) ($row['name'] ?? '')) === '') {
                continue;
            }
            $candidates[] = self::clean([
                'place_id' => '',
                'name' => (string) $row['name'],
                'address' => (string) ($row['address'] ?? ''),
                'city' => (string) ($row['city'] ?? ''),
                'state' => (string) ($row['state'] ?? ''),
                'phone' => (string) ($row['phone'] ?? ''),
                'website' => (string) ($row['website'] ?? ''),
                'maps_url' => (string) ($row['maps_url'] ?? ''),
                'category' => (string) ($row['category'] ?? ''),
                'rating' => (string) ($row['rating'] ?? ''),
                'reviews' => (int) ($row['reviews'] ?? 0),
                'closed' => false,
            ]);
        }

        return [
            'ok' => true,
            'source' => 'web',
            'candidates' => array_slice($candidates, 0, 5),
            'message' => $candidates === [] ? 'No listing turned up for that. Try adding the town.' : '',
        ];
    }

    /**
     * Only well-formed values survive: an http(s) website and Maps link, a
     * rating between 1 and 5, a two-letter state.
     *
     * @param array<string, mixed> $c
     * @return array<string, mixed>
     */
    private static function clean(array $c): array
    {
        foreach (['name', 'address', 'city', 'state', 'phone', 'website', 'maps_url', 'category', 'rating', 'place_id'] as $key) {
            $c[$key] = mb_substr(trim((string) ($c[$key] ?? '')), 0, $key === 'maps_url' || $key === 'website' ? 500 : 255);
        }

        foreach (['website', 'maps_url'] as $url) {
            if ($c[$url] !== '' && preg_match('#^https?://#i', $c[$url]) !== 1) {
                $c[$url] = preg_match('#^[a-z0-9.-]+\.[a-z]{2,}(/.*)?$#i', $c[$url]) === 1 && $url === 'website'
                    ? 'https://' . $c[$url]
                    : '';
            }
        }

        $c['state'] = preg_match('/^[A-Za-z]{2}$/', $c['state']) === 1 ? strtoupper($c['state']) : '';

        $rating = (float) $c['rating'];
        $c['rating'] = $rating >= 1 && $rating <= 5 ? rtrim(rtrim(number_format($rating, 1), '0'), '.') : '';
        $c['reviews'] = max(0, (int) ($c['reviews'] ?? 0));
        $c['closed'] = !empty($c['closed']);

        return $c;
    }

    /** @return array<string, mixed> */
    private static function schema(): array
    {
        $string = ['type' => 'string'];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['listings'],
            'properties' => [
                'listings' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['name', 'address', 'city', 'state', 'phone', 'website', 'category', 'rating', 'reviews', 'maps_url'],
                        'properties' => [
                            'name' => $string,
                            'address' => $string,
                            'city' => $string,
                            'state' => $string,
                            'phone' => $string,
                            'website' => $string,
                            'category' => $string,
                            'rating' => $string,
                            'reviews' => ['type' => 'integer'],
                            'maps_url' => $string,
                        ],
                    ],
                ],
            ],
        ];
    }

    /** @return array{ok: bool, source: string, candidates: list<array<string, mixed>>, message: string} */
    private static function failed(string $source, string $why): array
    {
        return ['ok' => false, 'source' => $source, 'candidates' => [], 'message' => $why];
    }
}
