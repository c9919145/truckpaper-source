<?php
/**
 * CLI generator: appends N synthetic listings to MySQL (balanced across every
 * category in site_meta) and regenerates js/data.js.
 *
 * Reuses existing local image folders under assets/img/<id>/ so the generated
 * cards render fully offline. Images are APFS-cloned (cp -c), so 100 listings
 * cost ~0 bytes instead of ~200 MB.
 *
 * Ids are allocated from GEN_ID_BASE, a reserved high range this script owns.
 * --replace wipes that range first (rows, cloned image folders, and the
 * data/tp_data.json mirror) so a re-run is idempotent instead of doubling up.
 *
 * Usage:
 *   php scripts/generate_listings.php [count] [--seed=N] [--dry-run] [--replace]
 */
declare(strict_types=1);

/* Reserved id range for generated listings. Real ids top out well below it. */
const GEN_ID_BASE = 270000001;

/* Shared contact details stamped on every generated listing. These used to be
 * derived per dealer from $DEALER_CONTACT; the generated inventory is now
 * published under one contact, so the value is defined once here. */
const GEN_CONTACT_PHONE = '+1 913-489-7118';
const GEN_CONTACT_EMAIL = 'c9919145@gmail.com';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../admin/inc/bootstrap.php';
require_once __DIR__ . '/../admin/inc/migrations.php';

/* ------------------------------------------------------------------ */
/* args                                                                */
/* ------------------------------------------------------------------ */

$opts    = ['count' => 100, 'seed' => 20261005, 'dry' => false, 'replace' => false];
$argvRest = array_slice($argv, 1);
foreach ($argvRest as $a) {
    if (preg_match('/^--seed=(\d+)$/', $a, $m)) {
        $opts['seed'] = (int) $m[1];
    } elseif ($a === '--dry-run') {
        $opts['dry'] = true;
    } elseif ($a === '--replace') {
        $opts['replace'] = true;
    } elseif (preg_match('/^\d+$/', $a)) {
        $opts['count'] = (int) $a;
    } else {
        fwrite(STDERR, "Unknown argument: $a\n");
        exit(2);
    }
}

/* Deterministic PRNG so a given --seed reproduces the same batch. */
mt_srand($opts['seed']);

function pick(array $a)
{
    return $a[mt_rand(0, count($a) - 1)];
}

function chance(int $pct): bool
{
    return mt_rand(1, 100) <= $pct;
}

function between(int $lo, int $hi): int
{
    return mt_rand($lo, $hi);
}

/* ------------------------------------------------------------------ */
/* reference data                                                      */
/* ------------------------------------------------------------------ */

$CITIES = [
    'Texas' => ['Dallas', 'Houston', 'San Antonio', 'Laredo', 'El Paso', 'Fort Worth', 'Amarillo', 'Waco'],
    'California' => ['Fontana', 'Sacramento', 'Fresno', 'Bakersfield', 'San Diego', 'Stockton', 'Modesto'],
    'Illinois' => ['Chicago', 'Joliet', 'Rockford', 'Springfield', 'Decatur'],
    'Ohio' => ['Cleveland', 'Columbus', 'Cincinnati', 'Toledo', 'Dayton'],
    'Pennsylvania' => ['Philadelphia', 'Pittsburgh', 'Harrisburg', 'Lancaster'],
    'Georgia' => ['Atlanta', 'Savannah', 'Macon', 'Columbus', 'Augusta'],
    'North Carolina' => ['Charlotte', 'Raleigh', 'Greensboro', 'Kinston'],
    'Tennessee' => ['Nashville', 'Memphis', 'Knoxville', 'Chattanooga'],
    'Indiana' => ['Indianapolis', 'Fort Wayne', 'Gary', 'Evansville'],
    'Missouri' => ['St. Louis', 'Kansas City', 'Springfield', 'Columbia'],
    'Kentucky' => ['Louisville', 'Lexington', 'Bowling Green'],
    'Wisconsin' => ['Milwaukee', 'Madison', 'Green Bay', 'Kenosha'],
    'Michigan' => ['Detroit', 'Grand Rapids', 'Lansing', 'Flint'],
    'Arizona' => ['Phoenix', 'Tucson', 'Yuma'],
    'Colorado' => ['Denver', 'Colorado Springs', 'Pueblo', 'Greeley'],
    'Florida' => ['Jacksonville', 'Orlando', 'Miami', 'Tampa', 'Ocala'],
    'Kansas' => ['Wichita', 'Topeka', 'Salina', 'Dodge City'],
    'Nebraska' => ['Omaha', 'Lincoln', 'Grand Island', 'Kearney'],
    'Louisiana' => ['Baton Rouge', 'Shreveport', 'Lafayette', 'New Orleans'],
    'Oklahoma' => ['Oklahoma City', 'Tulsa', 'Lawton'],
    'Iowa' => ['Des Moines', 'Davenport', 'Cedar Rapids', 'Sioux City'],
    'Arkansas' => ['Little Rock', 'Fort Smith', 'Springdale', 'Texarkana'],
    'Utah' => ['Salt Lake City', 'Ogden', 'Provo'],
    'New Mexico' => ['Albuquerque', 'Las Cruces', 'Clovis'],
    'New York' => ['Buffalo', 'Rochester', 'Syracuse', 'Albany'],
    'Virginia' => ['Richmond', 'Norfolk', 'Roanoke', 'Chatham'],
    'Minnesota' => ['Minneapolis', 'Duluth', 'Rochester', 'St. Paul'],
    'Alabama' => ['Birmingham', 'Montgomery', 'Mobile'],
    'South Carolina' => ['Columbia', 'Charleston', 'Greenville', 'Spartanburg'],
    'Idaho' => ['Boise', 'Idaho Falls', 'Pocatello'],
    'Nevada' => ['Las Vegas', 'Reno', 'Sparks'],
    'Montana' => ['Billings', 'Missoula', 'Great Falls'],
    'North Dakota' => ['Fargo', 'Bismarck', 'Grand Forks'],
    'South Dakota' => ['Sioux Falls', 'Rapid City', 'Aberdeen'],
    'Wyoming' => ['Cheyenne', 'Casper', 'Laramie'],
    'New Jersey' => ['Newark', 'Trenton', 'Vineland'],
    'Maryland' => ['Baltimore', 'Hagerstown', 'Salisbury'],
    'Massachusetts' => ['Springfield', 'Worcester', 'Boston'],
    'Mississippi' => ['Jackson', 'Tupelo', 'Gulfport'],
    'Kentucky' => ['Louisville', 'Lexington', 'Bowling Green'],
];

$DEALERS = [
    'RUSH TRUCK CENTERS - Dallas, TX', 'RUSH TRUCK CENTERS - Chicago, IL',
    'RUSH TRUCK CENTERS - Atlanta, GA', 'RUSH TRUCK CENTERS - Phoenix, AZ',
    'RUSH TRUCK CENTERS - Charlotte, NC', 'RUSH TRUCK CENTERS - Tampa, FL',
    'RIHM KENWORTH - Albert Lea', 'RIHM KENWORTH - South St. Paul',
    'RIHM KENWORTH - Superior', 'Inland Kenworth - San Diego',
    'INLAND KENWORTH - FONTANA', 'TAG TRUCK CENTER - Memphis',
    'TCI COMMERCE (LA)', 'TCI FONTANA', 'TCI LAS VEGAS', 'TCI PHOENIX',
    'PACCAR FINANCIAL Used Truck Center - Minooka',
    'PACCAR FINANCIAL USED TRUCK CENTER - FONTANA',
    'PACCAR Financial Used Truck Center - SLC',
    'Jackson Group Peterbilt - Salt Lake City', 'Dobbs Peterbilt - Memphis',
    'Housby Truck & Equipment Solutions', 'Housby Online',
    'Midwest Auction Pros', 'Silverline Auctioneers', 'Toavs Premier Auctions',
    'GovDeals, Inc.', 'Copart-style lot', 'Big Iron', 'IAA Auctions',
    'Hansen Auction Group', 'Granville Auction Company', 'Elite Equipment LLC',
    'Mount Truck Sales', 'H & R TRUCKS', 'Best Deal Truck Sales',
    'Commercial Elite Trucks', 'Truck and Van Outlet', 'Next Truck',
    'SCHNEIDER', 'Ryder System, Inc.', 'Penske Truck Leasing',
    'LTC RENTAL SALES', 'KSC Leasing Co', 'Fleet Advantage Truck Leasing',
];

