<?php

declare(strict_types=1);

namespace App\Utils;

use flight\database\SimplePdo;
use InvalidArgumentException;
use RuntimeException;

/**
 * Écriture des commandes : création, changement de statut, informations de
 * réception.
 *
 * Deux espaces écrivent les mêmes commandes — le personnel depuis /admin et
 * le client depuis /user — donc les règles vivent ici et pas dans un
 * contrôleur : validation, réservation du stock dans la même transaction,
 * transitions de statut contrôlées contre OrderStatus, et une ligne
 * d'historique pour chaque étape.
 *
 * Les erreurs de saisie lèvent InvalidArgumentException (le contrôleur en
 * fait un 400) ; une panne lève RuntimeException (500). La transaction est
 * toujours annulée avant de lever.
 */
class OrderWriter
{
    /** @var array<int,string> */
    public const RECEPTION_TYPES = ['LIVRAISON', 'RETRAIT'];

    /** Statuts pendant lesquels le client peut encore modifier sa réception. */
    private const OPEN_STATUSES = [
        OrderStatus::EN_ATTENTE_PAIEMENT,
        OrderStatus::EN_ATTENTE_CONFIRMATION,
    ];

    /** @var SimplePdo */
    private $db;

    public function __construct(SimplePdo $db)
    {
        $this->db = $db;
    }

    /**
     * Crée une commande et réserve le stock.
     *
     * @param array<string,mixed> $input customer_id, reception_type,
     *        reception_date, delivery_address, delivery_phone,
     *        delivery_instructions, quantities (id produit => quantité)
     * @param array{type:string,id:int|null,label:string|null} $actor
     * @return int Identifiant de la commande créée
     */
    public function create(array $input, array $actor): int
    {
        $customerId = (int) ($input['customer_id'] ?? 0);
        $reception = $this->readReception($input);

        /** @var array<mixed,mixed> $quantities */
        $quantities = is_array($input['quantities'] ?? null) ? $input['quantities'] : [];

        if ($customerId <= 0) {
            throw new InvalidArgumentException('Veuillez sélectionner un client.');
        }

        if ($quantities === []) {
            throw new InvalidArgumentException('Veuillez sélectionner au moins un produit.');
        }

        try {
            $this->db->beginTransaction();

            $customer = $this->db->fetchRow(
                'SELECT id FROM customers WHERE id = ? AND deleted_at IS NULL',
                [$customerId]
            );

            if ($customer === null) {
                throw new InvalidArgumentException('Client introuvable.');
            }

            $lines = [];
            $total = 0;

            foreach ($quantities as $productId => $quantity) {
                $productId = (int) $productId;

                if ($productId <= 0 || !is_numeric($quantity)) {
                    throw new InvalidArgumentException('Produit ou quantité invalide.');
                }

                $quantity = (int) $quantity;

                if ($quantity < 0) {
                    throw new InvalidArgumentException('Une quantité ne peut pas être négative.');
                }

                if ($quantity === 0) {
                    continue;
                }

                $row = $this->db->fetchRow(
                    'SELECT id, name, price, quantity
                     FROM products
                     WHERE id = ? AND deleted_at IS NULL AND available = 1',
                    [$productId]
                );

                if ($row === null) {
                    throw new InvalidArgumentException('Un produit sélectionné est indisponible.');
                }

                $product = $this->rowData($row);
                $stock = (int) ($product['quantity'] ?? 0);
                $price = (int) ($product['price'] ?? 0);

                if ($quantity > $stock) {
                    throw new InvalidArgumentException(
                        'Stock insuffisant pour le produit : ' . ($product['name'] ?? '')
                    );
                }

                $lines[] = [
                    'id' => $productId,
                    'quantity' => $quantity,
                    'price' => $price,
                ];

                $total += $price * $quantity;
            }

            if ($lines === []) {
                throw new InvalidArgumentException('Veuillez sélectionner au moins un produit.');
            }

            $this->db->runQuery(
                'INSERT INTO orders
                 (customer_id, total_price, reception_type, reception_date,
                  delivery_address, delivery_phone, delivery_instructions)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                [
                    $customerId,
                    $total,
                    $reception['type'],
                    $reception['date'],
                    $reception['address'],
                    $reception['phone'],
                    $reception['instructions'],
                ]
            );

            $orderId = (int) $this->db->lastInsertId();

            // Première ligne d'historique : la commande naît sans statut précédent.
            $this->writeHistory(
                $orderId,
                null,
                OrderStatus::EN_ATTENTE_PAIEMENT,
                $actor,
                'Création de la commande'
            );

            foreach ($lines as $line) {
                $this->db->runQuery(
                    'INSERT INTO order_lines (order_id, product_id, quantity, unit_price)
                     VALUES (?, ?, ?, ?)',
                    [$orderId, $line['id'], $line['quantity'], $line['price']]
                );

                $this->reserveStock($line['id'], $line['quantity']);
            }

            $this->db->commit();

            return $orderId;
        } catch (\Throwable $e) {
            $this->rollBack();

            throw $e;
        }
    }

