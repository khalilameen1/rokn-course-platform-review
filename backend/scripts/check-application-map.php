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
$app = require $backend.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$registered = [];
foreach ($app->make(Router::class)->getRoutes() as $route) {
    foreach (array_diff($route->methods(), ['HEAD']) as $verb) {
        $registered[$verb.' /'.ltrim($route->uri(), '/')] = $route->getActionName();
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
preg_match_all('~^- \[\x60([A-Z]+ /[^\x60]*)\x60\]\(\.\./backend/app/([^)]+)\.php\) → \x60([^\x60]+)\x60$~m', str_replace("\r\n", "\n", $text), $calls, PREG_SET_ORDER);
foreach ($calls as [, $call, $file, $method]) {
    $class = 'App\\'.str_replace('/', '\\', $file);
    $action = $registered[$call] ?? null;
    if ($action !== $class.'@'.$method && ! ($method === '__invoke' && $action === $class)) {
        $errors[] = "$call points to ".($action ?? '(no route)')." rather than $class@$method";
    }
    if (! method_exists($class, $method)) {
        $errors[] = "Missing method $class@$method";
    }
    if (isset($seen[$call])) {
        $errors[] = "Duplicate route: $call";
    }
    $seen[$call] = true;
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

printf("Verified %d journeys, %d routes, %d linked files and %d model/table pairs.\n",
    count($anchors[1]), count($seen), count(array_unique($links[1])), count(array_unique(array_column($tables, 1))));