/* ------------------------------------------------------------------ */
/* dealer contact directory                                          */
/* ------------------------------------------------------------------ */

/* Each dealer gets an area code matching the city it actually sits in, so
 * a 901 number belongs on a Memphis lot, plus a stable domain. Line
 * numbers vary per listing; the exchange stays fixed per dealer. */
$DEALER_CONTACT = [
    'RUSH TRUCK CENTERS - Dallas, TX' => ['214', '558', 'rushtruckctr.com', 'sales'],
    'RUSH TRUCK CENTERS - Chicago, IL' => ['312', '243', 'rushtruckctr.com', 'sales'],
    'RUSH TRUCK CENTERS - Atlanta, GA' => ['404', '425', 'rushtruckctr.com', 'sales'],
    'RUSH TRUCK CENTERS - Phoenix, AZ' => ['602', '437', 'rushtruckctr.com', 'sales'],
    'RUSH TRUCK CENTERS - Charlotte, NC' => ['704', '247', 'rushtruckctr.com', 'sales'],
    'RUSH TRUCK CENTERS - Tampa, FL' => ['813', '355', 'rushtruckctr.com', 'sales'],
    'RIHM KENWORTH - Albert Lea' => ['507', '373', 'rihmkenworth.com', 'sales'],
    'RIHM KENWORTH - South St. Paul' => ['651', '451', 'rihmkenworth.com', 'sales'],
    'RIHM KENWORTH - Superior' => ['715', '392', 'rihmkenworth.com', 'sales'],
    'Inland Kenworth - San Diego' => ['619', '291', 'inlandkenworth.com', 'sales'],
    'INLAND KENWORTH - FONTANA' => ['909', '822', 'inlandkenworth.com', 'sales'],
    'TAG TRUCK CENTER - Memphis' => ['901', '384', 'ltgtexarkana.com', 'sales'],
    'TCI COMMERCE (LA)' => ['323', '603', 'tci-transport.com', 'sales'],
    'TCI FONTANA' => ['909', '421', 'tci-transport.com', 'sales'],
    'TCI LAS VEGAS' => ['702', '448', 'tci-transport.com', 'sales'],
    'TCI PHOENIX' => ['602', '437', 'tci-transport.com', 'sales'],
    'PACCAR FINANCIAL Used Truck Center - Minooka' => ['815', '522', 'paccarfinancial.com', 'usedtrucks'],
    'PACCAR FINANCIAL USED TRUCK CENTER - FONTANA' => ['909', '421', 'paccarfontana.com', 'sales'],
    'PACCAR Financial Used Truck Center - SLC' => ['801', '973', 'paccarfinancial.com', 'usedtrucks'],
    'Jackson Group Peterbilt - Salt Lake City' => ['801', '364', 'jgpete.net', 'sales'],
    'Dobbs Peterbilt - Memphis' => ['901', '386', 'dobbspeterbilt.com', 'sales'],
    'Housby Truck & Equipment Solutions' => ['615', '256', 'housby-at.com', 'sales'],
    'Housby Online' => ['615', '256', 'housby-at.com', 'sales'],
    'Midwest Auction Pros' => ['847', '783', 'midwestauctionpros.com', 'info'],
    'Silverline Auctioneers' => ['614', '275', 'silverlinesupplyllc.com', 'auctions'],
    'Toavs Premier Auctions' => ['505', '247', 'toavspremieronlineauctions.com', 'info'],
    'GovDeals, Inc.' => ['703', '371', 'govdeals.com', 'support'],
    'Copart-style lot' => ['972', '555', 'coplots.example', 'info'],
    'Big Iron' => ['402', '592', 'bigiron.example', 'sales'],
    'IAA Auctions' => ['813', '423', 'iaa.example', 'sales'],
    'Hansen Auction Group' => ['507', '288', 'hansenauctiongroup.com', 'info'],
    'Granville Auction Company' => ['701', '845', 'granvilleauction.com', 'info'],
    'Elite Equipment LLC' => ['630', '895', 'eliteequipment.example', 'sales'],
    'Mount Truck Sales' => ['801', '574', 'mounttrucks.example', 'sales'],
    'H & R TRUCKS' => ['908', '735', 'hrtrucksales.com', 'sales'],
    'Best Deal Truck Sales' => ['559', '733', 'bestdealtrucks.com', 'sales'],
    'Commercial Elite Trucks' => ['517', '849', 'commercialelitetrucks.com', 'sales'],
    'Truck and Van Outlet' => ['414', '963', 'truckvanoutlet.example', 'sales'],
    'Next Truck' => ['402', '736', 'nexttrucksales.com', 'sales'],
    'SCHNEIDER' => ['920', '733', 'schneider.com', 'careers'],
    'Ryder System, Inc.' => ['305', '592', 'ryder.com', 'fleet'],
    'Penske Truck Leasing' => ['610', '822', 'penskeleasing.com', 'leasing'],
    'LTC RENTAL SALES' => ['214', '558', 'ltcrentalsales.com', 'sales'],
    'KSC Leasing Co' => ['615', '882', 'kscleasing.example', 'leasing'],
    'Fleet Advantage Truck Leasing' => ['615', '309', 'fleetadvantageusedtrucksales.com', 'sales'],
];

/* Per-category catalog: realistic make/model families and the spec vocabulary
 * that category actually carries. Trailer categories share one make pool. */