    /**
     * Change le statut d'une commande.
     *
     * @param array{type:string,id:int|null,label:string|null} $actor
     * @param int|null $customerId Restreint l'opération aux commandes de ce
     *        client (un client n'agit que sur les siennes) ; null = personnel
     * @return string Ancien statut, pour le journal
     */
    public function changeStatus(
        int $orderId,
        string $newStatus,
        ?string $comment,
        array $actor,
        ?int $customerId = null
    ): string {
        try {
            $this->db->beginTransaction();

            $order = $this->findOrder($orderId, $customerId);
            $oldStatus = strtoupper((string) ($order['status'] ?? ''));

            if ($oldStatus === $newStatus) {
                throw new InvalidArgumentException(
                    'Cette commande est déjà « ' . OrderStatus::label($newStatus) . ' ».'
                );
            }

            if (!OrderStatus::canTransition($oldStatus, $newStatus)) {
                throw new InvalidArgumentException(
                    'Transition refusée : « ' . OrderStatus::label($oldStatus)
                    . ' » ne peut pas devenir « ' . OrderStatus::label($newStatus) . ' ».'
                );
            }

            // L'annulation remet les quantités réservées en stock.
            if ($newStatus === OrderStatus::ANNULEE) {
                $lines = $this->db->fetchAll(
                    'SELECT product_id, quantity FROM order_lines WHERE order_id = ?',
                    [$orderId]
                );

                foreach ($lines as $line) {
                    $lineData = $this->rowData($line);

                    $this->db->runQuery(
                        'UPDATE products SET quantity = quantity + ? WHERE id = ?',
                        [(int) $lineData['quantity'], (int) $lineData['product_id']]
                    );
                }
            }

            $this->db->runQuery(
                'UPDATE orders SET status = ? WHERE id = ?',
                [$newStatus, $orderId]
            );

            $this->writeHistory($orderId, $oldStatus, $newStatus, $actor, $comment);

            $this->db->commit();

            return $oldStatus;
        } catch (\Throwable $e) {
            $this->rollBack();

            throw $e;
        }
    }

