<?php

declare(strict_types=1);

$contracts = [];
foreach (glob(resource_path('learner-contracts/*.json')) ?: [] as $path) {
    $contracts[basename($path, '.json')] = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}

return $contracts;
