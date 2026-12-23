<?php
/**
 * BeyondTheStay — accommodation photograph fetcher
 * ================================================
 *
 *     php database/fetch_images.php              properties with no photos
 *     php database/fetch_images.php --force      refetch everything
 *     php database/fetch_images.php --per=4      photos per property
 *     php database/fetch_images.php --dry-run    show what it would do
 *     php database/fetch_images.php --provider=pexels
 *
 * TWO PROVIDERS
 *
 *   openverse  no API key, no account. Searches openly-licensed images
 *              from Flickr, museums and similar. Used automatically when
 *              no Pexels key is configured.
 *   pexels     needs a free key in config.php. Better and more
 *              consistent photography, because it is a curated stock
 *              library rather than everything on the open web.
 *
 * WHY IT CACHES TO DISK
 *
 * The obvious approach is to store the remote URL and let the browser
 * load it. Three things go wrong. The app stops working offline. Every
 * page view depends on someone else's server. And the image can be
 * removed at any time, turning a listing into a broken image months
 * after anyone touched the code.
 *
 * So an API is called once, here, deliberately, by a human running a
 * command. The running application never calls it.
 *
 * ON LICENSING
 *
 * Both sources require or request credit. That is what the attribution
 * and source_url columns are for, and property.php displays them. Do not
 * drop the credit because it looks untidy - for the Openverse results it
 * is a licence condition, not a courtesy.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script runs from the command line only.\n");
}

require dirname(__DIR__) . '/app/includes/bootstrap.php';

$options = getopt('', ['force', 'dry-run', 'per::', 'provider::']);
$force   = array_key_exists('force', $options);
$dryRun  = array_key_exists('dry-run', $options);
$perProp = max(1, min(8, (int) ($options['per'] ?? 3)));

$apiKey   = (string) config('images.api_key', '');
$cacheDir = (string) config('images.cache_dir', dirname(__DIR__) . '/public/assets/img/properties');

// A key means Pexels; no key means Openverse. Overridable from the
// command line for testing one against the other.
$provider = (string) ($options['provider'] ?? ($apiKey !== '' ? 'pexels' : 'openverse'));

if (!in_array($provider, ['pexels', 'openverse'], true)) {
    exit("Unknown provider '{$provider}'. Use pexels or openverse.\n");
}
if ($provider === 'pexels' && $apiKey === '') {
    exit("Pexels needs a key in config.php under images.api_key.\nLeave it empty to use Openverse instead, which needs no account.\n");
}

echo "Provider: {$provider}";
echo $provider === 'openverse' ? "  (no API key needed)\n\n" : "\n\n";

if (!is_dir($cacheDir) && !$dryRun && !mkdir($cacheDir, 0775, true) && !is_dir($cacheDir)) {
    exit("Could not create {$cacheDir}\n");
}

/* ── Clear duplicates left by an earlier run ──────────────────────
   The first version of this script could hand the same photograph to
   several properties. Those rows are removed here, keeping the earliest
   one, so the properties that lose an image are picked up as needing one
   again below. The files go too - an orphaned JPEG on disk that nothing
   references is just clutter that gets committed by accident one day.
   ──────────────────────────────────────────────────────────────── */
$dupes = db()->query(
    'SELECT m.id, m.property_id, m.media_url
     FROM property_media m
     JOIN (
         SELECT source_ref, MIN(id) AS keep_id
         FROM property_media
         WHERE source_ref IS NOT NULL
         GROUP BY source_ref
         HAVING COUNT(*) > 1
     ) d ON d.source_ref = (SELECT source_ref FROM property_media WHERE id = m.id)
     WHERE m.id <> d.keep_id'
)->fetchAll();

