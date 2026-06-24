<?php

/**
 * TemplateRenderer.php
 * Genereaza site-ul de prezentare dintr-un template HTML5UP complet.
 *
 * Pasi:
 *   1. Copiaza intreg folderul template-ului (index.html + assets/ + images/)
 *      in /public/sites/{slug}/ -> astfel CSS/JS/imaginile se incarca nativ.
 *   2. Inlocuieste placeholder-ele {{cheie}} din index.html cu valorile din config.
 *
 * Se foloseste str_replace (nu DOM/XPath) pentru simplitate si pentru ca
 * template-urile HTML5UP au structura fixa.
 */
class TemplateRenderer
{
    /** @var string */
    private $templatesDir;
    /** @var string */
    private $sitesDir;

    public function __construct(?string $templatesDir = null, ?string $sitesDir = null)
    {
        // Site-urile generate stau in public/ ca sa fie servite static de Apache.
        $this->templatesDir = $templatesDir ?? __DIR__ . '/../templates';
        $this->sitesDir     = $sitesDir ?? __DIR__ . '/../public/sites';
    }

    /**
     * Genereaza site-ul din template + config si il salveaza.
     * @return string calea folderului generat
     */
    public function generate(array $config, string $slug): string
    {
        $template = basename($config['template'] ?? '');
        $templateDir = $this->templatesDir . '/' . $template;

        if ($template === '' || !is_file($templateDir . '/index.html')) {
            throw new RuntimeException('Template inexistent: ' . $template);
        }

        $outDir = $this->sitesDir . '/' . basename($slug);

        // Curata o publicare anterioara cu acelasi slug, apoi copiaza tema completa.
        if (is_dir($outDir)) {
            $this->removeTree($outDir);
        }
        $this->copyTree($templateDir, $outDir);

        // Sterge fisierele care nu au sens pe site-ul publicat.
        foreach (['LICENSE.txt', 'README.txt'] as $junk) {
            if (is_file($outDir . '/' . $junk)) {
                unlink($outDir . '/' . $junk);
            }
        }

        // Randeaza index.html in locul copiat.
        $indexFile = $outDir . '/index.html';
        $html = file_get_contents($indexFile);

        // 1. Sectiuni conditionale {{#cheie}}...{{/cheie}} (afiseaza daca e completat)
        //    si {{^cheie}}...{{/cheie}} (afiseaza daca e GOL). Util pentru logo optional.
        $html = $this->renderSections($html, $config);

        // 2. Inlocuieste placeholder-ele simple {{cheie}}.
        $replacements = $this->buildReplacements($config);
        $html = str_replace(
            array_keys($replacements),
            array_values($replacements),
            $html
        );

        // 3. Curata placeholder-ele necompletate ramase.
        $html = preg_replace('/\{\{\s*[\w.]+\s*\}\}/', '', $html);

        if (file_put_contents($indexFile, $html) === false) {
            throw new RuntimeException('Scriere site esuata: ' . $indexFile);
        }

        return $outDir;
    }

    /**
     * Aplaneaza branding + fields intr-o singura mapare cheie => valoare.
     */
    private function flatValues(array $config): array
    {
        $values = [];
        foreach (['branding', 'fields'] as $group) {
            foreach (($config[$group] ?? []) as $key => $value) {
                if (is_scalar($value)) {
                    $values[$key] = (string) $value;
                }
            }
        }
        return $values;
    }

    /**
     * Randeaza sectiunile conditionale:
     *   {{#cheie}}...{{/cheie}}  -> pastrat doar daca valoarea exista si nu e goala
     *   {{^cheie}}...{{/cheie}}  -> pastrat doar daca valoarea lipseste / e goala
     */
    private function renderSections(string $html, array $config): string
    {
        $values = $this->flatValues($config);

        // Sectiuni normale {{#cheie}}.
        $html = preg_replace_callback(
            '/\{\{#(\w+)\}\}(.*?)\{\{\/\1\}\}/s',
            function ($m) use ($values) {
                return !empty($values[$m[1]]) ? $m[2] : '';
            },
            $html
        );

        // Sectiuni inverse {{^cheie}}.
        $html = preg_replace_callback(
            '/\{\{\^(\w+)\}\}(.*?)\{\{\/\1\}\}/s',
            function ($m) use ($values) {
                return empty($values[$m[1]]) ? $m[2] : '';
            },
            $html
        );

        return $html;
    }

    /**
     * Construieste maparea {{cheie}} -> valoare (escapata) din branding + fields.
     */
    private function buildReplacements(array $config): array
    {
        $map = [];
        foreach ($this->flatValues($config) as $key => $value) {
            $map['{{' . $key . '}}'] = $this->escape($value);
        }
        return $map;
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Copiere recursiva a unui director. */
    private function copyTree(string $src, string $dst): void
    {
        mkdir($dst, 0775, true);
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($items as $item) {
            $target = $dst . '/' . $items->getSubPathName();
            if ($item->isDir()) {
                if (!is_dir($target)) {
                    mkdir($target, 0775, true);
                }
            } else {
                copy($item->getPathname(), $target);
            }
        }
    }

    /** Stergere recursiva a unui director. */
    private function removeTree(string $dir): void
    {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
