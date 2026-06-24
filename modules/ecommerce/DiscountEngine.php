<?php

/**
 * DiscountEngine.php
 * Calculeaza discountul pentru o comanda dupa una din 3 filosofii configurabile,
 * pe care proprietarul magazinului o alege in wizard:
 *
 *   1. order_value  - valoric, pe comanda:   praguri pe totalul comenzii
 *   2. product_qty  - cantitativ, pe produs:  prag de cantitate per linie de produs
 *   3. loyalty      - fidelizare, pe cumparator: praguri pe nr. comenzilor anterioare
 *
 * Clasa este PURA: nu atinge baza de date. Pentru fidelizare primeste numarul
 * de comenzi anterioare din afara (calculat de endpoint din DB, dupa email).
 *
 * Structura configului (modules_config.ecommerce.discount):
 *   { "type": "order_value", "tiers": [ {"threshold": 200, "percent": 5}, {"threshold": 500, "percent": 10} ] }
 *   { "type": "product_qty", "tiers": [ {"threshold": 3, "percent": 10} ] }
 *   { "type": "loyalty",     "tiers": [ {"threshold": 3, "percent": 5}, {"threshold": 10, "percent": 10} ] }
 *
 * "threshold" inseamna:
 *   - order_value: suma minima a comenzii (RON)
 *   - product_qty: cantitatea minima dintr-un produs
 *   - loyalty:     numarul minim de comenzi anterioare
 */
class DiscountEngine
{
    /**
     * @param array $items   [ ['name'=>..,'price'=>float,'qty'=>int], ... ]
     * @param array $config  discount config (vezi mai sus)
     * @param int   $previousOrders  nr. comenzilor anterioare ale clientului (pt. loyalty)
     * @return array{subtotal:float, discount:float, total:float, percent:float, label:string}
     */
    public static function compute(array $items, array $config, int $previousOrders = 0): array
    {
        $subtotal = 0.0;
        foreach ($items as $it) {
            $subtotal += (float) $it['price'] * (int) $it['qty'];
        }
        $subtotal = round($subtotal, 2);

        $type  = $config['type'] ?? '';
        $tiers = self::sortTiers($config['tiers'] ?? []);

        $discount = 0.0;
        $percent  = 0.0;
        $label    = '';

        switch ($type) {
            case 'order_value':
                // Pragul cel mai mare atins de totalul comenzii.
                $tier = self::highestTier($tiers, $subtotal);
                if ($tier) {
                    $percent  = (float) $tier['percent'];
                    $discount = $subtotal * $percent / 100;
                    $label    = 'Discount comanda peste ' . self::money($tier['threshold']) . ': ' . self::pct($percent);
                }
                break;

            case 'product_qty':
                // Discount aplicat pe fiecare linie care atinge pragul de cantitate.
                foreach ($items as $it) {
                    $qty  = (int) $it['qty'];
                    $line = (float) $it['price'] * $qty;
                    $tier = self::highestTier($tiers, $qty);
                    if ($tier) {
                        $discount += $line * (float) $tier['percent'] / 100;
                    }
                }
                if ($discount > 0) {
                    $percent = $subtotal > 0 ? round($discount / $subtotal * 100, 2) : 0.0;
                    $label   = 'Discount de cantitate aplicat pe produsele eligibile';
                }
                break;

            case 'loyalty':
                // Pragul cel mai mare atins de nr. comenzilor anterioare.
                $tier = self::highestTier($tiers, $previousOrders);
                if ($tier) {
                    $percent  = (float) $tier['percent'];
                    $discount = $subtotal * $percent / 100;
                    $label    = 'Discount fidelitate (' . $previousOrders . ' comenzi anterioare): ' . self::pct($percent);
                }
                break;
        }

        $discount = round(min($discount, $subtotal), 2);
        $total    = round($subtotal - $discount, 2);

        return [
            'subtotal' => $subtotal,
            'discount' => $discount,
            'total'    => $total,
            'percent'  => $percent,
            'label'    => $label,
        ];
    }

    /** Sorteaza pragurile crescator dupa threshold. */
    private static function sortTiers(array $tiers): array
    {
        $tiers = array_values(array_filter($tiers, function ($t) {
            return isset($t['threshold'], $t['percent']);
        }));
        usort($tiers, function ($a, $b) {
            return $a['threshold'] <=> $b['threshold'];
        });
        return $tiers;
    }

    /** Returneaza pragul cel mai mare pe care valoarea il atinge, sau null. */
    private static function highestTier(array $sortedTiers, float $value): ?array
    {
        $match = null;
        foreach ($sortedTiers as $t) {
            if ($value >= (float) $t['threshold']) {
                $match = $t;
            }
        }
        return $match;
    }

    private static function money($v): string
    {
        return number_format((float) $v, 0, ',', '.') . ' RON';
    }

    private static function pct($v): string
    {
        return rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.') . '%';
    }
}