if ($dupes && !$dryRun) {
    $remove = db()->prepare('DELETE FROM property_media WHERE id = ?');
    $clearedProps = [];

    foreach ($dupes as $dupe) {
        $file = rtrim($cacheDir, '/\\') . DIRECTORY_SEPARATOR . basename((string) $dupe['media_url']);
        if (is_file($file)) {
            @unlink($file);
        }
        $remove->execute([$dupe['id']]);
        $clearedProps[(int) $dupe['property_id']] = true;
    }

    /* A property whose cover image was one of the removed duplicates now
       points at a file that is gone, so it goes back to a placeholder
       until the fetch below gives it something of its own. */
    db()->exec(
        "UPDATE properties p
         SET cover_image = 'property-1.svg'
         WHERE cover_image NOT LIKE '%.svg'
           AND NOT EXISTS (
               SELECT 1 FROM property_media m
               WHERE m.property_id = p.id AND m.media_url = p.cover_image
           )"
    );

    printf("Removed %d duplicate image%s across %d propert%s.\n\n",
        count($dupes),
        count($dupes) === 1 ? '' : 's',
        count($clearedProps),
        count($clearedProps) === 1 ? 'y' : 'ies');
}

/* ── Which properties need photographs ───────────────────────────── */
$sql = 'SELECT p.id, p.title, p.suburb, p.city, p.near_institution,
               COUNT(m.id) AS photo_count
        FROM properties p
        LEFT JOIN property_media m
               ON m.property_id = p.id AND m.media_type = "image"
        GROUP BY p.id';
if (!$force) {
    $sql .= ' HAVING photo_count = 0';
}
$properties = db()->query($sql)->fetchAll();

if (!$properties) {
    echo $force
        ? "No properties in the database. Run database/install.php first.\n"
        : "Every property already has photographs. Use --force to refetch.\n";
    exit(0);
}

printf("%d propert%s to process, up to %d photo%s each.\n\n",
    count($properties),
    count($properties) === 1 ? 'y' : 'ies',
    $perProp,
    $perProp === 1 ? '' : 's');

$downloaded = $skipped = $failed = 0;

/* Every image reference already in the database, loaded once. Without
   this, two properties whose searches overlap end up showing the same
   room - which is exactly what happened on the first run. */
$usedRefs = array_flip(
    db()->query('SELECT source_ref FROM property_media WHERE source_ref IS NOT NULL')
        ->fetchAll(PDO::FETCH_COLUMN)
);

foreach ($properties as $property) {
    $query = buildSearchQuery($property);
    printf("· %s\n  search: \"%s\"\n", $property['title'], $query);

    try {
        $page    = (intdiv((int) $property['id'], 8) % 4) + 1;
        $results = searchImages($provider, $apiKey, $query, 20, $page);
    } catch (RuntimeException $e) {
        fwrite(STDERR, "  ! search failed: {$e->getMessage()}\n\n");
        $failed++;
        continue;
    }

    if (!$results) {
        echo "  ! no results\n\n";
        $failed++;
        continue;
    }

    $saved = 0;
    foreach ($results as $image) {
        if ($saved >= $perProp) {
            break;
        }

        // Globally unique, not just unique per property.
        if (isset($usedRefs[$image['id']])) {
            $skipped++;
            continue;
        }

        $filename    = sprintf('property-%d-%s.jpg', $property['id'], substr($image['id'], 0, 24));
        $destination = rtrim($cacheDir, '/\\') . DIRECTORY_SEPARATOR . $filename;

        if ($dryRun) {
            echo "  would save {$filename}  ({$image['credit']})\n";
            $saved++;
            continue;
        }

        /* Openverse indexes records whose "url" is an HTML page, a PDF or
           a dead link. Checking the first bytes for a JPEG, PNG, GIF or
           WebP signature is cheaper and more reliable than trusting the
           content type a random web host reports. */
        $bytes = httpGet($image['url']);
        if ($bytes !== null && !looksLikeImage($bytes)) {
            $bytes = null;
        }

        /* Under 2 KB is not a photograph - it is an error page, a
           placeholder, or a redirect that was followed somewhere
           unhelpful. Writing it would produce a listing with a broken
           image that looks like a bug in the application. */
        if ($bytes === null || strlen($bytes) < 2048) {
            fwrite(STDERR, "  ! download failed: {$image['url']}\n");
            $failed++;
            continue;
        }

        file_put_contents($destination, $bytes);

        db()->prepare(
            'INSERT INTO property_media
                (property_id, media_type, media_url, caption, sort_order,
                 source, source_ref, attribution, source_url)
             VALUES (?, "image", ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $property['id'],
            $filename,
            $property['title'],
            $saved,
            $provider,
            $image['id'],
            $image['credit'],
            $image['source_url'],
        ]);

        printf("  saved %s (%s KB) — %s\n",
            $filename, number_format(strlen($bytes) / 1024, 0), $image['credit']);

        $usedRefs[$image['id']] = true;
        $saved++;
        $downloaded++;

        /* Openverse throttles anonymous clients at roughly twenty
           requests a minute. Three seconds between properties keeps us
           under that without needing to handle a 429 mid-run. */
        usleep($provider === 'openverse' ? 1_200_000 : 300_000);
    }

    // The first photograph becomes the card image.
    if ($saved > 0 && !$dryRun) {
        $first = db()->prepare(
            'SELECT media_url FROM property_media
             WHERE property_id = ? AND media_type = "image"
             ORDER BY sort_order, id LIMIT 1'
        );
        $first->execute([$property['id']]);
        if ($cover = $first->fetchColumn()) {
            db()->prepare('UPDATE properties SET cover_image = ? WHERE id = ?')
                ->execute([$cover, $property['id']]);
        }
    }

    echo "\n";
    if ($provider === 'openverse') {
        sleep(2);
    }
}

