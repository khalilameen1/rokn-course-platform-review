<?php

declare(strict_types=1);

// Clone structure only. This experiment requires an empty database on local MySQL.
$source = $argv[1] ?? '';
$target = $argv[2] ?? '';
$port = filter_var($argv[3] ?? 0, FILTER_VALIDATE_INT);
if (! preg_match('/^\w+$/D', $source) || ! preg_match('/^lunar_order_trial_\d+$/D', $target) || ! $port || $source === $target) {
    throw new InvalidArgumentException('Expected source schema, new lunar_order_trial_NUMBER schema and local MySQL port.');
}
$db = new PDO("mysql:host=127.0.0.1;port=$port;dbname=$source;charset=utf8mb4", getenv('MYSQL_USER') ?: 'root', getenv('MYSQL_PWD'));
$tables = $db->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
$definition = fn (string $table) => $db->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1];
$columns = fn (string $table) => $db->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
$schema = array_combine($tables, array_map($definition, $tables));
$orderColumns = $columns('orders');
$nativeColumns = $columns('lunar_orders');
$aliases = ['approved_at' => 'placed_at', 'order_ref' => 'reference'];
$money = ['amount' => 'sub_total', 'final_amount' => 'total', 'discount_amount' => 'discount_total'];
$rewrite = fn (string $sql) => str_replace('REFERENCES `orders`', 'REFERENCES `lunar_orders`', $sql);
$extra = [];
foreach (explode("\n", $schema['orders']) as $line) {
    $line = rtrim(trim($line), ',');
    if (preg_match('/^`(\w+)` /', $line, $m)) {
        $name = $m[1];
        if (in_array($name, $nativeColumns, true) || isset($aliases[$name])) {
            continue;
        }
        if (isset($money[$name])) {
            $line = "$name DECIMAL(20,2) GENERATED ALWAYS AS ({$money[$name]} / 100) STORED";
        }
    } elseif (! preg_match('/^(?:UNIQUE KEY|KEY|CONSTRAINT) /', $line)) {
        continue;
    } elseif (str_contains($line, 'orders_user_id_foreign') || str_contains($line, 'orders_order_ref_unique')) {
        continue;
    }
    foreach ($aliases as $old => $native) {
        $line = str_replace("`$old`", "`$native`", $line);
    }
    $extra[] = $rewrite($line);
}
$schema['lunar_orders'] = preg_replace('/\n\) ENGINE=/', ",\n".implode(",\n", $extra)."\n) ENGINE=", $schema['lunar_orders'], 1);
unset($schema['orders']);
$db->exec("CREATE DATABASE `$target` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->exec("USE `$target`");
$db->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($schema as $ddl) {
    $db->exec($rewrite($ddl));
}
$db->exec('SET FOREIGN_KEY_CHECKS=1');
$projection = array_map(fn ($name) => isset($aliases[$name]) ? "{$aliases[$name]} AS `$name`" : "`$name`", $orderColumns);
$db->exec('CREATE ALGORITHM=MERGE VIEW orders AS SELECT '.implode(', ', $projection).' FROM lunar_orders');
foreach ($db->query('SELECT TRIGGER_NAME, ACTION_TIMING, EVENT_MANIPULATION, ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='.$db->quote($source)." AND EVENT_OBJECT_TABLE='orders'")->fetchAll(PDO::FETCH_NUM) as [$trigger, $when, $event, $body]) {
    $db->exec("CREATE TRIGGER `$trigger` $when $event ON lunar_orders FOR EACH ROW $body");
}