$CATALOG = [
    'Sleeper Trucks' => [
        'makes' => ['PETERBILT' => ['579', '567', '389'], 'FREIGHTLINER' => ['Cascadia 125', 'Cascadia 126', 'Cascadia 116'],
                    'KENWORTH' => ['T680', 'T880', 'T770'], 'INTERNATIONAL' => ['LT', 'LoneStar', 'ProStar'],
                    'MACK' => ['Anthem', 'Pinnacle'], 'VOLVO' => ['VNL 760', 'VNL 860'],
                    'WESTERN STAR' => ['5700XE', '49X']],
        'price' => [28000, 165000], 'miles' => [12000, 780000],
        'minRent' => 1,   /* guaranteed rentals so the view is never empty */
        'monthly' => [4200, 9800],  /* realistic monthly ask */
        'rentRate' => 4,  /* % chance of being listed as a rental */
        'hp' => [430, 605], 'axles' => 2, 'wheelbase' => [225, 245], 'gvw' => [80000, 90000],
        'specs' => ['Sleeper Type' => ['Flat Roof', 'Raised Roof', 'High Roof', 'Sleeper Cab'],
                    'Sleeper Size' => ['62 in', '72 in', '76 in', '80 in'],
                    'Cab Style' => ['Sleeper', 'Sleeper Cab'],
                    'Glider Kit' => ['Yes', 'No'],
                    'Auxiliary Power Unit (APU)' => ['Carrier', 'Thermo King', 'PACCAR', 'None'],
                    'Transmission' => ['Automatic', 'Manual'],
                    'Number of Speeds' => ['10 Spd', '12 Spd', '6 Spd'],
                    'Transmission Type' => ['Endurant', 'Direct Drive'],
                    'Drive' => ['Rear Wheel Drive', '6x4', 'All Wheel Drive']],
    ],
    'Day Cab Trucks' => [
        'makes' => ['FREIGHTLINER' => ['Cascadia 106', 'Cascadia 112', 'M2 106'],
                    'PETERBILT' => ['579', '348', '337'], 'KENWORTH' => ['T680', 'T800', 'T370'],
                    'INTERNATIONAL' => ['LT', 'MV', 'DuraStar 4300'],
                    'MACK' => ['MD6', 'MD7', 'Granite'], 'VOLVO' => ['VNR', 'VNL'],
                    'ISUZU' => ['N-Series', 'F-Series'], 'FORD' => ['F-650', 'F-750'],
                    'CHEVROLET' => ['Silverado 5500', 'Silverado 6500']],
        'price' => [22000, 145000], 'miles' => [8000, 720000],
        'minRent' => 2,   /* guaranteed rentals so the view is never empty */
        'monthly' => [2800, 6500],  /* realistic monthly ask */
        'rentRate' => 7,  /* % chance of being listed as a rental */
        'hp' => [260, 505], 'axles' => [1, 2], 'wheelbase' => [155, 230], 'gvw' => [26000, 80000],
        'specs' => ['Cab Style' => ['Day Cab', 'Day Cab - Low Roof', 'Sleeper'],
                    'Transmission' => ['Automatic', 'Manual'],
                    'Number of Speeds' => ['6 Spd', '10 Spd', '12 Spd'],
                    'Transmission Manufacturer' => ['EATON-FULLER', 'ALLISON', 'DETROIT'],
                    'Suspension' => ['4 Bag Air Ride', '8 Bag Air Ride', 'Tapered Leaf', 'Solid'],
                    'Drive' => ['Rear Wheel Drive', '4x2', '6x4'],
                    'Fuel Type' => ['Diesel', 'Gasoline'],
                    'Auxiliary Power Unit (APU)' => ['None', 'Carrier']],
    ],
    'Dump Trucks' => [
        'makes' => ['MACK' => ['Granite', 'Granite HD', 'MD6'],
                    'INTERNATIONAL' => ['4300', 'DuraStar 4300', 'HV513'],
                    'PETERBILT' => ['357', '348'], 'KENWORTH' => ['T800', 'T880'],
                    'FREIGHTLINER' => ['114SD', 'Cascadia 114', 'M2 112'],
                    'OSHKOSH' => ['HE-5600', 'HEMTT']],
        'price' => [45000, 210000], 'miles' => [15000, 620000],
        'minRent' => 1,   /* guaranteed rentals so the view is never empty */
        'monthly' => [3800, 8500],  /* realistic monthly ask */
        'rentRate' => 4,  /* % chance of being listed as a rental */
        'hp' => [350, 510], 'axles' => [2, 3], 'wheelbase' => [170, 260], 'gvw' => [70000, 120000],
        'specs' => ['Cab Style' => ['Day Cab', 'Sleeper Cab'],
                    'Transmission' => ['Manual', 'Automatic'],
                    'Suspension' => ['8 Bag Air Ride', '6 Bag Air Ride', 'Tapered Leaf'],
                    'Drive' => ['6x4', '4x2', '8x6', 'Rear Wheel Drive'],
                    'Engine Manufacturer' => ['PACCAR', 'Cummins', 'DETROIT'],
                    'Fuel Type' => ['Diesel'],
                    'Number of Rear Axles' => ['2', '3']],
    ],
    'Box Trucks' => [
        'makes' => ['FORD' => ['E-450', 'E-350', 'F-650'], 'ISUZU' => ['NPR-HD', 'NQR'],
                    'FREIGHTLINER' => ['M2 106', 'M2 112'], 'HINO' => ['268A', '338'],
                    'CHEVROLET' => ['Express 3500', 'Silverado 5500'],
                    'RAM' => ['5500', 'ProMaster 2500'], 'MACK' => ['MD6']],
        'price' => [18000, 78000], 'miles' => [6000, 310000],
        'minRent' => 1,   /* guaranteed rentals so the view is never empty */
        'monthly' => [1800, 4200],  /* realistic monthly ask */
        'rentRate' => 15,  /* % chance of being listed as a rental */
        'hp' => [210, 350], 'axles' => [1, 2], 'wheelbase' => [115, 215], 'gvw' => [14000, 26000],
        'class' => 'light', 'specs' => ['Cab Style' => ['Day Cab', 'Cutaway', 'Regular Cab'],
                    'Fuel Type' => ['Diesel', 'Gasoline'],
                    'Transmission' => ['Automatic', 'Manual'],
                    'Drive' => ['Rear Wheel Drive', '4x2'],
                    'Number of Rear Axles' => ['1', '2'],
                    'Suspension' => ['4 Bag Air Ride', 'Leaf Spring']],
    ],
    'Tow Trucks' => [
        'makes' => ['FREIGHTLINER' => ['M2 106', 'Cascadia 114'], 'FORD' => ['F-550', 'F-650'],
                    'CHEVROLET' => ['Silverado 5500'], 'RAM' => ['5500'],
                    'INTERNATIONAL' => ['MV', '4300'], 'KENWORTH' => ['T800'],
                    'PETERBILT' => ['365', '357']],
        'price' => [32000, 145000], 'miles' => [11000, 480000],
        'minRent' => 1,   /* guaranteed rentals so the view is never empty */
        'monthly' => [3200, 7200],  /* realistic monthly ask */
        'rentRate' => 7,  /* % chance of being listed as a rental */
        'hp' => [260, 450], 'axles' => [2, 3], 'wheelbase' => [140, 220], 'gvw' => [26000, 74000],
        'light_makes' => ['FORD', 'CHEVROLET', 'RAM'],
        'specs' => ['Cab Style' => ['Day Cab', 'Regular Cab', 'Crew Cab'],
                    'Transmission' => ['Automatic', 'Manual'],
                    'Number of Speeds' => ['6 Spd', '10 Spd'],
                    'Drive' => ['Rear Wheel Drive', '6x4'],
                    'Suspension' => ['Leaf Spring', '4 Bag Air Ride'],
                    'Fuel Type' => ['Diesel', 'Gasoline']],
    ],
    'Cab & Chassis Trucks' => [
        'makes' => ['FORD' => ['F-450', 'F-550', 'F-650'], 'CHEVROLET' => ['Silverado 4500', 'Silverado 5500'],
                    'RAM' => ['4500', '5500'], 'ISUZU' => ['N-Series'],
                    'FREIGHTLINER' => ['M2 106'], 'GMC' => ['Sierra 5500']],
        'price' => [16000, 68000], 'miles' => [5000, 285000],
        'minRent' => 1,   /* guaranteed rentals so the view is never empty */
        'monthly' => [1900, 4400],  /* realistic monthly ask */
        'rentRate' => 10,  /* % chance of being listed as a rental */
        'hp' => [250, 400], 'axles' => [1, 2], 'wheelbase' => [100, 190], 'gvw' => [14500, 26000],
        'class' => 'light', 'specs' => ['Cab Style' => ['Regular Cab', 'Crew Cab', 'Super Duty'],
                    'Fuel Type' => ['Diesel', 'Gasoline'],
                    'Transmission' => ['Automatic', 'Manual'],
                    'Drive' => ['Rear Wheel Drive', '4x2'],
                    'Suspension' => ['Leaf Spring', 'Tapered Leaf'],
                    'Number of Rear Axles' => ['1', '2']],
    ],
    'Service Trucks / Utility Trucks / Mechanic Trucks' => [
        'makes' => ['FORD' => ['F-550', 'F-650'], 'CHEVROLET' => ['Silverado 5500', 'Silverado 6500'],
                    'RAM' => ['5500', '4500'], 'FREIGHTLINER' => ['M2 106', 'M2 112'],
                    'ISUZU' => ['NPR-HD'], 'HINO' => ['268A'], 'GMC' => ['Sierra 5500']],
        'price' => [19000, 92000], 'miles' => [7000, 340000],
        'minRent' => 1,   /* guaranteed rentals so the view is never empty */
        'monthly' => [1600, 3800],  /* realistic monthly ask */
        'rentRate' => 12,  /* % chance of being listed as a rental */
        'hp' => [260, 400], 'axles' => [1, 2], 'wheelbase' => [110, 200], 'gvw' => [16000, 33000],
        'class' => 'light', 'specs' => ['Cab Style' => ['Regular Cab', 'Crew Cab', 'Day Cab'],
                    'Fuel Type' => ['Diesel', 'Gasoline'],
                    'Transmission' => ['Automatic', 'Manual'],
                    'Drive' => ['Rear Wheel Drive', '4x2'],
                    'Number of Rear Axles' => ['1', '2'],
                    'Suspension' => ['Leaf Spring', '4 Bag Air Ride']],
    ],
    'Flatbed Trucks' => [
        'makes' => ['FREIGHTLINER' => ['Cascadia 125', 'M2 112', '114SD'],
                    'PETERBILT' => ['579', '389'], 'KENWORTH' => ['T880', 'T800'],
                    'INTERNATIONAL' => ['DuraStar 4300', 'LT'], 'MACK' => ['Anthem', 'Granite'],
                    'RAM' => ['5500'], 'FORD' => ['F-650']],
        'price' => [24000, 155000], 'miles' => [9000, 690000],
        'minRent' => 1,   /* guaranteed rentals so the view is never empty */
        'monthly' => [2900, 6400],  /* realistic monthly ask */
        'rentRate' => 5,  /* % chance of being listed as a rental */
        'hp' => [300, 510], 'axles' => [1, 3], 'wheelbase' => [140, 250], 'gvw' => [26000, 80000],
        'specs' => ['Cab Style' => ['Day Cab', 'Sleeper Cab'],
                    'Transmission' => ['Manual', 'Automatic'],
                    'Suspension' => ['4 Bag Air Ride', '8 Bag Air Ride', 'Tapered Leaf'],
                    'Drive' => ['6x4', 'Rear Wheel Drive', '4x2'],
                    'Fuel Type' => ['Diesel'],
                    'Number of Rear Axles' => ['1', '2', '3']],
    ],
    'Vans' => [
        'makes' => ['FORD' => ['Transit 250', 'Transit 350', 'E-250', 'E-350'],
                    'CHEVROLET' => ['Express 2500', 'Express 3500'],
                    'RAM' => ['ProMaster 1500', 'ProMaster 2500'],
                    'MERCEDES' => ['Sprinter 2500', 'Sprinter 3500'],
                    'NISSAN' => ['NV 2500', 'NV 3500'], 'ISUZU' => ['NPR-HD']],
        'price' => [14000, 62000], 'miles' => [4000, 245000],
        'minRent' => 2,   /* guaranteed rentals so the view is never empty */
        'monthly' => [1400, 3900],  /* realistic monthly ask */
        'rentRate' => 18,  /* % chance of being listed as a rental */
        'hp' => [180, 350], 'axles' => [1, 2], 'wheelbase' => [100, 175], 'gvw' => [8000, 16000],
        'class' => 'light', 'specs' => ['Cab Style' => ['Cargo Van', 'Cutaway', 'Window Van'],
                    'Fuel Type' => ['Gasoline', 'Diesel'],
                    'Transmission' => ['Automatic'],
                    'Drive' => ['Rear Wheel Drive', 'Front Wheel Drive'],
                    'Suspension' => ['Leaf Spring', '4 Bag Air Ride'],
                    'Number of Rear Axles' => ['1', '2']],
    ],
    'Dump Semi-Trailers' => [
        'makes' => ['WABASH' => ['DuraPlate', 'ProTex'], 'GREAT DANE' => ['Aluminum Dump'],
                    'PENDLETON' => ['Dump', 'Roughneck'], 'HYUNDAI' => ['HD Dump'],
                    'KOKO' => ['Tipper', 'HD Tipper'], 'VULCAN' => ['Dump Body']],
        'price' => [14000, 72000], 'miles' => null,
        'minRent' => 1,   /* guaranteed rentals so the view is never empty */
        'monthly' => [1800, 3600],  /* realistic monthly ask */
        'rentRate' => 2,  /* % chance of being listed as a rental */
        'hp' => null, 'axles' => [2, 3], 'wheelbase' => null, 'gvw' => [60000, 120000],
        'specs' => ['Suspension' => ['Rigid', 'Air Ride'],
                    'Number of Rear Axles' => ['2', '3'],
                    'Drive' => ['N/A'],
                    'Material' => ['Steel', 'Aluminum'],
                    'Front Axle Weight' => ['7000 lb', '8000 lb'],
                    'Rear Axle Weight' => ['24000 lb', '34000 lb'],
                    'Gross Vehicle Weight' => ['65000 lb', '74000 lb']],
    ],
    'Dry Van Semi-Trailers' => [
        'makes' => ['WABASH' => ['DuraPlate', 'Excel 53'], 'GREAT DANE' => ['Aluminum Dry Van'],
                    'PENDLETON' => ['Dry Freight', 'Roughneck'], 'HYUNDAI' => ['Dry Van'],
                    'TK' => ['Xpeditor', 'Tall Trailer'], 'CHAMPION' => ['Aluminum'],
                    'KOKO' => ['Dry Van']],
        'price' => [12000, 68000], 'miles' => null,
        'minRent' => 1,   /* guaranteed rentals so the view is never empty */
        'monthly' => [1500, 3200],  /* realistic monthly ask */
        'rentRate' => 2,  /* % chance of being listed as a rental */
        'hp' => null, 'axles' => [2, 3], 'wheelbase' => null, 'gvw' => [45000, 45000],
        'specs' => ['Suspension' => ['Air Ride', 'Rigid'],
                    'Number of Rear Axles' => ['2', '3'],
                    'Material' => ['Aluminum', 'Steel'],
                    'Front Axle Weight' => ['7000 lb'],
                    'Rear Axle Weight' => ['34000 lb'],
                    'Gross Vehicle Weight' => ['45000 lb'],
                    'Interior Height' => ['96 in', '100 in', '104 in'],
                    'Length' => ['48 ft', '53 ft']],
    ],
    'Reefer Semi-Trailers' => [
        'makes' => ['WABASH' => ['DuraPlate Reefer', 'RFX'], 'GREAT DANE' => ['Reefer'],
                    'PENDLETON' => ['Reefer'], 'HYUNDAI' => ['Reefer'],
                    'TIMCO' => ['Refrigerated'], 'CHAMPION' => ['Reefer'],
                    'KOKO' => ['Reefer']],
        'price' => [16000, 82000], 'miles' => null,
        'minRent' => 1,   /* guaranteed rentals so the view is never empty */
        'monthly' => [2200, 4400],  /* realistic monthly ask */
        'rentRate' => 2,  /* % chance of being listed as a rental */
        'hp' => null, 'axles' => [2, 3], 'wheelbase' => null, 'gvw' => [45000, 48000],
        'specs' => ['Suspension' => ['Air Ride', 'Rigid'],
                    'Number of Rear Axles' => ['2', '3'],
                    'Material' => ['Aluminum', 'Steel'],
                    'Interior Height' => ['96 in', '102 in'],
                    'Length' => ['48 ft', '53 ft'],
                    'Front Axle Weight' => ['7000 lb'],
                    'Rear Axle Weight' => ['34000 lb'],
                    'Gross Vehicle Weight' => ['45000 lb']],
    ],
    'Flatbed Semi-Trailers' => [
        'makes' => ['TALBERT' => ['Flatbed'], 'MULES' => ['Flatbed'],
                    'BIL-JAX' => ['Flatbed'], 'PINNACLE' => ['Flatbed'],
                    'HYUNDAI' => ['Flatbed'], 'WABASH' => ['Flatbed']],
        'price' => [11000, 64000], 'miles' => null,
        'minRent' => 1,   /* guaranteed rentals so the view is never empty */
        'monthly' => [1900, 3900],  /* realistic monthly ask */
        'rentRate' => 2,  /* % chance of being listed as a rental */
        'hp' => null, 'axles' => [2, 3], 'wheelbase' => null, 'gvw' => [48000, 80000],
        'specs' => ['Suspension' => ['Air Ride', 'Rigid'],
                    'Number of Rear Axles' => ['2', '3'],
                    'Material' => ['Steel', 'Aluminum'],
                    'Length' => ['48 ft', '53 ft'],
                    'Deck Height' => ['48 in', '51 in'],
                    'Front Axle Weight' => ['7000 lb', '10000 lb'],
                    'Rear Axle Weight' => ['34000 lb'],
                    'Gross Vehicle Weight' => ['48000 lb', '74000 lb']],
    ],
    'Lowboy Semi-Trailers' => [
        'makes' => ['TALBERT' => ['Lowboy', 'Doe'], 'MULES' => ['Lowboy'],
                    'BIL-JAX' => ['Lowboy'], 'PINNACLE' => ['Lowboy'],
                    'HYUNDAI' => ['Lowboy']],
        'price' => [18000, 96000], 'miles' => null,
        'minRent' => 1,   /* guaranteed rentals so the view is never empty */
        'monthly' => [4800, 9600],  /* realistic monthly ask */
        'rentRate' => 1,  /* % chance of being listed as a rental */
        'hp' => null, 'axles' => [2, 3], 'wheelbase' => null, 'gvw' => [48000, 80000],
        'specs' => ['Suspension' => ['Air Ride', 'Rigid'],
                    'Number of Rear Axles' => ['2', '3'],
                    'Material' => ['Steel', 'Aluminum'],
                    'Length' => ['48 ft', '53 ft'],
                    'Deck Height' => ['26 in', '34 in'],
                    'Front Axle Weight' => ['7000 lb', '10000 lb'],
                    'Rear Axle Weight' => ['34000 lb'],
                    'Gross Vehicle Weight' => ['48000 lb', '74000 lb']],
    ],
    'Drop Deck Semi-Trailers' => [
        'makes' => ['TALBERT' => ['Drop Deck'], 'MULES' => ['Drop Deck'],
                    'BIL-JAX' => ['Drop Deck'], 'PINNACLE' => ['Drop Deck'],
                    'HYUNDAI' => ['Drop Deck']],
        'price' => [16000, 88000], 'miles' => null,
        'minRent' => 1,   /* guaranteed rentals so the view is never empty */
        'monthly' => [5200, 10500],  /* realistic monthly ask */
        'rentRate' => 1,  /* % chance of being listed as a rental */
        'hp' => null, 'axles' => [2, 3], 'wheelbase' => null, 'gvw' => [48000, 74000],
        'specs' => ['Suspension' => ['Air Ride', 'Rigid'],
                    'Number of Rear Axles' => ['2', '3'],
                    'Material' => ['Steel', 'Aluminum'],
                    'Length' => ['48 ft', '53 ft'],
                    'Deck Height' => ['40 in', '48 in'],
                    'Front Axle Weight' => ['7000 lb', '10000 lb'],
                    'Rear Axle Weight' => ['34000 lb'],
                    'Gross Vehicle Weight' => ['48000 lb', '70000 lb']],
    ],
    'Tank Semi-Trailers' => [
        'makes' => ['STRUGGINS' => ['Tank'], 'FRUEHAUF' => ['Tank'],
                    'BULK' => ['Pneumatic Tank'], 'CHAMPION' => ['Tank'],
                    'HYUNDAI' => ['Tank'], 'PINNACLE' => ['Tank'],
                    'PERTH' => ['Bulk Tank']],
        'price' => [14000, 72000], 'miles' => null,
        'minRent' => 1,   /* guaranteed rentals so the view is never empty */
        'monthly' => [2400, 5000],  /* realistic monthly ask */
        'rentRate' => 2,  /* % chance of being listed as a rental */
        'hp' => null, 'axles' => [1, 3], 'wheelbase' => null, 'gvw' => [30000, 60000],
        'specs' => ['Suspension' => ['Air Ride', 'Rigid'],
                    'Number of Rear Axles' => ['1', '2', '3'],
                    'Material' => ['Aluminum', 'Stainless Steel', 'Carbon Steel'],
                    'Length' => ['40 ft', '48 ft'],
                    'Front Axle Weight' => ['7000 lb', '10000 lb'],
                    'Rear Axle Weight' => ['34000 lb'],
                    'Gross Vehicle Weight' => ['30000 lb', '54000 lb']],
    ],
    'Hopper / Grain Semi-Trailers' => [
        'makes' => ['CHAMPION' => ['Hopper'], 'GREAT DANE' => ['Hopper'],
                    'HYUNDAI' => ['Grain Hopper'], 'WABASH' => ['Hopper'],
                    'KOKO' => ['Grain'], 'PINNACLE' => ['Hopper']],
        'price' => [13000, 78000], 'miles' => null,
        'minRent' => 1,   /* guaranteed rentals so the view is never empty */
        'monthly' => [2600, 5400],  /* realistic monthly ask */
        'rentRate' => 2,  /* % chance of being listed as a rental */
        'hp' => null, 'axles' => [2, 3], 'wheelbase' => null, 'gvw' => [48000, 72000],
        'specs' => ['Suspension' => ['Air Ride', 'Rigid'],
                    'Number of Rear Axles' => ['2', '3'],
                    'Material' => ['Aluminum', 'Steel'],
                    'Length' => ['48 ft', '53 ft'],
                    'Front Axle Weight' => ['7000 lb', '10000 lb'],
                    'Rear Axle Weight' => ['34000 lb'],
                    'Gross Vehicle Weight' => ['48000 lb', '70000 lb']],
    ],
];

