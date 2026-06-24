<?php

/**
 * index.php - front controller (entry point unic).
 * Toate cererile (mai putin fisierele reale) sunt rutate aici prin .htaccess.
 */

declare(strict_types=1);

require __DIR__ . '/../src/Database.php';
require __DIR__ . '/../src/Router.php';
require __DIR__ . '/../src/ConfigEngine.php';
require __DIR__ . '/../src/TemplateRenderer.php';
require __DIR__ . '/../modules/booking/BookingModule.php';
require __DIR__ . '/../modules/ecommerce/DiscountEngine.php';

/**
 * Creeaza sau actualizeaza un tenant pe baza slug-ului si returneaza id-ul.
 * Tenantii sunt randuri intr-o singura tabela (multi-tenant shared-schema).
 */
function upsert_tenant(string $slug, string $name, string $email): int
{
    $pdo = Database::getConnection();
    $stmt = $pdo->prepare('SELECT id FROM tenants WHERE slug = :slug');
    $stmt->execute([':slug' => $slug]);
    $id = $stmt->fetchColumn();

    if ($id !== false) {
        $upd = $pdo->prepare('UPDATE tenants SET name = :name, email = :email WHERE id = :id');
        $upd->execute([':name' => $name, ':email' => $email, ':id' => $id]);
        return (int) $id;
    }

    $ins = $pdo->prepare('INSERT INTO tenants (name, slug, email) VALUES (:name, :slug, :email)');
    $ins->execute([':name' => $name, ':slug' => $slug, ':email' => $email]);
    return (int) $pdo->lastInsertId();
}

/**
 * Pipeline complet de publicare: valideaza, salveaza config JSON, inregistreaza
 * tenant-ul, persista config + module in DB, pregateste sloturi booking si
 * genereaza site-ul static. Reutilizat de /api/publish si de ruta demo.
 *
 * @throws InvalidArgumentException la erori de validare (mesaj = erori \n-separate)
 * @return array{slug:string, url:string}
 */
function publish_site(array $body): array
{
    $engine   = new ConfigEngine();
    $renderer = new TemplateRenderer();

    $errors = $engine->validate($body);
    if ($errors) {
        throw new InvalidArgumentException(implode("\n", $errors));
    }

    $businessName = $body['branding']['business_name'] ?? '';
    $body['created_at'] = $body['created_at'] ?? gmdate('Y-m-d\TH:i:s\Z');

    $slug = $engine->save($businessName, $body);

    // Inregistreaza tenant-ul in DB (multi-tenant shared-schema).
    $email    = $body['fields']['email'] ?? '';
    $tenantId = upsert_tenant($slug, $businessName, $email);

    // Persista configuratia si modulele active (config-ul curat, inainte de
    // flag-urile interne de randare).
    $modules       = $body['modules'] ?? [];
    $modulesConfig = $body['modules_config'] ?? [];
    persist_config($tenantId, basename($body['template'] ?? ''), $body);
    persist_modules($tenantId, $modules, $modulesConfig);

    // Daca modulul booking e activ: pregateste sloturi conform programului ales.
    if (in_array('booking', $modules, true)) {
        $schedule = $modulesConfig['booking']['schedule'] ?? null;
        $duration = (int) ($modulesConfig['booking']['duration'] ?? 60);
        (new BookingModule(Database::getConnection()))->ensureSlots($tenantId, $schedule, $duration);
        $body['fields']['has_booking'] = '1';
        $body['fields']['tenant_slug'] = $slug;
    }

    // Modul e-commerce: expune produsele (cu id stabil) si moneda pentru storefront.
    if (in_array('ecommerce', $modules, true)) {
        $shop = $modulesConfig['ecommerce'] ?? [];
        $products = [];
        foreach (($shop['products'] ?? []) as $i => $p) {
            $products[] = [
                'id'          => $i, // id = pozitia in lista (autoritar pe server)
                'name'        => (string) ($p['name'] ?? ''),
                'price'       => (float) ($p['price'] ?? 0),
                'description' => (string) ($p['description'] ?? ''),
                'image'       => (string) ($p['image'] ?? ''),
            ];
        }
        $body['fields']['has_ecommerce']           = '1';
        $body['fields']['tenant_slug']             = $slug;
        $body['fields']['ecommerce_currency']      = (string) ($shop['currency'] ?? 'RON');
        $body['fields']['ecommerce_products_json'] = json_encode($products, JSON_UNESCAPED_UNICODE);
    }

    $renderer->generate($body, $slug);

    return ['slug' => $slug, 'url' => '/sites/' . $slug . '/'];
}

