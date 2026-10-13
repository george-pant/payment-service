#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Application\Report\SendPaymentReport;
use Psr\Log\LoggerInterface;

require __DIR__ . '/../vendor/autoload.php';

$options = getopt('', ['merchant:', 'from:', 'to:']) ?: [];
$dates = [];
$utc = new DateTimeZone('UTC');
foreach (['merchant', 'from', 'to'] as $option) {
    $value = $options[$option] ?? null;
    $valid = is_string($value) && $value !== '';
    if ($valid && in_array($option, ['from', 'to'], true)) {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $utc);
        $valid = $date !== false && $date->format('Y-m-d') === $value;
        $dates[$option] = $date;
    }
    if (!$valid) {
        fwrite(STDERR, "Usage: payments-report.php --merchant=UUID --from=YYYY-MM-DD --to=YYYY-MM-DD\n");
        exit(1);
    }
}

$container = require __DIR__ . '/../config/container-bootstrap.php';

try {
    $container->get(SendPaymentReport::class)->execute($options['merchant'], $dates['from'], $dates['to']);
    fwrite(STDOUT, "Payment report sent successfully.\n");
} catch (Throwable $exception) {
    $container->get(LoggerInterface::class)->error('Payment report failed', ['exception' => $exception]);
    fwrite(STDERR, "Report failed.\n");
    exit(1);
}