printf("Done. %d downloaded, %d already present, %d failed.\n", $downloaded, $skipped, $failed);
if ($downloaded > 0) {
    echo "Images are in {$cacheDir}. They are gitignored - regenerate rather than commit them.\n";
}


/* ═══════════════════════════════════════════════════════════════════════
   Search
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * Normalised search across both providers.
 *
 * @return array<int, array{id:string, url:string, credit:string, source_url:string}>
 * @throws RuntimeException
 */
function searchImages(string $provider, string $apiKey, string $query, int $count, int $page): array
{
    return $provider === 'pexels'
        ? pexelsSearch($apiKey, $query, $count, $page)
        : openverseSearch($query, $count, $page);
}

/**
 * Openverse. No key, no account.
 *
 * @throws RuntimeException
 */
function openverseSearch(string $query, int $count, int $page): array
{
    /* Anonymous clients are capped at a page size of 20; asking for more
       is refused outright rather than trimmed. */
    $url = 'https://api.openverse.org/v1/images/?' . http_build_query([
        'q'            => $query,
        'page_size'    => min(20, $count),
        'page'         => max(1, $page),
        'license_type' => 'commercial',   // usable, with credit
        'mature'       => 'false',
    ]);

    $body = httpGet($url, ['Accept: application/json']);
    if ($body === null) {
        throw new RuntimeException('no response from Openverse (it may be rate limiting - try again in a minute)');
    }

    $data = json_decode($body, true);
    if (!is_array($data)) {
        throw new RuntimeException('Openverse returned something that is not JSON');
    }
    if (isset($data['detail'])) {
        throw new RuntimeException((string) $data['detail']);
    }

    $out = [];
    foreach ($data['results'] ?? [] as $item) {
        // Some records carry no direct file, only a landing page.
        $file = $item['url'] ?? null;
        if (!$file) {
            continue;
        }

        $creator = trim((string) ($item['creator'] ?? '')) ?: 'Unknown';
        $licence = strtoupper((string) ($item['license'] ?? ''));

        $out[] = [
            'id'         => (string) ($item['id'] ?? md5($file)),
            'url'        => (string) $file,
            // The licence belongs in the credit line, not just the name -
            // "CC BY" is part of what attribution means here.
            'credit'     => $licence !== '' ? "{$creator} ({$licence})" : $creator,
            'source_url' => (string) ($item['foreign_landing_url'] ?? $file),
        ];
    }

    return $out;
}

/**
 * Pexels. Needs a key.
 *
 * @throws RuntimeException
 */
