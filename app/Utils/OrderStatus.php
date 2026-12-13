<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Statuts de commande et transitions autorisées.
 *
 * Source de vérité côté serveur : le contrôleur refuse toute transition
 * absente de TRANSITIONS, même si le formulaire propose autre chose.
 * Les valeurs doivent rester alignées sur la contrainte CHECK de orders.status.
 */
class OrderStatus
{
    public const EN_ATTENTE_PAIEMENT = 'EN_ATTENTE_PAIEMENT';
    public const EN_ATTENTE_CONFIRMATION = 'EN_ATTENTE_CONFIRMATION';
    public const CONFIRMEE = 'CONFIRMEE';
    public const EN_PREPARATION = 'EN_PREPARATION';
    public const PRETE = 'PRETE';
    public const TERMINEE = 'TERMINEE';
    public const ANNULEE = 'ANNULEE';

    /**
     * Transitions autorisées : statut courant => statuts cibles.
     * TERMINEE et ANNULEE sont terminaux (aucune sortie).
     *
     * @var array<string,array<int,string>>
     */
    private const TRANSITIONS = [
        self::EN_ATTENTE_PAIEMENT => [self::EN_ATTENTE_CONFIRMATION, self::ANNULEE],
        self::EN_ATTENTE_CONFIRMATION => [self::CONFIRMEE, self::ANNULEE],
        self::CONFIRMEE => [self::EN_PREPARATION, self::ANNULEE],
        self::EN_PREPARATION => [self::PRETE, self::ANNULEE],
        self::PRETE => [self::TERMINEE, self::ANNULEE],
        self::TERMINEE => [],
        self::ANNULEE => [],
    ];

    /**
     * @return array<string,string>
     */
    public static function labels(): array
    {
        return [
            self::EN_ATTENTE_PAIEMENT => 'En attente de paiement',
            self::EN_ATTENTE_CONFIRMATION => 'En attente de confirmation',
            self::CONFIRMEE => 'Confirmée',
            self::EN_PREPARATION => 'En préparation',
            self::PRETE => 'Prête',
            self::TERMINEE => 'Terminée',
            self::ANNULEE => 'Annulée',
        ];
    }

    public static function label(?string $status): string
    {
        if ($status === null || $status === '') {
            return '';
        }

        return self::labels()[$status] ?? $status;
    }

    public static function exists(string $status): bool
    {
        return isset(self::TRANSITIONS[$status]);
    }

    /**
     * Statuts atteignables depuis $status (vide si statut terminal ou inconnu).
     *
     * @return array<int,string>
     */
    public static function allowedTransitions(string $status): array
    {
        return self::TRANSITIONS[$status] ?? [];
    }

    /**
     * Statuts atteignables avec leur libellé, pour les formulaires.
     *
     * @return array<string,string>
     */
    public static function allowedTransitionsWithLabels(string $status): array
    {
        $options = [];

        foreach (self::allowedTransitions($status) as $target) {
            $options[$target] = self::label($target);
        }

        return $options;
    }

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::allowedTransitions($from), true);
    }

    public static function isFinal(string $status): bool
    {
        return self::exists($status) && self::allowedTransitions($status) === [];
    }
}
