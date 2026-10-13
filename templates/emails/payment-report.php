<?php declare(strict_types=1); ?>
Payment report
==============

Merchant: <?= $merchant->name . "\n" ?>
Merchant ID: <?= $merchant->uuid ?>

Period (UTC): <?= $from->format('Y-m-d') ?> to <?= $to->format('Y-m-d') ?>

Charges: <?= count($charges) ?>

<?php if ($charges === []): ?>
No charges recorded for this period.
<?php else: ?>
Date (UTC) | Merchant reference | Amount | Status | Payment ID
<?php foreach ($charges as $charge): ?>
<?= $charge->createdAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') ?> | <?= $charge->merchantRef ?> | <?= number_format($charge->amount / 100, 2, '.', '') ?> <?= $charge->currency ?> | <?= $charge->status->value ?> | <?= $charge->uuid . "\n" ?>
<?php endforeach; ?>
<?php endif; ?>