$ENGINE_MAKERS = ['Cummins', 'DETROIT', 'PACCAR', 'ISUZU', 'Ford', 'Chevrolet', 'Mercedes-Benz', 'Ram'];

/* On a car/van chassis the engine belongs to the vehicle's own maker. */
$LIGHT_ENGINE_MAKERS = [
    'FORD' => 'Ford', 'CHEVROLET' => 'Chevrolet', 'GMC' => 'Chevrolet',
    'RAM' => 'Ram', 'MERCEDES' => 'Mercedes-Benz', 'NISSAN' => 'Nissan',
    'ISUZU' => 'ISUZU', 'HINO' => 'ISUZU', 'FREIGHTLINER' => 'DETROIT',
];
$TRANSMISSIONS = ['Automatic', 'Manual'];
$CONDITIONS     = ['Used', 'Used', 'Used', 'Used', 'New', 'Salvaged'];
$COLORS         = ['White', 'Black', 'Blue', 'Red', 'Silver', 'Gray', 'Green', 'Yellow', 'Orange', 'Maroon'];

function slugify(string $s): string
{
    $s = strtolower($s);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return trim((string) $s, '-');
}

function money_label(float $n): string
{
    return 'USD $' . number_format($n, 0, '.', ',');
}

/* ------------------------------------------------------------------ */
/* image folder pool                                                   */
/* ------------------------------------------------------------------ */

