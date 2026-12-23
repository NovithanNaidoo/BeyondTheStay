<?php
/**
 * Seed student accommodation across South Africa.
 * ===============================================
 *
 *     C:\xampp\php\php.exe database\seed_properties.php
 *
 * Idempotent: a property is matched on its title and skipped if already
 * present, so running this twice does not produce forty duplicates.
 *
 * ON THE DATA
 *
 * The suburbs, cities and institutions are real, and the rents are in the
 * range South African student accommodation actually advertises at - from
 * about R2 800 for a shared room in Mthatha to R9 500 for a Sea Point
 * studio. The buildings themselves are invented. Inventing a plausible
 * price next to a real suburb is the point: a listing that says R1 200 for
 * Rondebosch tells anyone local that nothing here was thought about.
 *
 * Addresses are street-level but fictional, and the application does not
 * show them publicly until a booking is accepted.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script runs from the command line only.\n");
}

require dirname(__DIR__) . '/app/includes/bootstrap.php';

$pdo = db();

// Everything is attached to the demo landlord. A real platform would have
// many; this is a seed, and inventing forty landlord accounts adds noise
// without adding anything to look at.
$landlordId = (int) $pdo->query(
    "SELECT id FROM users WHERE role = 'landlord' ORDER BY id LIMIT 1"
)->fetchColumn();

if (!$landlordId) {
    exit("No landlord account found. Run database/install.php first.\n");
}

/**
 * title, description, address, suburb, city, province, institution,
 * rent, deposit, rooms, instant_book, nsfas, rating, amenities
 */
