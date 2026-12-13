<?php

declare(strict_types=1);

namespace App\Utils;

use flight\Session;

/**
 * Commande en cours de préparation par le client, gardée en session.
 *
 * Le client ajoute ses créations depuis le catalogue ou depuis la fiche d'un
 * produit, puis ouvre « Voir ma commande » pour vérifier, corriger les
 * quantités et envoyer. Rien n'est écrit en base tant qu'il n'a pas envoyé :
 * le panier ne réserve pas de stock.
 *
 * Contenu : identifiant de produit => quantité, sans aucun prix. Les prix
 * sont relus en base à chaque affichage, pour qu'un tarif modifié entre deux
 * visites ne puisse pas être figé dans la session du client.
 */
class Cart
{
    public const SESSION_KEY = 'cart';

    /** Quantité maximale acceptée pour une ligne, garde-fou de saisie. */
    public const MAX_QUANTITY = 999;

    /** @var Session|null */
    private $session;

    public function __construct(?Session $session = null)
    {
        $this->session = $session;
    }

    /**
     * Lignes du panier : identifiant de produit => quantité.
     *
     * @return array<int,int>
     */
    public function items(): array
    {
        if ($this->session === null) {
            return [];
        }

        $stored = $this->session->get(self::SESSION_KEY);

        if (!is_array($stored)) {
            return [];
        }

        $items = [];

        foreach ($stored as $productId => $quantity) {
            $productId = (int) $productId;
            $quantity = is_numeric($quantity) ? (int) $quantity : 0;

            if ($productId > 0 && $quantity > 0) {
                $items[$productId] = min($quantity, self::MAX_QUANTITY);
            }
        }

        return $items;
    }

    /** Ajoute une quantité à une ligne, ou crée la ligne. */
    public function add(int $productId, int $quantity): void
    {
        $items = $this->items();
        $current = $items[$productId] ?? 0;

        $this->set($productId, $current + $quantity);
    }

    /** Fixe la quantité d'une ligne ; 0 ou moins retire la ligne. */
    public function set(int $productId, int $quantity): void
    {
        if ($productId <= 0) {
            return;
        }

        $items = $this->items();

        if ($quantity <= 0) {
            unset($items[$productId]);
        } else {
            $items[$productId] = min($quantity, self::MAX_QUANTITY);
        }

        $this->store($items);
    }

    public function remove(int $productId): void
    {
        $this->set($productId, 0);
    }

    public function quantity(int $productId): int
    {
        return $this->items()[$productId] ?? 0;
    }

    /** Nombre total d'articles, pour la pastille du menu. */
    public function count(): int
    {
        return array_sum($this->items());
    }

    public function isEmpty(): bool
    {
        return $this->items() === [];
    }

    public function clear(): void
    {
        $this->store([]);
    }

    /**
     * @param array<int,int> $items
     */
    private function store(array $items): void
    {
        if ($this->session === null) {
            return;
        }

        ksort($items);

        $this->session->set(self::SESSION_KEY, $items);
    }
}
