<?php

namespace App\Support;

final class EmployeePdfColumns
{
    /**
     * Dozvoljene kolone PDF izvještaja, u redoslijedu tablice.
     * Ključevi relacija iz tablice imaju zasebne ravne ključeve za PDF.
     */
    private const DEFINITIONS = [
        'name' => ['key' => 'name', 'label' => 'Ime i prezime', 'weight' => 15, 'tdClass' => 'wrap employee-name'],
        'workplace' => ['key' => 'workplace', 'label' => 'Radno mjesto', 'weight' => 14, 'tdClass' => 'wrap'],
        'organization_unit' => ['key' => 'organization_unit', 'label' => 'Organizacijska jedinica', 'weight' => 12, 'tdClass' => 'wrap'],
        'medical_examination_valid_until' => ['key' => 'medical_examination_valid_until', 'label' => 'Liječnički (do)', 'weight' => 10, 'class' => 'center'],
        'article' => ['key' => 'article', 'label' => 'Članak 3. točke', 'weight' => 8, 'tdClass' => 'wrap'],
        'occupational_safety_valid_from' => ['key' => 'occupational_safety_valid_from', 'label' => 'Zaštita na radu', 'weight' => 10, 'class' => 'center'],
        'fire_protection_valid_from' => ['key' => 'fire_protection_valid_from', 'label' => 'Zaštita od požara (od)', 'weight' => 11, 'class' => 'center'],
        'fire_protection_statement_at' => ['key' => 'fire_protection_statement_at', 'label' => 'Izjava o zaštiti od požara (od)', 'weight' => 11, 'class' => 'center'],
        'evacuation_valid_from' => ['key' => 'evacuation_valid_from', 'label' => 'Voditelj evakuacije (od)', 'weight' => 11, 'class' => 'center'],
        'toxicology_valid_until' => ['key' => 'toxicology_valid_until', 'label' => 'Toksikologija (do)', 'weight' => 10, 'class' => 'center'],
        'first_aid_valid_from' => ['key' => 'first_aid_valid_from', 'label' => 'Prva pomoć (od)', 'weight' => 10, 'class' => 'center'],
        'handling_flammable_materials_valid_until' => ['key' => 'handling_flammable_materials_valid_until', 'label' => 'Zapaljive tekućine i plinovi (do)', 'weight' => 12, 'class' => 'center'],
        'employers_authorization_valid_until' => ['key' => 'employers_authorization_valid_until', 'label' => 'Ovlaštenik ZNR (do)', 'weight' => 11, 'class' => 'center'],
        'latestAlcoholTest.test_date' => ['key' => 'last_alcohol_test_date', 'label' => 'Zadnje alkotestiranje', 'weight' => 10, 'class' => 'center'],
        'latestAlcoholTest.result' => ['key' => 'last_alcohol_test_result', 'label' => 'Rezultat promila', 'weight' => 7, 'class' => 'center'],
        'certificates' => ['key' => 'certificates', 'label' => 'Ostale edukacije', 'weight' => 20, 'tdClass' => 'wrap'],
        'pdf' => ['key' => 'pdf', 'label' => 'Prilozi', 'weight' => 6, 'class' => 'center'],
    ];

    /**
     * Stari izbor za eventualne pozive predloška bez odabranih kolona.
     */
    public const LEGACY_KEYS = [
        'name',
        'workplace',
        'medical_examination_valid_until',
        'article',
        'occupational_safety_valid_from',
        'first_aid_valid_from',
        'toxicology_valid_until',
        'employers_authorization_valid_until',
        'certificates',
    ];

    /**
     * Filtrirana vidljivost iz Filament tablice.
     * Ime zaposlenika uvijek ostaje radi identifikacije redaka.
     */
    public static function selected(callable $isVisible): array
    {
        return array_values(array_filter(
            array_keys(self::DEFINITIONS),
            fn (string $key): bool => $key === 'name' || $isVisible($key)
        ));
    }

    /**
     * Dopusti samo poznate kolone, bez ponavljanja.
     */
    public static function normalize(array $keys): array
    {
        return self::selected(
            fn (string $key): bool => in_array($key, $keys, true)
        );
    }

    public static function paper(array $keys): string
    {
        $keys = self::normalize($keys);

        return count($keys) > 9 ? 'a3' : 'a4';
    }

    /**
     * Širine se prilagođavaju izabranim kolonama.
     * Preostala 3% pripadaju postojećoj koloni rednog broja.
     */
    public static function columns(array $keys): array
    {
        $definitions = array_intersect_key(
            self::DEFINITIONS,
            array_flip(self::normalize($keys))
        );

        $totalWeight = array_sum(array_column($definitions, 'weight'));
        $remainingWidth = 97.0;
        $lastKey = array_key_last($definitions);
        $columns = [];

        foreach ($definitions as $key => $definition) {
            $width = $key === $lastKey
                ? $remainingWidth
                : round(97 * $definition['weight'] / $totalWeight, 2);

            $remainingWidth -= $width;
            unset($definition['weight']);

            $definition['width'] = number_format($width, 2, '.', '') . '%';
            $columns[] = $definition;
        }

        return $columns;
    }
}
