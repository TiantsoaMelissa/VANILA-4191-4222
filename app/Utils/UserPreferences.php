<?php

declare(strict_types=1);

namespace App\Utils;

use flight\database\SimplePdo;

/**
 * Préférences d'affichage d'un membre du personnel.
 *
 * Enregistrées côté serveur (table user_preferences), donc conservées d'une
 * connexion à l'autre et d'un navigateur à l'autre — contrairement à un
 * stockage local. Seules les clés et valeurs déclarées dans CHOICES sont
 * acceptées : une valeur inconnue est ignorée et la valeur par défaut
 * s'applique.
 */
class UserPreferences
{
    public const PRODUCTS_PER_PAGE = 'products_per_page';
    public const PRODUCTS_SORT = 'products_sort';
    public const SHOW_DASHBOARD_ALERTS = 'show_dashboard_alerts';

    /**
     * Valeurs acceptées par préférence : valeur => libellé affiché.
     * La première de chaque liste est la valeur par défaut.
     *
     * @var array<string,array<array-key,string>>
     */
    private const CHOICES = [
        self::PRODUCTS_PER_PAGE => [
            '8' => '8 produits par page',
            '12' => '12 produits par page',
            '24' => '24 produits par page',
        ],
        self::PRODUCTS_SORT => [
            'newest' => 'Les plus récents',
            'oldest' => 'Les plus anciens',
            'name_asc' => 'Nom (A–Z)',
            'name_desc' => 'Nom (Z–A)',
            'price_asc' => 'Prix croissant',
            'price_desc' => 'Prix décroissant',
        ],
        self::SHOW_DASHBOARD_ALERTS => [
            'oui' => 'Afficher les alertes du tableau de bord',
            'non' => 'Masquer les alertes du tableau de bord',
        ],
    ];

    /** @var SimplePdo|null */
    private $db;

    public function __construct(?SimplePdo $db = null)
    {
        $this->db = $db;
    }

    /**
     * Choix proposés par le formulaire du profil.
     *
     * @return array<string,array<array-key,string>>
     */
    public static function choices(): array
    {
        return self::CHOICES;
    }

    /** Libellés des préférences, pour le formulaire. */
    public static function label(string $key): string
    {
        $labels = [
            self::PRODUCTS_PER_PAGE => 'Produits par page',
            self::PRODUCTS_SORT => 'Tri par défaut des produits',
            self::SHOW_DASHBOARD_ALERTS => 'Alertes du tableau de bord',
        ];

        return $labels[$key] ?? $key;
    }

    /**
     * Valeurs par défaut : la première option de chaque préférence.
     *
     * @return array<string,string>
     */
    public static function defaults(): array
    {
        $defaults = [];

        foreach (self::CHOICES as $key => $options) {
            $defaults[$key] = (string) array_key_first($options);
        }

        return $defaults;
    }

    public static function isKnownKey(string $key): bool
    {
        return isset(self::CHOICES[$key]);
    }

    public static function isAllowedValue(string $key, string $value): bool
    {
        return isset(self::CHOICES[$key][$value]);
    }

    /**
     * Préférences enregistrées de l'utilisateur, complétées par les défauts.
     *
     * @return array<string,string>
     */
    public function all(?int $userId): array
    {
        $preferences = self::defaults();

        if ($userId === null || $userId <= 0 || $this->db === null) {
            return $preferences;
        }

        $rows = $this->db->fetchAll(
            'SELECT preference_key, preference_value FROM user_preferences WHERE user_id = ?',
            [$userId]
        );

        foreach ($rows as $row) {
            $data = $this->rowData($row);
            $key = (string) ($data['preference_key'] ?? '');
            $value = (string) ($data['preference_value'] ?? '');

            if (self::isKnownKey($key) && self::isAllowedValue($key, $value)) {
                $preferences[$key] = $value;
            }
        }

        return $preferences;
    }

    /**
     * @return string Valeur de la préférence, défaut compris
     */
    public function get(?int $userId, string $key): string
    {
        $all = $this->all($userId);

        return $all[$key] ?? (self::defaults()[$key] ?? '');
    }

    public function productsPerPage(?int $userId): int
    {
        return (int) $this->get($userId, self::PRODUCTS_PER_PAGE);
    }

    public function productsSort(?int $userId): string
    {
        return $this->get($userId, self::PRODUCTS_SORT);
    }

    public function showDashboardAlerts(?int $userId): bool
    {
        return $this->get($userId, self::SHOW_DASHBOARD_ALERTS) === 'oui';
    }

    /**
     * Enregistre les préférences soumises et renvoie celles retenues.
     *
     * Les clés inconnues et les valeurs hors liste sont ignorées en silence :
     * le formulaire ne peut pas écrire n'importe quoi en base.
     *
     * @param array<string,mixed> $submitted
     * @return array<string,string>
     */
    public function save(?int $userId, array $submitted): array
    {
        if ($userId === null || $userId <= 0 || $this->db === null) {
            return self::defaults();
        }

        foreach (self::CHOICES as $key => $options) {
            if (!isset($submitted[$key])) {
                continue;
            }

            $value = (string) $submitted[$key];

            if (!self::isAllowedValue($key, $value)) {
                continue;
            }

            // Pas de doublon possible : l'index unique (user_id, clé) sert de
            // cible au UPDATE, puis l'INSERT ne s'exécute que s'il manque.
            $this->db->runQuery(
                'UPDATE user_preferences
                 SET preference_value = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE user_id = ? AND preference_key = ?',
                [$value, $userId, $key]
            );

            $existing = $this->db->fetchRow(
                'SELECT id FROM user_preferences WHERE user_id = ? AND preference_key = ?',
                [$userId, $key]
            );

            if ($existing === null) {
                $this->db->runQuery(
                    'INSERT INTO user_preferences (user_id, preference_key, preference_value)
                     VALUES (?, ?, ?)',
                    [$userId, $key, $value]
                );
            }
        }

        return $this->all($userId);
    }

    /**
     * @param mixed $row
     * @return array<string,mixed>
     */
    private function rowData($row): array
    {
        if (is_object($row) && method_exists($row, 'getData')) {
            /** @var array<string,mixed> $data */
            $data = $row->getData();

            return $data;
        }

        return is_array($row) ? $row : [];
    }
}