$properties = [

    // ── Cape Town ────────────────────────────────────────────────────
    ['Obz Square Studios', 'Compact self-catering studios a short walk from the Jammie Shuttle route, with fibre throughout and a rooftop study deck.', '14 Lower Main Road', 'Observatory', 'Cape Town', 'Western Cape', 'University of Cape Town', 6400, 6400, 7, 1, 1, 4.7, ['Uncapped fibre', 'Furnished room', 'Study deck', 'Laundry', 'Controlled access', 'Shuttle route']],
    ['Rondebosch Garden Rooms', 'Single rooms in a converted Victorian house with a shared kitchen, large garden and off-street parking.', '8 Camp Ground Road', 'Rondebosch', 'Cape Town', 'Western Cape', 'University of Cape Town', 5900, 5900, 4, 0, 1, 4.5, ['Garden', 'Shared kitchen', 'Off-street parking', 'Wi-Fi', 'Weekly cleaning']],
    ['Mowbray Campus Rooms', 'Affordable shared rooms close to rail and bus links, with a dedicated study room and a live-in resident assistant.', '42 Main Road', 'Mowbray', 'Cape Town', 'Western Cape', 'University of Cape Town', 4800, 4800, 9, 0, 1, 4.3, ['Study room', 'Public transport', 'Furnished room', 'Laundry', 'Wi-Fi', 'CCTV']],
    ['Bellville Student Village', 'Purpose-built student housing beside the Bellville campus, with backup power and a 24-hour gatehouse.', '120 Voortrekker Road', 'Bellville', 'Cape Town', 'Western Cape', 'Cape Peninsula University of Technology', 4200, 4200, 14, 1, 1, 4.4, ['Backup power', '24-hour security', 'Furnished room', 'Communal kitchen', 'Wi-Fi', 'Bicycle storage']],
    ['Sea Point Loft Studios', 'Bright self-contained studios two blocks from the promenade. Quiet building, mostly postgraduate residents.', '31 Regent Road', 'Sea Point', 'Cape Town', 'Western Cape', 'University of Cape Town', 9500, 9500, 2, 0, 0, 4.8, ['Sea view', 'Private bathroom', 'Kitchenette', 'Gym access', 'Fibre', 'Secure parking']],
    ['Stellenbosch Dorp Street Rooms', 'Rooms in a restored townhouse in the historic centre, walking distance to the Neelsie and most faculties.', '55 Dorp Street', 'Stellenbosch Central', 'Stellenbosch', 'Western Cape', 'Stellenbosch University', 6800, 6800, 5, 1, 0, 4.6, ['Walk to campus', 'Furnished room', 'Study lounge', 'Garden', 'Fibre', 'Braai area']],

    // ── Johannesburg ─────────────────────────────────────────────────
    ['Braamfontein Studio Living', 'Compact private studios within walking distance of major campuses and transport routes. Each unit includes a kitchenette and en-suite bathroom.', '77 Juta Street', 'Braamfontein', 'Johannesburg', 'Gauteng', 'University of the Witwatersrand', 6100, 6100, 4, 0, 1, 4.6, ['Private studio', 'En-suite bathroom', 'Kitchenette', '24-hour security', 'Wi-Fi', 'On-site manager']],
    ['Parktown Ridge Residence', 'Secure residence on the ridge with a shuttle to the medical campus, catered weekday meals and a quiet-hours policy.', '19 St Andrews Road', 'Parktown', 'Johannesburg', 'Gauteng', 'University of the Witwatersrand', 7200, 7200, 8, 1, 1, 4.7, ['Catered meals', 'Campus shuttle', 'Study hall', 'Backup power', 'Laundry', '24-hour security']],
    ['Auckland Park Commons', 'Shared flats a few minutes from the Kingsway campus, with a communal courtyard and covered parking.', '4 Ditton Avenue', 'Auckland Park', 'Johannesburg', 'Gauteng', 'University of Johannesburg', 5400, 5400, 11, 1, 1, 4.4, ['Covered parking', 'Communal courtyard', 'Furnished room', 'Fibre', 'Laundry']],
    ['Doornfontein Campus Lofts', 'Industrial-conversion lofts opposite the Doornfontein campus, with controlled access and a rooftop study space.', '26 Beit Street', 'Doornfontein', 'Johannesburg', 'Gauteng', 'University of Johannesburg', 4600, 4600, 16, 1, 1, 4.2, ['Rooftop study space', 'Controlled access', 'Furnished room', 'Wi-Fi', 'Backup water']],
    ['Melville Student House', 'Six rooms in a double-storey house on a quiet street, shared kitchen and a large garden. Suits postgraduates.', '12 Fourth Avenue', 'Melville', 'Johannesburg', 'Gauteng', 'University of Johannesburg', 5800, 5800, 3, 0, 0, 4.5, ['Garden', 'Shared kitchen', 'Pet friendly', 'Fibre', 'Off-street parking']],

    // ── Pretoria ─────────────────────────────────────────────────────
    ['Emerald House Hatfield', 'A professionally managed student residence with quiet study zones, furnished rooms, controlled access and a verified visual walkthrough.', '18 Festival Street', 'Hatfield', 'Pretoria', 'Gauteng', 'University of Pretoria', 5200, 5200, 8, 1, 1, 4.8, ['Uncapped Wi-Fi', 'Furnished room', 'Study lounge', 'Laundry', 'Controlled access', 'Backup power']],
    ['Hillcrest Residence', 'Walking distance to the Hatfield campus and the Gautrain, with a swimming pool and weekly room servicing.', '233 Lynnwood Road', 'Hillcrest', 'Pretoria', 'Gauteng', 'University of Pretoria', 6300, 6300, 6, 0, 1, 4.6, ['Swimming pool', 'Weekly servicing', 'Gautrain nearby', 'Fibre', 'Study room', 'Security']],
    ['Sunnyside Student Flats', 'Affordable one- and two-bed flats on a main transport route, popular with first-years on NSFAS.', '301 Esselen Street', 'Sunnyside', 'Pretoria', 'Gauteng', 'University of Pretoria', 3600, 3600, 20, 1, 1, 4.0, ['Public transport', 'Furnished room', 'Prepaid electricity', 'Wi-Fi', 'Laundry']],
    ['Pretoria West Campus Rooms', 'Shared rooms minutes from the Pretoria West campus, with a study centre and secure bicycle storage.', '88 Transoranje Road', 'Pretoria West', 'Pretoria', 'Gauteng', 'Tshwane University of Technology', 3200, 3200, 18, 0, 1, 3.9, ['Study centre', 'Bicycle storage', 'Furnished room', 'Wi-Fi', 'CCTV']],
    ['Soshanguve Student Commons', 'Purpose-built accommodation beside the Soshanguve South campus, with backup power and a shuttle service.', '2144 Block H', 'Soshanguve', 'Pretoria', 'Gauteng', 'Tshwane University of Technology', 2900, 2900, 24, 1, 1, 4.1, ['Campus shuttle', 'Backup power', 'Furnished room', 'Communal kitchen', 'Wi-Fi']],

    // ── Durban ───────────────────────────────────────────────────────
    ['Durban North Student Lofts', 'Bright shared lofts with modern communal areas, secure parking and scheduled shuttle access to nearby campuses.', '12 Riverside Road', 'Durban North', 'Durban', 'KwaZulu-Natal', 'Varsity College Durban North', 4550, 3000, 11, 1, 0, 4.7, ['Shuttle service', 'Secure parking', 'Communal kitchen', 'Furnished room', 'Wi-Fi', 'Outdoor courtyard']],
    ['Glenwood Garden Residence', 'Rooms in a quiet Glenwood home a short walk from the Howard College campus, with a large shaded garden.', '46 Bulwer Road', 'Glenwood', 'Durban', 'KwaZulu-Natal', 'University of KwaZulu-Natal', 4300, 4300, 6, 0, 1, 4.5, ['Walk to campus', 'Garden', 'Shared kitchen', 'Fibre', 'Off-street parking']],
    ['Westville Campus Village', 'Self-catering units next to the Westville campus, with backup water, a gym and 24-hour access control.', '7 University Road', 'Westville', 'Durban', 'KwaZulu-Natal', 'University of KwaZulu-Natal', 5100, 5100, 10, 1, 1, 4.6, ['Gym', 'Backup water', 'Access control', 'Self-catering', 'Fibre', 'Laundry']],
    ['Berea Student Rooms', 'Affordable rooms on the Berea ridge, on the bus route to the Durban University of Technology city campus.', '155 Musgrave Road', 'Berea', 'Durban', 'KwaZulu-Natal', 'Durban University of Technology', 3400, 3400, 15, 0, 1, 4.0, ['Bus route', 'Furnished room', 'Prepaid electricity', 'Wi-Fi', 'Communal lounge']],
    ['Umbilo Residence', 'Purpose-built student residence close to the Steve Biko campus, with a study hall and catered options.', '240 Umbilo Road', 'Umbilo', 'Durban', 'KwaZulu-Natal', 'Durban University of Technology', 3800, 3800, 19, 1, 1, 4.2, ['Catered option', 'Study hall', 'Furnished room', '24-hour security', 'Wi-Fi']],

    // ── Gqeberha ─────────────────────────────────────────────────────
    ['Summerstrand Beach Residence', 'Modern rooms a few hundred metres from the South Campus and the beachfront, with secure parking.', '16 Second Avenue', 'Summerstrand', 'Gqeberha', 'Eastern Cape', 'Nelson Mandela University', 4900, 4900, 8, 1, 1, 4.6, ['Near beach', 'Secure parking', 'Furnished room', 'Fibre', 'Braai area', 'Laundry']],
    ['Humewood Student Flats', 'Self-catering flats on the bus route, popular with second-years and above.', '9 Brookes Hill Drive', 'Humewood', 'Gqeberha', 'Eastern Cape', 'Nelson Mandela University', 4100, 4100, 6, 0, 1, 4.3, ['Self-catering', 'Bus route', 'Furnished room', 'Wi-Fi', 'Communal lounge']],

    // ── Bloemfontein ─────────────────────────────────────────────────
    ['Universitas Student Homes', 'Rooms in a quiet residential street adjoining the main campus, with a study room and off-street parking.', '24 Furstenburg Road', 'Universitas', 'Bloemfontein', 'Free State', 'University of the Free State', 3900, 3900, 9, 1, 1, 4.4, ['Walk to campus', 'Study room', 'Off-street parking', 'Fibre', 'Laundry']],
    ['Brandwag Residence', 'Catered residence a short walk from campus, with weekday meals and a quiet-hours policy during exams.', '101 Nelson Mandela Drive', 'Brandwag', 'Bloemfontein', 'Free State', 'University of the Free State', 4700, 4700, 12, 0, 1, 4.5, ['Catered meals', 'Exam quiet hours', 'Furnished room', 'Security', 'Wi-Fi']],
    ['Langenhoven Park Flats', 'Two-bed flats shared between students, with prepaid utilities and a communal braai area.', '18 Jan Spies Street', 'Langenhoven Park', 'Bloemfontein', 'Free State', 'Central University of Technology', 3300, 3300, 14, 1, 1, 4.0, ['Prepaid utilities', 'Braai area', 'Furnished room', 'Wi-Fi', 'Parking']],

    // ── Potchefstroom ────────────────────────────────────────────────
    ['Potch Campus Rooms', 'Single rooms in a student house two streets from the campus gate, with fibre and a shared study space.', '73 Borcherd Street', 'Potchefstroom Central', 'Potchefstroom', 'North West', 'North-West University', 4000, 4000, 7, 1, 1, 4.5, ['Walk to campus', 'Shared study space', 'Fibre', 'Furnished room', 'Garden']],
    ['Bult Student Village', 'Popular Bult-area complex with a pool, braai facilities and controlled access.', '12 Esselen Street', 'Die Bult', 'Potchefstroom', 'North West', 'North-West University', 4800, 4800, 10, 1, 0, 4.6, ['Swimming pool', 'Braai facilities', 'Controlled access', 'Fibre', 'Parking']],

    // ── Makhanda ─────────────────────────────────────────────────────
    ['High Street Digs', 'Rooms in a classic Makhanda house on High Street, minutes from the library and the Drostdy Arch.', '88 High Street', 'Makhanda Central', 'Makhanda', 'Eastern Cape', 'Rhodes University', 4400, 4400, 5, 0, 1, 4.7, ['Walk to campus', 'Shared kitchen', 'Fireplace', 'Fibre', 'Garden']],
    ['Sunnyside Makhanda Rooms', 'Quiet rooms in a residential street, suited to postgraduates, with a study and a large garden.', '21 Somerset Street', 'Sunnyside', 'Makhanda', 'Eastern Cape', 'Rhodes University', 3800, 3800, 4, 0, 1, 4.4, ['Quiet street', 'Study', 'Garden', 'Wi-Fi', 'Off-street parking']],

    // ── Mbombela ─────────────────────────────────────────────────────
    ['Mbombela Student Commons', 'Purpose-built accommodation near the Mbombela campus, with backup power and a shuttle service.', '14 Madiba Drive', 'Sonheuwel', 'Mbombela', 'Mpumalanga', 'University of Mpumalanga', 3500, 3500, 16, 1, 1, 4.2, ['Campus shuttle', 'Backup power', 'Furnished room', 'Communal kitchen', 'Wi-Fi']],

    // ── Polokwane ────────────────────────────────────────────────────
    ['Polokwane Central Rooms', 'Affordable rooms near the CBD and on the main taxi route to campus, with prepaid electricity.', '45 Church Street', 'Polokwane Central', 'Polokwane', 'Limpopo', 'University of Limpopo', 3100, 3100, 13, 0, 1, 3.9, ['Taxi route', 'Prepaid electricity', 'Furnished room', 'Wi-Fi', 'CCTV']],

    // ── Kimberley ────────────────────────────────────────────────────
    ['Kimberley Campus Residence', 'Rooms a short walk from the Sol Plaatje campus, with a study hall and 24-hour security.', '9 Chapel Street', 'Kimberley Central', 'Kimberley', 'Northern Cape', 'Sol Plaatje University', 3400, 3400, 11, 1, 1, 4.1, ['Walk to campus', 'Study hall', '24-hour security', 'Furnished room', 'Wi-Fi']],

    // ── East London and Mthatha ──────────────────────────────────────
    ['Southernwood Student House', 'Rooms in a large house near the East London campus, with a shared kitchen and secure parking.', '32 Gladstone Street', 'Southernwood', 'East London', 'Eastern Cape', 'Walter Sisulu University', 3200, 3200, 10, 0, 1, 4.0, ['Shared kitchen', 'Secure parking', 'Furnished room', 'Wi-Fi', 'Laundry']],
    ['Mthatha Campus Rooms', 'Shared rooms close to the Nelson Mandela Drive campus, with a study centre and backup water.', '77 Victoria Street', 'Mthatha Central', 'Mthatha', 'Eastern Cape', 'Walter Sisulu University', 2800, 2800, 22, 1, 1, 3.8, ['Study centre', 'Backup water', 'Furnished room', 'Wi-Fi', 'Security']],

    // ── Empangeni ────────────────────────────────────────────────────
    ['Empangeni Student Village', 'Self-catering units on the shuttle route to the KwaDlangezwa campus, with backup power.', '5 Turnbull Street', 'Empangeni Central', 'Empangeni', 'KwaZulu-Natal', 'University of Zululand', 3300, 3300, 17, 1, 1, 4.1, ['Campus shuttle', 'Backup power', 'Self-catering', 'Wi-Fi', 'Parking']],
];

