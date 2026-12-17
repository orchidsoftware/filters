<?php

declare(strict_types=1);

/** @var Config $config */
require __DIR__.'/../vendor/autoload.php';

require __DIR__.'/Models.php';
require __DIR__.'/FuzzHarness.php';

use Fuzz\FuzzHarness;
use PhpFuzzer\Config;
use Symfony\Component\HttpKernel\Exception\HttpException;

$harness = FuzzHarness::boot();

$config->setTarget(static fn (string $input) => $harness->run($input));

// A 400 abort from sanitize is the documented user-facing rejection;
// anything else (QueryException, TypeError, warnings, LogicException) is a bug.
$config->setAllowedExceptions([HttpException::class]);
$config->setMaxLen(2048);
$config->addDictionary(__DIR__.'/filters.dict');
