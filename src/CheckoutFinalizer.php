<?php

declare(strict_types=1);

/**
 * Finalize a checkout from a payment event already authenticated by the caller.
 * No HTTP or provider SDK dependency: signature verification and parsing belong
 * at the adapter boundary. Only verified, settled payments may reach this function.
 */
function finalizeCheckout(
    PDO $db,
    string $checkoutId,
    string $sessionId,
    string $paymentId,
    int $amountCents,
    string $currency,
): int {
    if ($checkoutId === '' || $sessionId === '' || $paymentId === '' ||
        $amountCents <= 0 || !preg_match('/^[A-Z]{3}$/D', $currency)) {
        throw new InvalidArgumentException('Invalid payment event.');
    }

    $db->beginTransaction();

    try {
        // Serialize competing events for the same checkout, not the entire table.
        $query = $db->prepare('SELECT * FROM checkouts WHERE id = ? FOR UPDATE');
        $query->execute([$checkoutId]);
        $checkout = $query->fetch(PDO::FETCH_ASSOC);

        if (!$checkout ||
            $checkout['provider_session_id'] !== $sessionId ||
            (int) $checkout['amount_cents'] !== $amountCents ||
            $checkout['currency'] !== $currency) {
            throw new DomainException('Payment does not match the expected checkout.');
        }

        $query = $db->prepare(
            'SELECT id, provider_payment_id FROM orders WHERE checkout_id = ? FOR UPDATE'
        );
        $query->execute([$checkoutId]);
        $order = $query->fetch(PDO::FETCH_ASSOC);

        if ($order) {
            if ($order['provider_payment_id'] !== $paymentId) {
                throw new DomainException('Checkout already has a different payment.');
            }

            $orderId = (int) $order['id'];
        } else {
            // Store the checkout snapshot, not a price supplied by the event.
            // Unique constraints are a second line of defense against duplicates.
            $query = $db->prepare(
                'INSERT INTO orders (checkout_id, provider_payment_id, amount_cents, currency)
                 VALUES (?, ?, ?, ?)'
            );
            $query->execute([
                $checkoutId,
                $paymentId,
                $checkout['amount_cents'],
                $checkout['currency'],
            ]);
            $orderId = (int) $db->lastInsertId();
        }

        $db->commit();

        return $orderId;
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}