    /**
     * Modifie les informations de réception d'une commande encore ouverte.
     *
     * Le client peut corriger son mode de réception, sa date et son adresse
     * tant que la commande n'est pas confirmée ; après, c'est à l'équipe.
     * Le changement laisse une trace dans l'historique de la commande.
     *
     * @param array<string,mixed> $input
     * @param array{type:string,id:int|null,label:string|null} $actor
     */
    public function updateReception(int $orderId, array $input, array $actor, ?int $customerId = null): void
    {
        $reception = $this->readReception($input);

        try {
            $this->db->beginTransaction();

            $order = $this->findOrder($orderId, $customerId);
            $status = strtoupper((string) ($order['status'] ?? ''));

            if (!in_array($status, self::OPEN_STATUSES, true)) {
                throw new InvalidArgumentException(
                    'Cette commande est « ' . OrderStatus::label($status)
                    . ' » : ses informations de réception ne sont plus modifiables.'
                );
            }

            $this->db->runQuery(
                'UPDATE orders
                 SET reception_type = ?, reception_date = ?, delivery_address = ?,
                     delivery_phone = ?, delivery_instructions = ?
                 WHERE id = ?',
                [
                    $reception['type'],
                    $reception['date'],
                    $reception['address'],
                    $reception['phone'],
                    $reception['instructions'],
                    $orderId,
                ]
            );

            $this->writeHistory(
                $orderId,
                $status,
                $status,
                $actor,
                'Informations de réception modifiées : '
                . ($reception['type'] === 'LIVRAISON' ? 'livraison' : 'retrait')
                . ' le ' . $reception['date']
            );

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->rollBack();

            throw $e;
        }
    }

    /**
     * Lit et valide les informations de réception.
     *
     * @param array<string,mixed> $input
     * @return array{type:string,date:string,address:?string,phone:?string,instructions:?string}
     */
    private function readReception(array $input): array
    {
        $type = (string) ($input['reception_type'] ?? '');
        $date = trim((string) ($input['reception_date'] ?? ''));
        $address = trim((string) ($input['delivery_address'] ?? ''));
        $phone = trim((string) ($input['delivery_phone'] ?? ''));
        $instructions = trim((string) ($input['delivery_instructions'] ?? ''));

        if (!in_array($type, self::RECEPTION_TYPES, true)) {
            throw new InvalidArgumentException('Mode de réception invalide.');
        }

        $timestamp = $date === '' ? false : strtotime($date);

        if ($timestamp === false) {
            throw new InvalidArgumentException('Veuillez choisir une date de réception valide.');
        }

        if ($type === 'LIVRAISON' && ($address === '' || $phone === '')) {
            throw new InvalidArgumentException('L’adresse et le téléphone de livraison sont obligatoires.');
        }

        $delivery = $type === 'LIVRAISON';

        return [
            'type' => $type,
            'date' => date('Y-m-d H:i:s', $timestamp),
            'address' => $delivery ? $address : null,
            'phone' => $delivery ? $phone : null,
            'instructions' => $delivery ? $instructions : null,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function findOrder(int $orderId, ?int $customerId): array
    {
        $sql = 'SELECT id, status, customer_id FROM orders WHERE id = ?';
        $params = [$orderId];

        if ($customerId !== null) {
            $sql .= ' AND customer_id = ?';
            $params[] = $customerId;
        }

        $order = $this->db->fetchRow($sql, $params);

        if ($order === null) {
            throw new InvalidArgumentException('Commande introuvable.');
        }

        return $this->rowData($order);
    }

    private function reserveStock(int $productId, int $quantity): void
    {
        $this->db->runQuery(
            'UPDATE products SET quantity = quantity - ? WHERE id = ? AND quantity >= ?',
            [$quantity, $productId, $quantity]
        );

        // Le stock a pu changer entre la lecture et l'écriture : si la
        // condition n'a touché aucune ligne, la réservation a échoué.
        $changes = $this->db->query('SELECT changes() AS changed');

        if ($changes === false || (int) $changes->fetchColumn() !== 1) {
            throw new RuntimeException('Impossible de réserver le stock.');
        }
    }

    /**
     * @param array{type:string,id:int|null,label:string|null} $actor
     */
    private function writeHistory(
        int $orderId,
        ?string $oldStatus,
        string $newStatus,
        array $actor,
        ?string $comment
    ): void {
        $this->db->runQuery(
            'INSERT INTO order_status_history
                (order_id, old_status, new_status, changed_by_type, changed_by_id,
                 changed_by_label, comment, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $orderId,
                $oldStatus,
                $newStatus,
                $actor['type'],
                $actor['id'],
                $actor['label'],
                $comment,
                date('Y-m-d H:i:s'),
            ]
        );
    }

    private function rollBack(): void
    {
        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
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