/* Prefer source folders that actually carry a full photo set, so generated
 * cards get a populated gallery instead of a single-image ghost tile. */
$pool = array_values(array_filter(
    glob(TP_PROJECT_DIR . '/assets/img/*'),
    /* Never source from this script's own output, or generated listings
     * would keep cloning each other. */
    static fn($p) => is_dir($p)
        && (int) basename($p) < GEN_ID_BASE
        && count((array) glob($p . '/*.{jpg,webp}', GLOB_BRACE)) >= 4
));
if (!$pool) {
    fwrite(STDERR, "No assets/img/* folders found to reuse.\n");
    exit(1);
}
/* Deterministic ordering: sort by a seeded CRC of each path so a given
 * --seed always maps the same image folder to the same listing. */
usort($pool, static fn($a, $b) => crc32($opts['seed'] . $a) <=> crc32($opts['seed'] . $b));

/* ------------------------------------------------------------------ */
/* generate                                                            */
/* ------------------------------------------------------------------ */

$db      = db();
$cats    = site_meta($db, 'categories');
$catNames = [];
foreach ((array) $cats as $c) {
    if (is_array($c) && !empty($c['name']) && isset($CATALOG[$c['name']])) {
        $catNames[] = $c['name'];
    }
}
if (!$catNames) {
    fwrite(STDERR, "No site_meta categories matched the generator catalog.\n");
    exit(1);
}

$total   = $opts['count'];
$perCat  = (int) floor($total / count($catNames));
$extra   = $total % count($catNames);

if ($opts['replace']) {
    $st = $db->prepare('SELECT id FROM listings WHERE id >= ?');
    $st->execute([GEN_ID_BASE]);
    $stale = $st->fetchAll(PDO::FETCH_COLUMN);
    if ($stale) {
        $del = $db->prepare('DELETE FROM listings WHERE id = ?');
        foreach ($stale as $sid) {
            $del->execute([(int) $sid]);
        }
        foreach ($stale as $sid) {
            $dir = TP_PROJECT_DIR . '/assets/img/' . $sid;
            if (is_dir($dir)) {
                array_map('unlink', glob($dir . '/*') ?: []);
                rmdir($dir);
            }
        }
        echo 'Removed ' . count($stale) . " previously generated listings and their image folders.\n";
    }
}

