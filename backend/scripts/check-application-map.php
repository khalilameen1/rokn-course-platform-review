<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Routing\Router;

$backend = dirname(__DIR__);
$docs = dirname($backend).'/docs';
$source = $argv[1] ?? $docs.'/APPLICATION-MAP.md';
$text = file_get_contents($source);

if ($text === false) {
    exit(1);
}

require $backend.'/vendor/autoload.php';
require __DIR__.'/ApplicationMapCalls.php';
$app = require $backend.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$registered = [];
foreach ($app->make(Router::class)->getRoutes() as $route) {
    foreach (array_diff($route->methods(), ['HEAD']) as $verb) {
        $registered[$verb.' /'.ltrim($route->uri(), '/')] = $route;
    }
}

$errors = [];
preg_match_all('~\]\((\.\./[^)]+)\)~', $text, $links);
foreach (array_unique($links[1]) as $link) {
    if (! is_file($docs.'/'.$link)) {
        $errors[] = "Missing file: $link";
    }
}

preg_match_all('~<a id="([^"]+)"></a>~', $text, $anchors);
preg_match_all('~\]\(#([^)]+)\)~', $text, $index);
if (array_diff($index[1], $anchors[1]) || array_diff($anchors[1], $index[1])
    || count($anchors[1]) !== count(array_unique($anchors[1]))) {
    $errors[] = 'The journey index and headings do not match.';
}

$seen = [];
$text = str_replace("\r\n", "\n", $text);
preg_match_all('~^- \[\x60([A-Z]+ /[^\x60]*)\x60\]\(\.\./backend/app/([^)]+)\.php\) → \x60([^\x60]+)\x60(?: · \x60([^\x60]+)\x60)?$~m', $text, $calls, PREG_SET_ORDER);
if (count($calls) !== preg_match_all('~^- \[\x60[A-Z]+ /~m', $text)) {
    $errors[] = 'A documented route row could not be read.';
}
foreach ($calls as $row) {
    [, $call, $file, $method] = $row;
    $class = 'App\\'.str_replace('/', '\\', $file);
    $route = $registered[$call] ?? null;
    $action = $route?->getActionName();
    if ($action !== $class.'@'.$method && ! ($method === '__invoke' && $action === $class)) {
        $errors[] = "$call points to ".($action ?? '(no route)')." rather than $class@$method";
    }
    if (! method_exists($class, $method)) {
        $errors[] = "Missing method $class@$method";
    }
    $gates = array_filter($route?->gatherMiddleware() ?? [], static fn ($gate) => is_string($gate)
        && (str_starts_with($gate, 'product.feature:') || in_array($gate, ['ai.consent', 'recovery.write'], true)));
    if (implode(' ', $gates) !== ($row[4] ?? '')) {
        $errors[] = "Middleware mismatch: $call expects ".implode(' ', $gates);
    }
    if (isset($seen[$call])) {
        $errors[] = "Duplicate route: $call";
    }
    $seen[$call] = [$class, $method];
}

$inspector = new ApplicationMapCalls;
$verifiedCalls = 0;
foreach (preg_split('~(?=<a id=")~', $text) as $journey) {
    if (! preg_match('~^\*\*استدعاءات مباشرة\*\*\n\n(.+?)(?:\n\n|\z)~ms', $journey, $section)) {
        continue;
    }
    foreach (explode("\n", $section[1]) as $edge) {
        if (! preg_match('~^- \[(\w+)::(\w+)\]\(\.\./backend/app/Services/(\w+)\.php\) ← (.+)$~u', $edge, $match)) {
            $errors[] = "Invalid direct call: $edge";

            continue;
        }
        [, $label, $target, $service, $source] = $match;
        $caller = null;
        if (preg_match('~^\x60([A-Z]+ /[^\x60]*)\x60$~', $source, $routeRef)
            && str_contains($journey, '- ['.$source.'](')) {
            $caller = $seen[$routeRef[1]] ?? null;
        } elseif (preg_match('~^\[(\w+)::(\w+)\]\(\.\./backend/app/((?:Filament|Services)/[^)]+)\.php\)$~', $source, $owner)
            && basename($owner[3]) === $owner[1]) {
            $caller = ['App\\'.str_replace('/', '\\', $owner[3]), $owner[2]];
        }
        $actual = $caller && method_exists(...$caller) ? $inspector->inMethod(...$caller) : [];
        if ($label !== $service || ! in_array($target, $actual['App\\Services\\'.$service] ?? [], true)) {
            $errors[] = "Unverified direct call: $source -> $service::$target";
        } else {
            $verifiedCalls++;
        }
    }
}
if ($verifiedCalls === 0 || preg_match_all('~^- \[[^\n]+ ← ~mu', $text) !== $verifiedCalls) {
    $errors[] = 'One or more direct calls could not be verified in a journey.';
}

foreach (array_diff_key($registered, $seen) as $call => $_) {
    if (str_contains($call, ' /api/')) {
        $errors[] = "Unmapped API route: $call";
    }
}

preg_match_all('~\]\(\.\./backend/app/Models/([^)]+)\.php\) → \x60([^\x60]+)\x60~', $text, $tables, PREG_SET_ORDER);
foreach ($tables as [, $model, $table]) {
    $class = 'App\\Models\\'.$model;
    if (! class_exists($class) || (new $class)->getTable() !== $table) {
        $errors[] = "Model/table mismatch: $model → $table";
    }
}

if ($errors) {
    fwrite(STDERR, implode(PHP_EOL, $errors).PHP_EOL);
    exit(1);
}

printf("Verified %d journeys, %d routes, %d direct calls, %d linked files and %d model/table pairs.\n",
    count($anchors[1]), count($seen), $verifiedCalls, count(array_unique($links[1])), count(array_unique(array_column($tables, 1))));
