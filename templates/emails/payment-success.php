<?php declare(strict_types=1); ?>
Payment successful
==================

Merchant: <?= $merchant->name ?>

Reference: <?= $payment->merchantRef ?>

Date (UTC): <?= $payment->createdAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') ?>

Amount: <?= number_format($payment->amount / 100, 2, '.', '') ?> <?= $payment->currency ?>

Payment ID: <?= $payment->uuid ?>

Provider transaction: <?= $payment->providerReference ?>

<?php if ($payment->description !== null): ?>
Description: <?= $payment->description ?>
<?php endif; ?>
