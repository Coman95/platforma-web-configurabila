<?php

/**
 * ConfigEngine.php
 * Citire / scriere a configuratiei JSON per tenant in /configs/{slug}.json.
 * JSON-ul este referinta centrala de configurare pentru generarea site-ului.
 */
class ConfigEngine
{
    /** @var string */
    private $configsDir;

    public function __construct(?string $configsDir = null)
    {
        $this->configsDir = $configsDir ?? __DIR__ . '/../configs';
        if (!is_dir($this->configsDir)) {
            mkdir($this->configsDir, 0775, true);
        }
    }

    /**
     * Transforma un nume in slug: lowercase, cratime in loc de spatii.
     * "Salon Aura" -> "salon-aura"
     */
    public static function slugify(string $name): string
    {
        $name = trim($name);
        // Translitereaza diacriticele romanesti uzuale.
        $name = strtr($name, [
            'ă' => 'a', 'â' => 'a', 'î' => 'i', 'ș' => 's', 'ț' => 't',
            'Ă' => 'a', 'Â' => 'a', 'Î' => 'i', 'Ș' => 's', 'Ț' => 't',
        ]);
        $name = mb_strtolower($name, 'UTF-8');
        $name = preg_replace('/[^a-z0-9]+/', '-', $name);
        return trim($name, '-');
    }

    /**
     * Valideaza structura minima a configuratiei.
     * @return string[] lista de erori (goala daca e valid)
     */
    public function validate(array $config): array
    {
        $errors = [];

        if (empty($config['template'])) {
            $errors[] = 'Lipseste template-ul ales.';
        }
        if (empty($config['branding']['business_name'])) {
            $errors[] = 'Lipseste numele afacerii.';
        }

        return $errors;
    }

    /**
     * Salveaza configuratia ca JSON in /configs/{slug}.json.
     */
    public function save(string $slug, array $config): string
    {
        $slug = self::slugify($slug);
        if ($slug === '') {
            throw new InvalidArgumentException('Slug invalid.');
        }

        $path = $this->configsDir . '/' . $slug . '.json';
        $json = json_encode(
            $config,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );

        if ($json === false) {
            throw new RuntimeException('Serializare JSON esuata: ' . json_last_error_msg());
        }

        if (file_put_contents($path, $json) === false) {
            throw new RuntimeException('Scriere config esuata: ' . $path);
        }

        return $slug;
    }

    /**
     * Citeste configuratia tenant-ului.
     */
    public function load(string $slug): array
    {
        $slug = self::slugify($slug);
        $path = $this->configsDir . '/' . $slug . '.json';

        if (!is_file($path)) {
            throw new RuntimeException('Config inexistent pentru: ' . $slug);
        }

        $data = json_decode(file_get_contents($path), true);
        if (!is_array($data)) {
            throw new RuntimeException('Config JSON corupt: ' . $slug);
        }

        return $data;
    }

    public function exists(string $slug): bool
    {
        $slug = self::slugify($slug);
        return is_file($this->configsDir . '/' . $slug . '.json');
    }
}