/** Returneaza id-ul tenant-ului dupa slug, sau null daca nu exista. */
function tenant_id_by_slug(string $slug): ?int
{
    $stmt = Database::getConnection()->prepare('SELECT id FROM tenants WHERE slug = :slug');
    $stmt->execute([':slug' => $slug]);
    $id = $stmt->fetchColumn();
    return $id === false ? null : (int) $id;
}

/**
 * Salveaza configuratia tenant-ului si in DB (pe langa fisierul JSON).
 * Un singur rand per tenant (UPSERT pe tenant_id).
 */
function persist_config(int $tenantId, string $templateSlug, array $config): void
{
    $pdo = Database::getConnection();

    $stmt = $pdo->prepare('SELECT id FROM templates WHERE slug = :slug');
    $stmt->execute([':slug' => $templateSlug]);
    $templateId = $stmt->fetchColumn();
    if ($templateId === false) {
        return; // template necunoscut -> nu legam
    }

    $json = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    // UPSERT (SQLite 3.24+) pe indexul unic configs(tenant_id).
    $up = $pdo->prepare("
        INSERT INTO configs (tenant_id, template_id, config_json, created_at, updated_at)
        VALUES (:tenant, :template, :json, datetime('now'), datetime('now'))
        ON CONFLICT(tenant_id) DO UPDATE SET
            template_id = excluded.template_id,
            config_json = excluded.config_json,
            updated_at  = datetime('now')
    ");
    $up->execute([':tenant' => $tenantId, ':template' => (int) $templateId, ':json' => $json]);
}

/**
 * Sincronizeaza modulele active ale tenant-ului in tabela de legatura.
 * Reflecta exact selectia curenta (sterge ce nu mai e selectat).
 */
function persist_modules(int $tenantId, array $moduleSlugs, array $moduleSettings = []): void
{
    $pdo = Database::getConnection();
    $pdo->prepare('DELETE FROM tenant_modules WHERE tenant_id = :t')->execute([':t' => $tenantId]);

    if (!$moduleSlugs) {
        return;
    }

    $sel = $pdo->prepare('SELECT id FROM modules WHERE slug = :slug');
    $ins = $pdo->prepare("
        INSERT OR IGNORE INTO tenant_modules (tenant_id, module_id, settings_json, enabled_at)
        VALUES (:tenant, :module, :settings, datetime('now'))
    ");
    foreach ($moduleSlugs as $slug) {
        $sel->execute([':slug' => $slug]);
        $moduleId = $sel->fetchColumn();
        if ($moduleId !== false) {
            $settings = isset($moduleSettings[$slug])
                ? json_encode($moduleSettings[$slug], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : null;
            $ins->execute([':tenant' => $tenantId, ':module' => (int) $moduleId, ':settings' => $settings]);
        }
    }
}

// Bootstrap DB (idempotent).
Database::initSchema();
Database::seed();

$ROOT = dirname(__DIR__);

/** Trimite un raspuns JSON si opreste executia. */
function json_out($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Afiseaza o pagina simpla de confirmare pentru formularul de contact (fara JS). */
function contact_page(bool $ok, string $message): void
{
    $back = $_SERVER['HTTP_REFERER'] ?? '/';
    http_response_code($ok ? 200 : 422);
    header('Content-Type: text/html; charset=utf-8');
    $color = $ok ? '#28a745' : '#e0245e';
    $safeMsg  = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    $safeBack = htmlspecialchars($back, ENT_QUOTES, 'UTF-8');
    echo "<!DOCTYPE html><html lang='ro'><head><meta charset='utf-8'>"
       . "<meta name='viewport' content='width=device-width, initial-scale=1'>"
       . "<title>Contact</title></head>"
       . "<body style='font-family:sans-serif;max-width:520px;margin:4rem auto;text-align:center;padding:0 1rem'>"
       . "<h1 style='color:$color'>$safeMsg</h1>"
       . "<p><a href='$safeBack' style='color:#2e5bff'>&larr; Inapoi la site</a></p>"
       . "</body></html>";
    exit;
}

/** Citeste si decodeaza corpul JSON al cererii. */
function json_in(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '[]', true);
    return is_array($data) ? $data : [];
}

$router = new Router();

// --- UI wizard ---
$router->get('/', function () {
    header('Location: /wizard');
    exit;
});

$router->get('/wizard', function () use ($ROOT) {
    readfile($ROOT . '/wizard/index.html');
    exit;
});

// Servire assets wizard (CSS/JS) - fallback pentru cazul cand docroot != public.
$router->get('/wizard/{file}', function ($p) use ($ROOT) {
    $file = basename($p['file']);
    $path = $ROOT . '/wizard/' . $file;
    if (!is_file($path)) {
        http_response_code(404);
        exit;
    }
    $ext = pathinfo($path, PATHINFO_EXTENSION);
    $types = ['js' => 'application/javascript', 'css' => 'text/css', 'html' => 'text/html'];
    header('Content-Type: ' . ($types[$ext] ?? 'text/plain') . '; charset=utf-8');
    readfile($path);
    exit;
});

// --- API ---

// Lista template-uri disponibile (+ fields.json al fiecaruia).
$router->get('/api/templates', function () use ($ROOT) {
    $pdo = Database::getConnection();
    $rows = $pdo->query('SELECT name, slug, preview_image_url, demo_url FROM templates')->fetchAll();

    foreach ($rows as &$row) {
        $fieldsPath = $ROOT . '/templates/' . $row['slug'] . '/fields.json';
        $schema = is_file($fieldsPath) ? json_decode(file_get_contents($fieldsPath), true) : [];
        $row['fields']  = $schema['fields'] ?? [];
        $row['modules'] = $schema['modules'] ?? []; // module suportate de aceasta tema
    }
    json_out($rows);
});

// Lista module optionale.
$router->get('/api/modules', function () {
    $pdo = Database::getConnection();
    $rows = $pdo->query('SELECT name, slug, description, price, is_active FROM modules')->fetchAll();
    json_out($rows);
});

// Salveaza configuratia JSON.
$router->post('/api/config/save', function () {
    $body = json_in();
    $engine = new ConfigEngine();

    $errors = $engine->validate($body);
    if ($errors) {
        json_out(['error' => 'Validare esuata', 'details' => $errors], 422);
    }

    $businessName = $body['branding']['business_name'] ?? '';
    $body['created_at'] = $body['created_at'] ?? gmdate('Y-m-d\TH:i:s\Z');

    try {
        $slug = $engine->save($businessName, $body);
        json_out(['ok' => true, 'slug' => $slug]);
    } catch (Throwable $e) {
        json_out(['error' => $e->getMessage()], 400);
    }
});

// Genereaza si publica site-ul.
$router->post('/api/publish', function () {
    $body = json_in();
    try {
        $res = publish_site($body);
        json_out(['ok' => true] + $res);
    } catch (InvalidArgumentException $e) {
        // Erori de validare.
        json_out(['error' => 'Validare esuata', 'details' => explode("\n", $e->getMessage())], 422);
    } catch (Throwable $e) {
        json_out(['error' => $e->getMessage()], 400);
    }
});

// --- Demo ---

// Configurari demo complete, una per tema. Fiecare ruta /demo_<tema> genereaza
// site-ul (mereu proaspat) si redirectioneaza catre el. Util pentru prezentari.
function demo_configs(): array
{
    // Program saptamanal reutilizat de demo-urile cu booking.
    $schedule = [
        'mon' => ['open' => true,  'start' => '09:00', 'end' => '18:00'],
        'tue' => ['open' => true,  'start' => '09:00', 'end' => '18:00'],
        'wed' => ['open' => true,  'start' => '09:00', 'end' => '18:00'],
        'thu' => ['open' => true,  'start' => '09:00', 'end' => '18:00'],
        'fri' => ['open' => true,  'start' => '09:00', 'end' => '18:00'],
        'sat' => ['open' => true,  'start' => '10:00', 'end' => '14:00'],
        'sun' => ['open' => false],
    ];

    return [
        // ---- Dimension: salon de infrumusetare ----
        'dimension' => [
            'template' => 'dimension',
            'branding' => [
                'business_name' => 'Salon Aura',
                'description'   => 'Frumusete si relaxare in inima Clujului',
                'logo_url'      => 'https://placehold.co/160x160/c94b6d/ffffff/png?text=Aura',
            ],
            'fields' => [
                'header_subtitle' => 'Salon de infrumusetare premium din Cluj-Napoca',
                'intro_title'     => 'Bine ai venit la Salon Aura',
                'intro_text'      => 'Te asteptam intr-un spatiu modern si relaxant, unde echipa noastra de specialisti are grija de tine. Oferim servicii complete de coafura, manichiura, make-up si ingrijire faciala, cu produse profesionale de top.',
                'intro_image'     => 'https://picsum.photos/seed/aura-intro/900/550',
                'work_title'      => 'Serviciile noastre',
                'work_text'       => 'Coafura (tuns, vopsit, coafat eveniment), manichiura si pedichiura cu gel, make-up profesional pentru orice ocazie, tratamente faciale si de ingrijire a tenului.',
                'work_image'      => 'https://picsum.photos/seed/aura-work/900/550',
                'about_title'     => 'Despre noi',
                'about_text'      => 'Salon Aura a fost deschis in 2015 si de atunci a devenit unul dintre cele mai apreciate saloane din Cluj. Ne mandrim cu o echipa pasionata, instruita constant in cele mai noi tehnici.',
                'about_image'     => 'https://picsum.photos/seed/aura-about/900/550',
                'contact_text'    => 'Ai o intrebare sau vrei o programare? Scrie-ne prin formular sau suna-ne direct.',
                'phone'           => '0740 123 456',
                'email'           => 'contact@salon-aura.ro',
                'address'         => 'Str. Memorandumului nr. 12, Cluj-Napoca',
                'social_facebook'  => 'https://facebook.com/salonaura',
                'social_instagram' => 'https://instagram.com/salonaura',
            ],
            'modules' => ['booking'],
            'modules_config' => ['booking' => ['duration' => 60, 'schedule' => $schedule]],
        ],

        // ---- Hyperspace: sala de fitness ----
        'hyperspace' => [
            'template' => 'hyperspace',
            'branding' => [
                'business_name' => 'FitZone',
                'logo_url'      => 'https://placehold.co/160x160/5e42a6/ffffff/png?text=FitZone',
            ],
            'fields' => [
                'intro_text'       => 'Sala de fitness moderna din Cluj-Napoca, cu echipamente de ultima generatie si antrenori certificati. Transforma-ti corpul si mintea alaturi de noi.',
                'spotlight1_title' => 'Echipamente moderne',
                'spotlight1_text'  => 'Aparate cardio si de forta de la cei mai buni producatori, intretinute impecabil pentru antrenamente sigure si eficiente.',
                'spotlight2_title' => 'Antrenori dedicati',
                'spotlight2_text'  => 'Echipa noastra de antrenori certificati iti construieste un program personalizat in functie de obiectivele tale.',
                'spotlight3_title' => 'Clase de grup',
                'spotlight3_text'  => 'Spinning, yoga, pilates si HIIT — alege din zeci de clase saptamanale incluse in abonament.',
                'services_title'   => 'Ce iti oferim',
                'services_text'    => 'Tot ce ai nevoie pentru un stil de viata sanatos, intr-un singur loc.',
                'feature1_title'   => 'Sala de forta',  'feature1_text' => 'Zona completa de greutati libere si aparate ghidate.',
                'feature2_title'   => 'Zona cardio',    'feature2_text' => 'Benzi, biciclete si eliptice cu ecrane interactive.',
                'feature3_title'   => 'Vestiare moderne','feature3_text' => 'Dusuri, saune si dulapuri securizate.',
                'feature4_title'   => 'Antrenament personal', 'feature4_text' => 'Sedinte 1-la-1 cu antrenori certificati.',
                'feature5_title'   => 'Nutritie',       'feature5_text' => 'Consiliere nutritionala pentru rezultate rapide.',
                'feature6_title'   => 'Aplicatie mobila','feature6_text' => 'Rezerva clase si urmareste-ti progresul din telefon.',
                'contact_text'     => 'Vino la o sedinta gratuita de prezentare. Te asteptam!',
                'phone'            => '0741 222 333',
                'email'            => 'salut@fitzone.ro',
                'address'          => 'Bd. 21 Decembrie 1989 nr. 50, Cluj-Napoca',
                'social_facebook'  => 'https://facebook.com/fitzone',
                'social_instagram' => 'https://instagram.com/fitzone',
            ],
            'modules' => ['booking', 'ecommerce'],
            'modules_config' => [
                'booking' => ['duration' => 60, 'schedule' => $schedule],
                'ecommerce' => [
                    'currency' => 'RON',
                    'products' => [
                        ['name' => 'Abonament lunar', 'price' => 150, 'description' => 'Acces nelimitat la sala timp de o luna.', 'image' => 'https://picsum.photos/seed/gym1/500/400'],
                        ['name' => 'Proteine Whey 1kg', 'price' => 120, 'description' => 'Supliment proteic, aroma vanilie.', 'image' => 'https://picsum.photos/seed/gym2/500/400'],
                        ['name' => 'Shaker FitZone', 'price' => 25, 'description' => 'Recipient 600ml cu logo.', 'image' => 'https://picsum.photos/seed/gym3/500/400'],
                    ],
                    // Demonstreaza discountul CANTITATIV (3+ buc din acelasi produs).
                    'discount' => ['type' => 'product_qty', 'tiers' => [['threshold' => 3, 'percent' => 15]]],
                ],
            ],
        ],

        // ---- Stellar: cabinet stomatologic ----
        'stellar' => [
            'template' => 'stellar',
            'branding' => [
                'business_name' => 'DentArt',
                'logo_url'      => 'https://placehold.co/100x100/5b8def/ffffff/png?text=DA',
            ],
            'fields' => [
                'header_subtitle'   => 'Cabinet stomatologic modern in Cluj-Napoca',
                'intro_title'       => 'Zambetul tau, prioritatea noastra',
                'intro_text'        => 'La DentArt imbinam tehnologia moderna cu o abordare blanda si prietenoasa. Oferim servicii stomatologice complete pentru intreaga familie, intr-un mediu relaxant.',
                'first_title'       => 'Serviciile noastre',
                'feature1_title'    => 'Stomatologie generala', 'feature1_text' => 'Consultatii, detartraj, plombe si tratamente de carie.',
                'feature2_title'    => 'Estetica dentara',      'feature2_text' => 'Albire profesionala si fatete pentru un zambet perfect.',
                'feature3_title'    => 'Implantologie',         'feature3_text' => 'Solutii moderne de implant pentru dinti lipsa.',
                'second_title'      => 'De ce DentArt',
                'second_subtitle'   => 'Experienta, tehnologie si grija pentru pacient.',
                'second_text'       => 'De peste 10 ani avem grija de zambetele clujenilor. Folosim aparatura digitala de ultima generatie, sterilizare riguroasa si materiale premium. Echipa noastra de medici se formeaza continuu pentru a-ti oferi cele mai bune tratamente.',
                'stat1_value' => '5000+', 'stat1_label' => 'Pacienti',
                'stat2_value' => '12',    'stat2_label' => 'Ani experienta',
                'stat3_value' => '6',     'stat3_label' => 'Medici',
                'stat4_value' => '98%',   'stat4_label' => 'Multumiti',
                'stat5_value' => '24/7',  'stat5_label' => 'Urgente',
                'cta_title'   => 'Programeaza o consultatie',
                'cta_text'    => 'Primul pas catre un zambet sanatos e la un click distanta.',
                'footer_about_title' => 'Despre DentArt',
                'footer_about_text'  => 'Cabinet stomatologic dedicat sanatatii si frumusetii zambetului tau.',
                'phone'   => '0742 555 666',
                'email'   => 'programari@dentart.ro',
                'address' => 'Str. Republicii nr. 8, Cluj-Napoca',
                'social_facebook'  => 'https://facebook.com/dentart',
                'social_instagram' => 'https://instagram.com/dentart',
            ],
            'modules' => ['booking', 'ecommerce'],
            'modules_config' => [
                'booking' => ['duration' => 30, 'schedule' => $schedule],
                'ecommerce' => [
                    'currency' => 'RON',
                    'products' => [
                        ['name' => 'Periuta electrica', 'price' => 180, 'description' => 'Periuta sonica cu 3 moduri.', 'image' => 'https://picsum.photos/seed/dent1/500/400'],
                        ['name' => 'Pasta de dinti pro', 'price' => 35, 'description' => 'Pasta profesionala pentru albire.', 'image' => 'https://picsum.photos/seed/dent2/500/400'],
                        ['name' => 'Apa de gura 500ml', 'price' => 28, 'description' => 'Antibacteriana, fara alcool.', 'image' => 'https://picsum.photos/seed/dent3/500/400'],
                    ],
                    // Demonstreaza discountul VALORIC (praguri pe totalul comenzii).
                    'discount' => ['type' => 'order_value', 'tiers' => [['threshold' => 200, 'percent' => 10], ['threshold' => 400, 'percent' => 15]]],
                ],
            ],
        ],

        // ---- Ethereal: studio foto (FARA module) ----
        'ethereal' => [
            'template' => 'ethereal',
            'branding' => [
                'business_name' => 'Studio Lumina',
                'logo_url'      => 'https://placehold.co/160x160/222222/ffffff/png?text=Lumina',
            ],
            'fields' => [
                'banner_text'      => 'Studio foto profesional in Cluj-Napoca. Surprindem povestea ta in imagini care dureaza o viata.',
                'spotlight1_title' => 'Sedinte foto creative',
                'spotlight1_text'  => 'Portret, fashion, evenimente sau corporate — fiecare cadru e gandit pana la cel mai mic detaliu.',
                'spotlight2_title' => 'Echipamente profesionale',
                'spotlight2_text'  => 'Lumini de studio, fundaluri variate si aparatura de top pentru rezultate impecabile.',
                'features_title'   => 'Ce fotografiem',
                'features_text'    => 'Servicii foto pentru orice ocazie importanta din viata ta.',
                'icon1_label' => 'Portret',  'icon2_label' => 'Nunti',     'icon3_label' => 'Evenimente',
                'icon4_label' => 'Produse',  'icon5_label' => 'Fashion',   'icon6_label' => 'Corporate',
                'gallery_title'    => 'Portofoliu',
                'gallery_text'     => 'Cateva dintre lucrarile noastre recente.',
                'contact_text'     => 'Hai sa discutam despre proiectul tau foto. Scrie-ne!',
                'phone'   => '0743 777 888',
                'email'   => 'contact@studiolumina.ro',
                'address' => 'Str. Horea nr. 25, Cluj-Napoca',
                'social_facebook'  => 'https://facebook.com/studiolumina',
                'social_instagram' => 'https://instagram.com/studiolumina',
            ],
            'modules' => [],
        ],
    ];
}

// Inregistreaza cate o ruta /demo_<tema> pentru fiecare configurare demo.
foreach (demo_configs() as $tplSlug => $cfg) {
    $router->get('/demo_' . $tplSlug, function () use ($cfg) {
        try {
            $res = publish_site($cfg);
            header('Location: ' . $res['url']);
            exit;
        } catch (Throwable $e) {
            http_response_code(500);
            echo 'Generare demo esuata: ' . htmlspecialchars($e->getMessage());
            exit;
        }
    });
}

// --- API booking ---

// Sloturile disponibile pentru un tenant (dupa slug).
$router->post('/api/booking/slots', function () {
    $body = json_in();
    $slug = ConfigEngine::slugify($body['tenant'] ?? '');
    $tenantId = $slug ? tenant_id_by_slug($slug) : null;
    if ($tenantId === null) {
        json_out(['error' => 'Tenant inexistent.'], 404);
    }
    $booking = new BookingModule(Database::getConnection());
    json_out(['days' => $booking->upcomingSlotsByDay($tenantId)]);
});

// Creeaza o rezervare.
$router->post('/api/booking/reserve', function () {
    $body = json_in();
    $slug = ConfigEngine::slugify($body['tenant'] ?? '');
    $tenantId = $slug ? tenant_id_by_slug($slug) : null;
    if ($tenantId === null) {
        json_out(['error' => 'Tenant inexistent.'], 404);
    }

    $slotId = (int) ($body['slot_id'] ?? 0);
    $name   = trim($body['client_name'] ?? '');
    $email  = trim($body['client_email'] ?? '');
    $phone  = trim($body['client_phone'] ?? '');

    if ($slotId <= 0 || $name === '' || $email === '') {
        json_out(['error' => 'Date invalide: nume, email si slot sunt obligatorii.'], 422);
    }

    $booking = new BookingModule(Database::getConnection());
    try {
        $id = $booking->reserve($tenantId, $slotId, $name, $email, $phone);
        json_out(['ok' => true, 'booking_id' => $id]);
    } catch (RuntimeException $e) {
        $code = $e->getCode() ?: 400;
        json_out(['error' => $e->getMessage()], $code);
    }
});

// --- API e-commerce ---

// Primeste o comanda, calculeaza discountul pe SERVER (autoritar), o stocheaza
// si trimite email catre magazin. Preturile si regulile vin din config, NU din client.
$router->post('/api/order', function () {
    $body  = json_in();
    $slug  = ConfigEngine::slugify($body['tenant'] ?? '');
    $name  = trim($body['client_name'] ?? '');
    $email = trim($body['client_email'] ?? '');
    $phone = trim($body['client_phone'] ?? '');
    $lines = $body['items'] ?? []; // [{product_id, qty}, ...]

    $tenantId = $slug ? tenant_id_by_slug($slug) : null;
    if ($tenantId === null) {
        json_out(['error' => 'Magazin inexistent.'], 404);
    }
    if ($name === '' || $email === '' || !is_array($lines) || !count($lines)) {
        json_out(['error' => 'Comanda invalida: nume, email si cel putin un produs sunt necesare.'], 422);
    }

    // Incarca configul magazinului (sursa autoritara pentru preturi + reguli).
    try {
        $config = (new ConfigEngine())->load($slug);
    } catch (Throwable $e) {
        json_out(['error' => 'Configurarea magazinului nu a putut fi incarcata.'], 500);
    }
    $shop     = $config['modules_config']['ecommerce'] ?? [];
    $products = $shop['products'] ?? [];
    $discountCfg = $shop['discount'] ?? ['type' => '', 'tiers' => []];

    // Construieste cosul folosind preturile din config (dupa id = pozitie).
    $items = [];
    foreach ($lines as $l) {
        $pid = (int) ($l['product_id'] ?? -1);
        $qty = max(1, (int) ($l['qty'] ?? 0));
        if (!isset($products[$pid])) {
            continue;
        }
        $items[] = [
            'name'  => (string) $products[$pid]['name'],
            'price' => (float) $products[$pid]['price'],
            'qty'   => $qty,
        ];
    }
    if (!count($items)) {
        json_out(['error' => 'Niciun produs valid in comanda.'], 422);
    }

    // Pentru fidelizare: cate comenzi anterioare are acest email la acest magazin.
    $prev = 0;
    if (($discountCfg['type'] ?? '') === 'loyalty') {
        $stmt = Database::getConnection()->prepare(
            'SELECT COUNT(*) FROM orders WHERE tenant_id = :t AND client_email = :e'
        );
        $stmt->execute([':t' => $tenantId, ':e' => $email]);
        $prev = (int) $stmt->fetchColumn();
    }

    $calc = DiscountEngine::compute($items, $discountCfg, $prev);

    // Stocheaza comanda + liniile.
    $pdo = Database::getConnection();
    $ins = $pdo->prepare("
        INSERT INTO orders (tenant_id, client_name, client_email, client_phone, subtotal, discount, total, discount_label)
        VALUES (:t, :n, :e, :p, :sub, :disc, :tot, :lbl)
    ");
    $ins->execute([
        ':t' => $tenantId, ':n' => $name, ':e' => $email, ':p' => $phone,
        ':sub' => $calc['subtotal'], ':disc' => $calc['discount'], ':tot' => $calc['total'],
        ':lbl' => $calc['label'],
    ]);
    $orderId = (int) $pdo->lastInsertId();

    $insItem = $pdo->prepare("
        INSERT INTO order_items (order_id, product_name, unit_price, qty, line_total)
        VALUES (:o, :n, :u, :q, :lt)
    ");
    foreach ($items as $it) {
        $insItem->execute([
            ':o' => $orderId, ':n' => $it['name'], ':u' => $it['price'],
            ':q' => $it['qty'], ':lt' => round($it['price'] * $it['qty'], 2),
        ]);
    }

    // Trimite email catre magazin (best-effort, fara a bloca comanda).
    $tenant = $pdo->prepare('SELECT name, email FROM tenants WHERE id = :id');
    $tenant->execute([':id' => $tenantId]);
    $t = $tenant->fetch();
    if ($t && $t['email']) {
        $rows = '';
        foreach ($items as $it) {
            $rows .= "- {$it['name']} x{$it['qty']} = " . number_format($it['price'] * $it['qty'], 2) . " RON\n";
        }
        $mailBody = "Comanda noua #$orderId pe site-ul {$t['name']}\n\n"
                  . "Client: $name\nEmail: $email\nTelefon: $phone\n\n"
                  . "Produse:\n$rows\n"
                  . "Subtotal: " . number_format($calc['subtotal'], 2) . " RON\n"
                  . "Discount: " . number_format($calc['discount'], 2) . " RON" . ($calc['label'] ? " ({$calc['label']})" : '') . "\n"
                  . "TOTAL: " . number_format($calc['total'], 2) . " RON\n";
        $headers = "From: no-reply@" . ($_SERVER['HTTP_HOST'] ?? 'localhost') . "\r\n"
                 . "Reply-To: $email\r\nContent-Type: text/plain; charset=utf-8\r\n";
        if (!@mail($t['email'], "Comanda noua #$orderId", $mailBody, $headers)) {
            error_log("[order] #$orderId catre {$t['email']}: total {$calc['total']} RON");
        }
    }

    json_out([
        'ok'       => true,
        'order_id' => $orderId,
        'subtotal' => $calc['subtotal'],
        'discount' => $calc['discount'],
        'total'    => $calc['total'],
        'label'    => $calc['label'],
    ]);
});

// --- API contact ---

// Primeste mesajul din formularul de contact al unui site si il trimite pe
// email catre tenant. NU stocheaza nimic in DB (conform cerintelor).
// Accepta atat form POST clasic (din teme) cat si JSON.
$router->post('/api/contact', function () {
    // Formularele temelor trimit form-urlencoded; fallback pe JSON.
    $src   = !empty($_POST) ? $_POST : json_in();
    $slug  = ConfigEngine::slugify($src['tenant'] ?? '');
    $name  = trim($src['name'] ?? '');
    $email = trim($src['email'] ?? '');
    $text  = trim($src['message'] ?? '');

    $wantsJson = strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false;

    // Validare (doar prezenta campurilor, fara verificare de format email).
    $valid = $slug !== '' && $name !== '' && $text !== '' && $email !== '';
    $tenant = null;
    if ($valid) {
        $stmt = Database::getConnection()->prepare('SELECT name, email FROM tenants WHERE slug = :slug');
        $stmt->execute([':slug' => $slug]);
        $tenant = $stmt->fetch() ?: null;
    }

    if (!$valid || $tenant === null) {
        $msg = 'Date invalide sau destinatar inexistent.';
        $wantsJson ? json_out(['error' => $msg], 422) : contact_page(false, $msg);
    }

    // Compune si trimite email-ul catre tenant.
    $to      = $tenant['email'];
    $subject = 'Mesaj nou de pe site: ' . $tenant['name'];
    $bodyTxt = "Ai primit un mesaj nou prin formularul de contact.\n\n"
             . "Nume: $name\n"
             . "Email: $email\n\n"
             . "Mesaj:\n$text\n";
    $headers = "From: no-reply@" . ($_SERVER['HTTP_HOST'] ?? 'localhost') . "\r\n"
             . "Reply-To: $email\r\n"
             . "Content-Type: text/plain; charset=utf-8\r\n";

    $sent = @mail($to, $subject, $bodyTxt, $headers);
    if (!$sent) {
        // Pe localhost mail() poate esua (lipsa SMTP). Logam pentru proba in demo.
        error_log("[contact] catre $to de la $email: $text");
    }

    // Raspuns: pentru demo consideram mesajul preluat chiar daca SMTP lipseste local.
    if ($wantsJson) {
        json_out(['ok' => true]);
    }
    contact_page(true, 'Mesajul tau a fost trimis. Multumim!');
});

// Notă: site-urile generate stau in public/sites/{slug}/ si sunt servite
// direct de Apache ca fisiere statice (vezi .htaccess: cererile catre
// fisiere/directoare reale nu sunt rescrise). Nu e nevoie de ruta PHP aici.

$router->dispatch(
    $_SERVER['REQUEST_METHOD'] ?? 'GET',
    $_SERVER['REQUEST_URI'] ?? '/'
);