$existingIds = [];
foreach ($db->query('SELECT id FROM listings') as $r) {
    $existingIds[(int) $r['id']] = true;
}
$nextId = GEN_ID_BASE;

$now  = new DateTimeImmutable('now');
$rows = [];
$poolIdx = 0;
$imgFrom = [];   // new listing id => source assets/img folder id

/* Pick the seller per listing so phone, email and website all agree on one
 * dealer, while different listings land at different dealers. */

foreach ($catNames as $ci => $catName) {
    $catSpec = $CATALOG[$catName];
    $howMany = $perCat + ($ci < $extra ? 1 : 0);

    for ($n = 0; $n < $howMany; $n++) {
        $dealer = pick($DEALERS);
        /* Only the dealer domain still comes from the per-dealer table; phone
         * and email are the shared contact pinned above. */
        $domain  = $DEALER_CONTACT[$dealer][2];
        $phone   = GEN_CONTACT_PHONE;
        $email   = GEN_CONTACT_EMAIL;
        $website = 'https://www.' . $domain;

        /* `.example` is reserved by RFC 2606 and can never resolve, so a seller
         * link built from it is a dead link by construction. Seven house names
         * (Copart-style lot, Big Iron, KSC Leasing Co, ...) have no public site
         * of their own; emitting an empty website makes the UI print the dealer
         * as plain text, which is honest. Guessing a plausible real domain
         * would send buyers to a company that has never heard of the lot.
         * The pinned email is a working inbox and is kept on these rows too. */
        if (str_ends_with($domain, '.example')) {
            $website = '';
        }

        $make   = pick(array_keys($catSpec['makes']));
        $model  = pick($catSpec['makes'][$make]);
        $year   = between(2009, 2026);
        $cond   = pick($CONDITIONS);
        $state  = pick(array_keys($CITIES));
        $city   = pick($CITIES[$state]);
        /* Rentals are a real slice of the market, not a rounding error, and every
         * category leases (van, day cab, sleeper, flatbed, tanker). Bias per
         * category instead of one flat rate. Probability alone leaves sparse
         * categories empty - a 3% rate over 17 trailers yields zero half the
         * time - so the first minRent of each category are forced, then the
         * rest roll normally. */
        $rentRate = $catSpec['rentRate'] ?? 6;
        $isRent   = $n < ($catSpec['minRent'] ?? 1) ? true : chance($rentRate);

        while (isset($existingIds[$nextId])) {
            $nextId++;
        }
        $id = $nextId++;
        $existingIds[$id] = true;

        $isTrailer = str_contains($catName, 'Semi-Trailer');

        /* ---- price / mileage ---- */
        [$plo, $phi] = $catSpec['price'];
        if ($isRent) {
            /* Monthly ask comes from the category's own band. Deriving it from
             * the purchase price was wrong: a percentage of a sleeper's price
             * lands under $3,000/mo, well below the real $4,000-10,000 ask. */
            [$mlo2, $mhi2] = $catSpec['monthly'] ?? [1800, 4200];
            $price = round(between((int) $mlo2, (int) $mhi2) / 25) * 25;
        } else {
            $price = (float) round(between((int) $plo, (int) $phi) / 100) * 100;
        }

        $miles = null;
        if ($catSpec['miles'] !== null) {
            [$mlo, $mhi] = $catSpec['miles'];
            $miles = between((int) $mlo, (int) $mhi);
        }

        /* ---- auction vs fixed price ---- */
        /* Nothing rents at auction, so a rental listing always has a real
         * asking rate rather than price 0 / badge "Online Auction". */
        $isAT = !$isRent && chance(9);
        $isEF = !$isRent && !$isAT && chance(7);
        $isFeatured = (!$isAT && !$isEF) && chance(8);

        /* Light duty = car/van chassis (automatic only, no gearbox make). A category
         * can be wholly light ('class' => 'light') or mixed, in which case only
         * the makes listed in 'light_makes' count - a tow truck catalog holds
         * both an F-550 and a Peterbilt 365. */
        $isLight = ($catSpec['class'] ?? 'heavy') === 'light'
            || in_array($make, (array) ($catSpec['light_makes'] ?? []), true);

        /* ---- specs ---- */
        $specs = [];
        if ($miles !== null) {
            $specs['Mileage'] = number_format($miles) . ' mi';
        }
        if ($catSpec['hp'] !== null) {
            [$hlo, $hhi] = $catSpec['hp'];
            $hp = between((int) $hlo, (int) $hhi);
            $specs['Horsepower'] = $hp . ' HP';
            /* A Sprinter cannot have a PACCAR MX-13 under the hood: on light
             * chassis the engine maker follows the vehicle make. */
            $eng = $isLight
                ? ($LIGHT_ENGINE_MAKERS[$make] ?? pick($ENGINE_MAKERS))
                : pick($ENGINE_MAKERS);
            $specs['Engine Manufacturer'] = $eng;
            /* Keep the model consistent with the maker - ISX is Cummins only,
             * and a Detroit/PACCAR/Ford engine should not carry an ISX label. */
            $specs['Engine Model'] = match ($eng) {
                'Cummins'    => 'ISX' . between(15, 18) . (chance(50) ? 'P' : ''),
                'DETROIT'    => 'DD' . between(13, 17) . (chance(50) ? 'DET' : ''),
                'PACCAR'     => 'MX-' . between(11, 13),
                'ISUZU'      => 'N' . between(4, 7) . 'A',
                'Ford'       => 'Power Stroke 6.7L',
                'Chevrolet'  => 'Duramax 6.6L',
                'Mercedes-Benz' => 'OMD',
                'Ram'        => 'Cummins 6.7L',
                'Nissan'     => 'VK56VD',
                default      => 'N/A',
            };
        }
        /* Heavy chassis carry a Fuller/Eaton manual box or an Allison automatic.
         * Light-duty chassis (vans, cab & chassis, box, service) are automatic
         * only and have no gearbox make, gear count, or Endurant type - a
         * Sprinter with an "EATON-FULLER 13 Spd" reads as fake. */
        if ($isTrailer) {
            /* A semi-trailer has no engine and no gearbox. */
        } elseif ($isLight) {
            $specs['Transmission'] = 'Automatic';
        } else {
            $trans = pick($TRANSMISSIONS);
            $specs['Transmission'] = $trans;
            if ($trans === 'Manual') {
                $specs['Transmission Manufacturer'] = 'EATON-FULLER';
                if (chance(75)) {
                    $specs['Number of Speeds'] = pick(['10 Spd', '12 Spd', '13 Spd']);
                }
                if (chance(55)) {
                    $specs['Transmission Type'] = 'Endurant';
                }
            } else {
                $specs['Transmission Manufacturer'] = 'ALLISON';
            }
        }
        if ($catSpec['wheelbase'] !== null) {
            [$wlo, $whi] = $catSpec['wheelbase'];
            $specs['Wheelbase'] = between((int) $wlo, (int) $whi) . ' in';
        }
        if ($catSpec['gvw'] !== null && chance(80)) {
            [$glo, $ghi] = $catSpec['gvw'];
            /* Actual weight is at or under the chassis rating - never above. */
            $rating = round(between((int) $glo, (int) $ghi) / 500) * 500;
            $actual = round(($rating * between(880, 1000) / 1000) / 500) * 500;
            $specs['Gross Vehicle Weight Rating'] = number_format($rating) . ' lb';
            $specs['Gross Vehicle Weight'] = number_format($actual) . ' lb';
        } else {
            /* Axle reconciliation below needs a gross weight to split, and a
             * van or cab & chassis is never unrated. */
            [$glo, $ghi] = $catSpec['gvw'] ?: [10000, 45000];
            $specs['Gross Vehicle Weight'] = number_format(round(between((int) $glo, (int) $ghi) / 500) * 500) . ' lb';
        }
        $specs['Color'] = pick($COLORS);
        if (chance(60)) {
            $specs['DOT'] = 'DOT #' . between(100000, 3999999);
        }
        /* Catalog spec entries are either 'Name' => [values] (map) or a bare
         * list of values, which only makes sense for a spec set elsewhere.
         * Normalize both shapes. The drivetrain and weight specs are derived
         * above and must not be clobbered by the catalog's sample values, or
         * the detail page shows numbers that contradict each other. */
        $drivenAbove = ['Transmission', 'Transmission Manufacturer', 'Transmission Type', 'Number of Speeds',
                        'Engine Manufacturer', 'Engine Model',
                        'Gross Vehicle Weight', 'Gross Vehicle Weight Rating',
                        'Front Axle Weight', 'Rear Axle Weight'];
        foreach ($catSpec['specs'] as $specKey => $specValues) {
            if (!is_string($specKey) || in_array($specKey, $drivenAbove, true)) {
                continue;
            }
            if (chance(72)) {
                $specs[$specKey] = pick((array) $specValues);
            }
        }
        if ($catSpec['axles'] !== null) {
            /* Catalog uses a bare int for a fixed axle count, [lo, hi] for a
             * range. Normalize both to a two-element range. Light chassis are
             * single-axle: a two-axle Sprinter is not a real configuration. */
            $ax = array_values((array) $catSpec['axles']);
            $alo = $ahi = (int) $ax[0];
            if (isset($ax[1]) && !$isLight) {
                $ahi = (int) $ax[1];
            }
            $specs['Number of Rear Axles'] = (string) between((int) $alo, (int) $ahi);
        }

        /* Axle weights apply to trucks and trailers alike, so this runs for
         * every category - outside the !$isTrailer block above. */
        if (chance(60)) {
            /* "Rear Axle Weight" in this dataset is the whole drive group,
             * matching the scraped listings (40,000 lb on a tandem), so it
             * scales with the rear axle count. Derive front from the drive
             * group so gross = front + rear on the detail page. */
            if ($isLight) {
                    /* A single-axle cutaway or van: ~3,500-7,500 lb on the
                     * steer axle and ~5,000-10,500 lb on the drive axle. A
                     * 26,000 lb drive group would rate an NPR-HD like a Class 8. */
                    $rearAxles  = 1;
                    $front = round(between(3500, 7500) / 500) * 500;
                    $driveGroup = round(between(5000, 10500) / 500) * 500;
                } else {
                    $rearAxles = isset($specs['Number of Rear Axles'])
                        ? max(1, (int) $specs['Number of Rear Axles'])
                        : 2;
                    $driveGroup = round(($rearAxles * between(30000, 34000)) / 500) * 500;
                    if ($driveGroup > 46000) {
                        $driveGroup = 46000;   // 34,000 lb across a tandem is the practical ceiling
                    }
                    $front = round(between(8000, 12500) / 500) * 500;
                }
                $total = $front + $driveGroup;

                /* Re-fit to the category's rated gross weight when one exists,
             * and re-derive the rating so actual never exceeds it. */
            if ($catSpec['gvw'] !== null && chance(80)) {
                [$glo, $ghi] = $catSpec['gvw'];
                $rating = round(between((int) $glo, (int) $ghi) / 500) * 500;
                $total  = min($total, $rating);
            } else {
                $rating = round(($total * between(1010, 1120) / 1000) / 500) * 500;
            }

            /* Pull the steer axle down if the drive group no longer fits. */
            if ($total - $driveGroup < 3500) {
                $total  = $driveGroup + 3500;
                $rating = max($rating, round(($total * 1.05) / 500) * 500);
            }
            $front = $total - $driveGroup;

            $specs['Gross Vehicle Weight Rating'] = number_format($rating) . ' lb';
            $specs['Gross Vehicle Weight']        = number_format($total) . ' lb';
            $specs['Front Axle Weight']           = number_format($front) . ' lb';
            $specs['Rear Axle Weight']            = number_format($driveGroup) . ' lb';
        }

        /* ---- description ---- */
        $descBits = [];
        if (!$isTrailer) {
            $descBits[] = "$year $make $model";
            $axles = $specs['Number of Rear Axles'] ?? null;
            $descBits[] = $axles === null
                ? pick(['Tractor', 'Day Cab Configuration'])
                : ((int) $axles >= 2 ? 'Tandem Axle' : 'Single Axle');
            if (isset($specs['Horsepower'])) {
                $descBits[] = $specs['Horsepower'];
            }
            if (isset($specs['Transmission'])) {
                $descBits[] = $specs['Transmission'] . ' Transmission';
            }
            if (isset($specs['Mileage'])) {
                $descBits[] = '(' . $specs['Mileage'] . ')';
            }
        } else {
            $descBits[] = "$year $make $model";
            if (isset($specs['Length'])) {
                $descBits[] = $specs['Length'];
            }
            $descBits[] = ($specs['Material'] ?? 'Steel') . ' Construction';
            if (isset($specs['Suspension'])) {
                $descBits[] = $specs['Suspension'] . ' Suspension';
            }
        }
        $descBits[] = pick([
            'Well maintained, fleet maintained.',
            'Clean unit, records available.',
            'Great condition, ready to work.',
            'Recently inspected and serviced.',
            'Nice truck, no known defects.',
        ]);
        /* A rental advertises terms, not just condition. */
        if ($isRent) {
            array_unshift($descBits, 'Available for lease');
            $descBits[] = pick([
                'Monthly rate, minimum 12 month term.',
                'Available now, monthly or annual terms.',
                'Monthly rate available, mileage allowance negotiable.',
            ]);
        }
        $description = implode(', ', $descBits);

        /* ---- images ---- */
        $src     = $pool[$poolIdx % count($pool)];
        $poolIdx++;
        $srcId   = basename($src);
        $imgFrom[$id] = $srcId;
        /* Enumerate the files that are actually in the pool folder rather than
         * rebuilding 1.jpg..n.jpg: the pool is WebP now, and a mixed folder
         * during a migration must not list the same photo twice. Keying by
         * stem lets a .webp win over a same-named .jpg. */
        $poolImgs = [];
        foreach ((array) glob($src . '/*.{jpg,webp}', GLOB_BRACE) as $file) {
            $poolImgs[pathinfo($file, PATHINFO_FILENAME)] = basename($file);
        }
        ksort($poolImgs, SORT_NATURAL);
        $nImgs   = count($poolImgs);
        $imgs    = [];
        foreach ($poolImgs as $file) {
            $imgs[] = 'assets/img/' . $id . '/' . $file;
        }

        /* ---- auction fields ---- */
        $webEnd = $auctionDate = $timeRemaining = $currentBid = $bidCount = $lot = null;
        $badge = null;
        if ($isAT || $isEF) {
            $badge = $isAT ? 'Online Auction' : 'On-Site Auction';
            $lot   = (string) between(1000, 9999);
            $webEnd = $now->modify('+' . between(1, 21) . ' days')->format('Y-m-d\TH:i:sP');
            $days  = between(0, 5);
            $hrs   = between(0, 23);
            $timeRemaining = ($days > 0 ? $days . ' Days ' : '') . $hrs . ' Hours ';
            $currentBid = number_format(between(2, 90) * 250, 2, '.', '');
            $bidCount   = between(0, 42);
        } elseif ($isFeatured) {
            $badge = 'Featured Listing';
        }

        $vin = null;
        if (chance(70)) {
            $vin = strtoupper(pick(['1XK', '3AK', '1NP', '4V4', '1FD', '1GC', '2NP', '1M1']))
                . between(10, 99) . strtoupper(bin2hex(random_bytes(3)));
        }

        $updated = $now->modify('-' . between(0, 40) . ' days')
            ->format('l, F j, Y g:i A');

        $l = [
            'id'                => $id,
            'title'             => "$year $make $model",
            'category'          => $catName,
            'year'              => (string) $year,
            'manufacturer'      => $make,
            'model'             => $model,
            'condition'         => $cond,
            'price'             => ($isAT || $isEF) ? 0 : $price,
            'payment'           => null,
            'currency'          => 'USD',
            'saleType'          => $isRent ? 'rent' : 'sale',
            /* The scraped rental rows carry both ForRent and ForLease; match that so
             * type-driven filtering sees the same vocabulary. */
            'listingTypes'      => $isRent ? ['ForRent', 'ForLease'] : ['ForSale'],
            'description'       => $description,
            'dealer'            => $dealer,
            'phone'             => $phone,
            'email'             => $email,
            'website'           => $website,
            'detailUrl'         => '/listing/for-' . ($isRent ? 'rent' : 'sale') . '/' . $id . '/' . slugify("$year $make $model $catName"),
            'updated'           => $updated,
            'vin'               => $vin,
            'city'              => $city,
            'state'             => $state,
            'location'          => "$city, $state",
            'specs'             => $specs,
            'images'            => $imgs,
            'imageCount'        => count($imgs),
            'alt'               => "$year $make $model $cond $catName "
                . (($isAT || $isEF) ? 'upcoming auctions' : ($isRent ? 'for rent' : 'for sale')),
            'badge'             => $badge,
            'isFeatured'        => $isFeatured ? true : false,
            'isAT'              => $isAT ? true : null,
            'isEF'              => $isEF ? true : null,
            'isPremium'         => false,
            'isNew'             => chance(7),
            'lotNumber'         => $lot,
            'auctionDate'       => $auctionDate,
            'auctionDateLabel'  => $auctionDate,
            'openNewTab'        => (bool) ($isAT || $isEF),
            'webEnd'            => $webEnd,
            'timeRemaining'     => $timeRemaining,
            'currentBid'        => $currentBid,
            'bidCount'          => $bidCount,
            'bids'              => $bidCount === null ? null : (int) $bidCount,
        ];

        if (!($isAT || $isEF)) {
            $l['priceLabel']        = money_label($price) . ($isRent ? '/mo' : '');
            $l['retailPriceLabel']  = $l['priceLabel'];
            $l['payment']           = round($price * (mt_rand(800, 2200) / 100000), 2);
        } else {
            $l['priceLabel']        = 'Auction';
            $l['retailPriceLabel']  = 'Auction';
        }

        $rows[] = $l;
    }
}