$inserted = 0;
$skipped  = 0;

$exists = $pdo->prepare('SELECT id FROM properties WHERE title = ? LIMIT 1');

$insert = $pdo->prepare(
    'INSERT INTO properties
        (landlord_id, title, description, address_line, suburb, city, province,
         near_institution, monthly_rent, deposit_amount, available_rooms,
         instant_book, nsfas_accredited, rating, cover_image, amenities_json,
         status, verified_at, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "published", NOW(), NOW())'
);

foreach ($properties as $i => $p) {
    [$title, $description, $address, $suburb, $city, $province, $institution,
     $rent, $deposit, $rooms, $instant, $nsfas, $rating, $amenities] = $p;

    $exists->execute([$title]);
    if ($exists->fetchColumn()) {
        $skipped++;
        continue;
    }

    // Cycle the four bundled placeholders so the grid is not one repeated
    // image before the real photographs are fetched.
    $cover = 'property-' . (($i % 4) + 1) . '.svg';

    $insert->execute([
        $landlordId, $title, $description, $address, $suburb, $city, $province,
        $institution, $rent, $deposit, $rooms, $instant, $nsfas, $rating,
        $cover, json_encode($amenities, JSON_UNESCAPED_UNICODE),
    ]);

    $inserted++;
}

$total  = (int) $pdo->query('SELECT COUNT(*) FROM properties')->fetchColumn();
$cities = (int) $pdo->query('SELECT COUNT(DISTINCT city) FROM properties')->fetchColumn();

echo "Inserted {$inserted}, skipped {$skipped} already present.\n";
echo "The database now holds {$total} properties across {$cities} cities.\n\n";
echo "Next: fetch real photographs with\n";
echo "  php database/fetch_images.php\n";
