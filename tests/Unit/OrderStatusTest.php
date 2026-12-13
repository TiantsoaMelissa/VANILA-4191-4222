<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\OrderStatus;
use PHPUnit\Framework\TestCase;

class OrderStatusTest extends TestCase
{
    public function testForwardTransitionsFollowTheWorkflow(): void
    {
        $this->assertTrue(OrderStatus::canTransition(
            OrderStatus::EN_ATTENTE_PAIEMENT,
            OrderStatus::EN_ATTENTE_CONFIRMATION
        ));
        $this->assertTrue(OrderStatus::canTransition(
            OrderStatus::EN_ATTENTE_CONFIRMATION,
            OrderStatus::CONFIRMEE
        ));
        $this->assertTrue(OrderStatus::canTransition(
            OrderStatus::PRETE,
            OrderStatus::TERMINEE
        ));
    }

    public function testSkippingAStepIsRefused(): void
    {
        $this->assertFalse(OrderStatus::canTransition(
            OrderStatus::EN_ATTENTE_PAIEMENT,
            OrderStatus::TERMINEE
        ));
        $this->assertFalse(OrderStatus::canTransition(
            OrderStatus::CONFIRMEE,
            OrderStatus::PRETE
        ));
    }

    public function testGoingBackwardsIsRefused(): void
    {
        $this->assertFalse(OrderStatus::canTransition(
            OrderStatus::PRETE,
            OrderStatus::EN_PREPARATION
        ));
    }

    public function testCancellationIsAllowedFromEveryOpenStatus(): void
    {
        foreach (
            [
                OrderStatus::EN_ATTENTE_PAIEMENT,
                OrderStatus::EN_ATTENTE_CONFIRMATION,
                OrderStatus::CONFIRMEE,
                OrderStatus::EN_PREPARATION,
                OrderStatus::PRETE,
            ] as $status
        ) {
            $this->assertTrue(
                OrderStatus::canTransition($status, OrderStatus::ANNULEE),
                $status . ' doit pouvoir être annulée'
            );
        }
    }

    public function testFinalStatusesHaveNoTransition(): void
    {
        $this->assertTrue(OrderStatus::isFinal(OrderStatus::TERMINEE));
        $this->assertTrue(OrderStatus::isFinal(OrderStatus::ANNULEE));
        $this->assertSame([], OrderStatus::allowedTransitions(OrderStatus::ANNULEE));
        $this->assertFalse(OrderStatus::canTransition(
            OrderStatus::ANNULEE,
            OrderStatus::CONFIRMEE
        ));
        $this->assertFalse(OrderStatus::canTransition(
            OrderStatus::TERMINEE,
            OrderStatus::ANNULEE
        ));
    }

    public function testUnknownStatusHasNoTransitionAndKeepsItsRawLabel(): void
    {
        $this->assertFalse(OrderStatus::exists('INEXISTANT'));
        $this->assertSame([], OrderStatus::allowedTransitions('INEXISTANT'));
        $this->assertFalse(OrderStatus::isFinal('INEXISTANT'));
        $this->assertSame('INEXISTANT', OrderStatus::label('INEXISTANT'));
    }

    public function testAllowedTransitionsWithLabelsIsReadyForAForm(): void
    {
        $this->assertSame(
            [
                OrderStatus::EN_PREPARATION => 'En préparation',
                OrderStatus::ANNULEE => 'Annulée',
            ],
            OrderStatus::allowedTransitionsWithLabels(OrderStatus::CONFIRMEE)
        );
    }
}
