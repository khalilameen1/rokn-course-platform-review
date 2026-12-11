<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\ProductSchemaReadiness;
use Illuminate\Support\Facades\DB;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

final class TailMigrationResumabilityTest extends TestCase
{
    public function test_forward_tail_ddl_can_resume_after_an_interrupted_deployment(): void
    {
        $backend = dirname(__DIR__, 2);
        $manifest = json_decode(
            (string) file_get_contents($backend.'/database/migration-baseline-manifest.json'),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $tailStartsAt = (string) $manifest['tailStartsAt'];
        $violations = [];

        foreach ($this->migrationFiles($backend) as $file) {
            $name = pathinfo($file, PATHINFO_FILENAME);
            $timestamp = substr($name, 0, 17);
            if (strcmp($timestamp, $tailStartsAt) < 0) {
                continue;
            }

            $code = $this->withoutComments((string) file_get_contents($file));
            $up = $this->upBody($code);
            preg_match_all(
                '/Schema::create\(\s*[\'\"]([^\'\"]+)[\'\"]/',
                $up,
                $created
            );
            foreach ($created[1] as $table) {
                $guard = '/Schema::hasTable\(\s*[\'\"]'.preg_quote($table, '/').'[\'\"]\s*\)/';
                if (preg_match($guard, $up) !== 1) {
                    $violations[] = basename($file)." creates {$table} without a resume guard";
                }
            }

            if ($this->missingDdlTransactionContract($code, $up)) {
                $violations[] = basename($file).' contains multi-step DDL without an explicit non-transactional contract';
            }

            if (preg_match('/->insert\s*\(/', $up) === 1) {
                $violations[] = basename($file).' contains a non-idempotent seed insert';
            }
        }

        self::assertSame([], $violations, implode(PHP_EOL, $violations));
    }

    public function test_multi_step_ddl_requires_both_sqlite_and_one_enclosing_transaction(): void
    {
        $migrationWith = static fn (string $body): string => '<?php
            use Illuminate\Support\Facades\DB;
            return new class {
                public function up(): void { '.$body.' }
            };
        ';
        $driverGuard = "if (DB::getDriverName() !== 'sqlite') { return; }";
        $transaction = static fn (string $body): string => "DB::transaction(function (): void { {$body} });";
        $first = "Schema::table('courses', fn (\$table) => \$table->integer('temporary_column'));";
        $second = "Schema::table('courses', fn (\$table) => \$table->dropColumn('temporary_column'));";
        $protected = $migrationWith($driverGuard.$transaction($first.$second));
        $outside = $migrationWith($driverGuard.$transaction($first).$second);
        $allDrivers = $migrationWith($transaction($first.$second));

        self::assertFalse($this->missingDdlTransactionContract($protected, $this->upBody($protected)));
        self::assertTrue($this->missingDdlTransactionContract($outside, $this->upBody($outside)));
        self::assertTrue($this->missingDdlTransactionContract($allDrivers, $this->upBody($allDrivers)));
    }

    public function test_forward_tail_is_independent_from_mutable_application_code(): void
    {
        $backend = dirname(__DIR__, 2);
        $manifest = json_decode(
            (string) file_get_contents($backend.'/database/migration-baseline-manifest.json'),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $tailStartsAt = (string) $manifest['tailStartsAt'];
        $violations = [];

        foreach ($this->migrationFiles($backend) as $file) {
            $name = pathinfo($file, PATHINFO_FILENAME);
            if (strcmp(substr($name, 0, 17), $tailStartsAt) < 0) {
                continue;
            }

            $code = $this->withoutComments((string) file_get_contents($file));
            if (preg_match('/^use\s+App\\\\/m', $code) === 1) {
                $violations[] = basename($file).' imports mutable application code';
            }
            if (preg_match('/\bapp\s*\(\s*[A-Za-z_\\\\]+::class\s*\)/', $code) === 1) {
                $violations[] = basename($file).' resolves a mutable application service';
            }
            if (preg_match('/^use\s+Illuminate\\\\Database\\\\Eloquent\\\\/m', $code) === 1) {
                $violations[] = basename($file).' boots through Eloquent instead of the schema/query layer';
            }
        }

        self::assertSame([], $violations, implode(PHP_EOL, $violations));
    }

    public function test_same_timestamp_migrations_do_not_depend_on_a_sibling_table(): void
    {
        $backend = dirname(__DIR__, 2);
        $manifest = json_decode(
            (string) file_get_contents($backend.'/database/migration-baseline-manifest.json'),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $tailStartsAt = (string) $manifest['tailStartsAt'];
        $groups = [];

        foreach ($this->migrationFiles($backend) as $file) {
            $name = pathinfo($file, PATHINFO_FILENAME);
            $timestamp = substr($name, 0, 17);
            if (strcmp($timestamp, $tailStartsAt) < 0) {
                continue;
            }
            $code = $this->withoutComments((string) file_get_contents($file));
            preg_match_all('/Schema::create\(\s*[\'\"]([^\'\"]+)[\'\"]/', $code, $created);
            $groups[$timestamp][] = [
                'name' => basename($file),
                'code' => $code,
                'created' => $created[1],
            ];
        }

        $violations = [];
        foreach ($groups as $siblings) {
            if (count($siblings) < 2) {
                continue;
            }
            foreach ($siblings as $owner) {
                foreach ($owner['created'] as $table) {
                    foreach ($siblings as $candidate) {
                        if ($candidate['name'] === $owner['name']) {
                            continue;
                        }
                        if (preg_match('/[\'\"]'.preg_quote($table, '/').'[\'\"]/', $candidate['code']) === 1) {
                            $violations[] = $candidate['name']." depends on {$table} created by same-timestamp ".$owner['name'];
                        }
                    }
                }
            }
        }

        self::assertSame([], $violations, implode(PHP_EOL, $violations));
    }

    private function missingDdlTransactionContract(string $code, string $up): bool
    {
        return preg_match_all('/Schema::(?:table|create|rename|drop)\s*\(/', $up) > 1
            && preg_match('/\$withinTransaction\s*=\s*false/', $code) !== 1
            && ! $this->usesSqliteTransaction($code);
    }

    private function usesSqliteTransaction(string $code): bool
    {
        $parsed = (new ParserFactory)->createForHostVersion()->parse($code) ?? [];
        $nodes = (new NodeTraverser(new NameResolver))->traverse($parsed);
        $up = (new NodeFinder)->findFirst($nodes, static fn (Node $node): bool => $node instanceof Stmt\ClassMethod
            && $node->name->toString() === 'up');
        if (! $up instanceof Stmt\ClassMethod || count($up->stmts ?? []) !== 2) {
            return false;
        }

        [$driverGuard, $body] = $up->stmts;
        if (! $driverGuard instanceof Stmt\If_ || $driverGuard->else !== null || $driverGuard->elseifs !== []
            || count($driverGuard->stmts) !== 1 || ! $driverGuard->stmts[0] instanceof Stmt\Return_
            || $driverGuard->stmts[0]->expr !== null) {
            return false;
        }

        $test = $driverGuard->cond;

        return $test instanceof Expr\BinaryOp\NotIdentical
            && $this->callsDatabase($test->left, 'getDriverName')
            && $test->right instanceof Node\Scalar\String_
            && $test->right->value === 'sqlite'
            && $body instanceof Stmt\Expression
            && $this->callsDatabase($body->expr, 'transaction')
            && ($body->expr->args[0]->value ?? null) instanceof Expr\Closure;
    }

    private function callsDatabase(Expr $expression, string $method): bool
    {
        return $expression instanceof Expr\StaticCall
            && $expression->class instanceof Node\Name
            && $expression->class->toString() === DB::class
            && $expression->name instanceof Node\Identifier
            && $expression->name->toString() === $method;
    }

    private function migrationFiles(string $backend): array
    {
        $directory = $backend.'/database/migrations';

        return ProductSchemaReadiness::withRecoveryCopies(glob($directory.'/*.php') ?: [], $directory);
    }

    private function withoutComments(string $code): string
    {
        $clean = '';
        foreach (token_get_all($code) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $clean .= is_array($token) ? $token[1] : $token;
        }

        return $clean;
    }

    private function upBody(string $code): string
    {
        $start = strpos($code, 'function up');
        if ($start === false) {
            return '';
        }

        $end = strpos($code, 'function down', $start);

        return substr($code, $start, $end === false ? null : $end - $start);
    }
}