echo 'Generated ' . count($rows) . " listings across " . count($catNames) . " categories (seed {$opts['seed']}).\n";

if ($opts['dry']) {
    echo "Dry run - nothing written.\n";
    foreach ($rows as $r) {
        printf("  %-9d %-46s %-46s %10s  %d img\n", $r['id'], $r['category'], $r['title'], $r['priceLabel'] ?? '-', $r['imageCount']);
    }
    exit(0);
}

/* ------------------------------------------------------------------ */
/* clone image folders                                                 */
/* ------------------------------------------------------------------ */

$cloned = 0;
foreach ($rows as $r) {
    if (!$r['images'] || !isset($imgFrom[$r['id']])) {
        continue;
    }
    $to   = TP_PROJECT_DIR . '/assets/img/' . $r['id'];
    $from = TP_PROJECT_DIR . '/assets/img/' . $imgFrom[$r['id']];
    if (is_dir($to)) {
        continue;
    }
    if (!mkdir($to, 0755, true) && !is_dir($to)) {
        fwrite(STDERR, "mkdir failed: $to\n");
        exit(1);
    }
    foreach (glob($from . '/*.{jpg,webp}', GLOB_BRACE) as $src) {
        $dest = $to . '/' . basename($src);
        exec('cp -c ' . escapeshellarg($src) . ' ' . escapeshellarg($dest) . ' 2>/dev/null');
        if (!is_file($dest)) {
            copy($src, $dest);
        }
    }
    $cloned++;
}
echo "Cloned image folders: $cloned\n";