function pexelsSearch(string $apiKey, string $query, int $count, int $page): array
{
    $url = 'https://api.pexels.com/v1/search?' . http_build_query([
        'query'       => $query,
        'per_page'    => min(80, $count),
        'page'        => max(1, $page),
        'orientation' => 'landscape',
    ]);

    $body = httpGet($url, ['Authorization: ' . $apiKey]);
    if ($body === null) {
        throw new RuntimeException('no response from Pexels');
    }

    $data = json_decode($body, true);
    if (!is_array($data)) {
        throw new RuntimeException('Pexels returned something that is not JSON');
    }
    if (isset($data['error'])) {
        throw new RuntimeException((string) $data['error']);
    }

    $out = [];
    foreach ($data['photos'] ?? [] as $photo) {
        $src  = $photo['src'] ?? [];
        $file = $src['large'] ?? $src['medium'] ?? $src['original'] ?? null;
        if (!$file) {
            continue;
        }

        $out[] = [
            'id'         => (string) ($photo['id'] ?? md5((string) $file)),
            'url'        => (string) $file,
            'credit'     => (string) ($photo['photographer'] ?? 'Pexels contributor'),
            'source_url' => (string) ($photo['url'] ?? 'https://www.pexels.com'),
        ];
    }

    return $out;
}


/* ═══════════════════════════════════════════════════════════════════════
   Helpers
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * Build a search phrase from what we know about the property.
 *
 * "student accommodation" alone returns lecture halls and graduation
 * photographs. These phrasings pull towards something that could
 * plausibly be the advertised room, and rotating through them by id
 * stops forty listings sharing four pictures. The id is stable, so a
 * property keeps its own look between runs.
 */
function buildSearchQuery(array $property): string
{
    /* Twenty-four phrasings rather than eight. With thirty-six properties
       the short list guaranteed collisions - id 4 and id 36 landed on the
       same phrase AND the same result page, so they got the same picture. */
    $angles = [
        'modern apartment bedroom interior',
        'studio apartment living room',
        'dormitory room interior',
        'shared house kitchen interior',
        'minimal bedroom natural light',
        'student residence common room',
        'apartment building exterior',
        'bedroom desk study lamp',
        'small flat interior furnished',
        'single bed room window',
        'communal lounge sofa',
        'student kitchen cupboards',
        'tidy bedroom wooden floor',
        'bright living room curtains',
        'block of flats facade',
        'study desk chair bookshelf',
        'bunk beds room',
        'apartment hallway doors',
        'kitchenette small apartment',
        'bedroom wardrobe mirror',
        'lounge coffee table rug',
        'modern bathroom shower tiles',
        'balcony apartment chairs',
        'residence entrance lobby',
    ];

    return $angles[((int) $property['id']) % count($angles)];
}

/**
 * Does this look like image data?
 *
 * Magic numbers, not file extensions or content types - both of those
 * are claims made by whoever is serving the file, and an HTML error page
 * served as image/jpeg is common enough to matter.
 */
function looksLikeImage(string $bytes): bool
{
    if (strlen($bytes) < 12) {
        return false;
    }

    return str_starts_with($bytes, "\xFF\xD8\xFF")                              // JPEG
        || str_starts_with($bytes, "\x89PNG\r\n\x1A\n")                         // PNG
        || str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a') // GIF
        || (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP');  // WebP
}

function mediaExists(int $propertyId, string $provider, string $ref): bool
{
    $stmt = db()->prepare(
        'SELECT 1 FROM property_media WHERE property_id = ? AND source_ref = ? LIMIT 1'
    );
    $stmt->execute([$propertyId, $ref]);

    return (bool) $stmt->fetchColumn();
}

/**
 * A plain GET. cURL when available - it is, in XAMPP - with the stream
 * wrapper as a fallback.
 */
function httpGet(string $url, array $headers = []): ?string
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_USERAGENT      => 'BeyondTheStay/1.0 (local development)',
        ]);
        $body   = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ($body !== false && $status >= 200 && $status < 300) ? $body : null;
    }

    $context = stream_context_create(['http' => [
        'method'  => 'GET',
        'header'  => implode("\r\n", $headers),
        'timeout' => 30,
    ]]);
    $body = @file_get_contents($url, false, $context);

    return $body === false ? null : $body;
}