/* ------------------------------------------------------------------ */
/* insert + regen                                                      */
/* ------------------------------------------------------------------ */

$ins = $db->prepare(
    'INSERT INTO listings
        (id, slug, status, ord, data, title, category, manufacturer, model, year, price,
         condition_name, state_name, location, dealer, vin, updated,
         isAT, isEF, isFeatured, isPremium)
     VALUES
        (:id, :slug, :status, :ord, :data, :title, :category, :manufacturer, :model, :year, :price,
         :cond, :state, :location, :dealer, :vin, :updated,
         :isAT, :isEF, :isFeatured, :isPremium)'
);

/* `slug` is NOT NULL UNIQUE since migration 002, but this generator predates
 * that column (seed.php mints slugs; this script did not), so every row
 * defaulted to '' and the second insert collided on idx_slug. Mint one slug
 * per row here too, staying clear of every slug already in the table - a title
 * like "2020 FREIGHTLINER CASCADIA 125" repeats across dozens of rows. */
$takenSlugs = [];
foreach ($db->query("SELECT slug FROM listings WHERE slug <> ''") as $s) {
    $takenSlugs[$s['slug']] = true;
}

$db->beginTransaction();
try {
    $ord = (int) $db->query('SELECT COALESCE(MAX(ord), -1) FROM listings')->fetchColumn() + 1;
    foreach ($rows as $r) {
        $m = listing_mirrors($r);

        /* Mirrors migrations.php 002_listing_search_columns: slug the title,
         * fall back to make/model/year when the title reduces to the "listing"
         * placeholder, then suffix -2, -3, ... until the slug is free. */
        $base = tp_slugify($m['title']);
        if ($base === 'listing') {
            $base = tp_slugify($m['manufacturer'] . '-' . $m['model'] . '-' . $m['year']);
        }
        $slug = $base;
        $suffix = 2;
        while (isset($takenSlugs[$slug])) {
            $slug = $base . '-' . ($suffix++);
        }
        $takenSlugs[$slug] = true;

        $ins->execute([
            ':id'         => $r['id'],
            ':slug'       => $slug,
            ':status'     => 'published',
            ':ord'        => $ord++,
            ':data'       => json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ':title'      => $m['title'],
            ':category'   => $m['category'],
            ':manufacturer' => $m['manufacturer'],
            ':model'      => $m['model'],
            ':year'       => $m['year'],
            ':price'      => $m['price'],
            ':cond'       => $m['condition_name'],
            ':state'      => $m['state_name'],
            ':location'   => $m['location'],
            ':dealer'     => $m['dealer'],
            ':vin'        => $m['vin'],
            ':updated'    => $m['updated'],
            ':isAT'       => $m['isAT'],
            ':isEF'       => $m['isEF'],
            ':isFeatured' => $m['isFeatured'],
            ':isPremium'  => $m['isPremium'],
        ]);
    }
    $db->commit();
} catch (Throwable $err) {
    $db->rollBack();
    fwrite(STDERR, 'Insert failed: ' . $err->getMessage() . "\n");
    exit(1);
}

echo 'Inserted ' . count($rows) . " rows.\n";

$err = regen_public_data($db);
echo $err === null
    ? 'Regenerated ' . TP_PUBLIC_DATA . "\n"
    : "ERR: $err\n";

/* Keep data/tp_data.json in sync so a future `php admin/inc/seed.php`
 * (which TRUNCATEs and re-imports) does not drop these rows. */
$mirror = TP_PROJECT_DIR . '/data/tp_data.json';
if (is_file($mirror)) {
    $tp = json_decode((string) file_get_contents($mirror), true);
    if (is_array($tp) && isset($tp['listings']) && is_array($tp['listings'])) {
        /* Under --replace the mirror still holds the previous batch; drop any
         * row in the generated range so the file matches the database. */
        if ($opts['replace']) {
            $tp['listings'] = array_values(array_filter(
                $tp['listings'],
                static fn($l) => (int) ($l['id'] ?? 0) < GEN_ID_BASE
            ));
        }
        $have = [];
        foreach ($tp['listings'] as $l) {
            $have[(int) ($l['id'] ?? 0)] = true;
        }
        $added = 0;
        foreach ($rows as $r) {
            if (isset($have[$r['id']])) {
                continue;
            }
            $tp['listings'][] = $r;
            $added++;
        }
        $tp['totalCount'] = count($tp['listings']);
        file_put_contents(
            $mirror,
            json_encode($tp, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
            LOCK_EX
        );
        echo "Appended $added rows to data/tp_data.json (totalCount {$tp['totalCount']}).\n";
    } else {
        echo "WARN: could not parse data/tp_data.json - skipped mirror update.\n";
    }
}
