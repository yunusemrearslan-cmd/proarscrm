<?php
/**
 * Proars CRM - small CI check.
 *
 * 1. Runs `php -l` on changed PHP files.
 * 2. Focused tests that need no database and no web server:
 *    - IT SM helper loading (page -> helper map in itsm/includes/auth.php)
 *    - CSRF token rejection and single-use behaviour
 *    - permission checks on critical POST actions
 *
 * Usage:
 *   php scripts/ci_check.php                 # lint changed PHP files in the working tree
 *   php scripts/ci_check.php --base=<ref>    # lint PHP files changed between <ref> and HEAD
 *   php scripts/ci_check.php --all           # lint every tracked PHP file
 *
 * In CI, CI_BASE_REF can hold the base commit (pull request base or previous push SHA).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}

$root = dirname(__DIR__);
chdir($root);

$baseRef = getenv('CI_BASE_REF');
$baseRef = is_string($baseRef) ? trim($baseRef) : '';
$lintAll = false;
$runRegression = false;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--all') {
        $lintAll = true;
    } elseif ($arg === '--regression') {
        $runRegression = true;
    } elseif (str_starts_with($arg, '--base=')) {
        $baseRef = trim(substr($arg, 7));
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "Usage: php scripts/ci_check.php [--base=<git-ref>] [--all] [--regression]\n";
        exit(0);
    } else {
        fwrite(STDERR, "Unknown option: {$arg}\n");
        exit(2);
    }
}

$passed = 0;
$failed = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    printf("%-5s %-58s %s\n", $ok ? 'PASS' : 'FAIL', $label, $detail);
}

function runGit(array $args): array
{
    $output = [];
    $code = 0;
    $cmd = 'git ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
    exec($cmd, $output, $code);
    return [$code, $output];
}

function validGitRef(string $ref): bool
{
    if ($ref === '' || $ref[0] === '-' || preg_match('/^0+$/', $ref)) {
        return false;
    }
    [$code] = runGit(['rev-parse', '--verify', $ref . '^{commit}']);
    return $code === 0;
}

function changedPhpFiles(bool $all, string $baseRef): array
{
    $files = [];
    if ($all) {
        [$code, $out] = runGit(['ls-files', '--', '*.php']);
        $files = $code === 0 ? $out : [];
    } elseif (validGitRef($baseRef)) {
        [$code, $out] = runGit(['diff', '--name-only', '--diff-filter=ACMR', $baseRef . '...HEAD', '--', '*.php']);
        if ($code !== 0) {
            echo "WARN  git diff failed for base ref ({$baseRef}); linting every tracked PHP file.\n";
            [$code, $out] = runGit(['ls-files', '--', '*.php']);
        }
        $files = $code === 0 ? $out : [];
    } else {
        if ($baseRef !== '' && !preg_match('/^0+$/', $baseRef)) {
            echo "WARN  CI base ref not found ({$baseRef}); linting every tracked PHP file.\n";
            [, $tracked] = runGit(['ls-files', '--', '*.php']);
            $files = $tracked;
        } else {
            [$code, $out] = runGit(['diff', '--name-only', '--diff-filter=ACMR', 'HEAD', '--', '*.php']);
            $files = $code === 0 ? $out : [];
            [$code, $untracked] = runGit(['ls-files', '--others', '--exclude-standard', '--', '*.php']);
            if ($code === 0) {
                $files = array_merge($files, $untracked);
            }
        }
    }

    $files = array_values(array_unique(array_filter(array_map('trim', $files), static function (string $file): bool {
        return $file !== '' && str_ends_with($file, '.php') && is_file($file);
    })));
    sort($files);
    return $files;
}

/** Function names defined in a PHP file. */
function definedFunctions(string $file): array
{
    $src = (string)file_get_contents($file);
    preg_match_all('/\bfunction\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $src, $m);
    return array_values(array_unique($m[1]));
}

/** Calls to itsm* functions, ignoring definitions and method calls. */
function itsmCalls(string $file): array
{
    $tokens = token_get_all((string)file_get_contents($file));
    $n = count($tokens);
    $calls = [];
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_STRING) {
            continue;
        }
        $name = $tokens[$i][1];
        if (!preg_match('/^itsm[A-Z][A-Za-z0-9_]*$/', $name)) {
            continue;
        }
        $j = $i + 1;
        while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
            $j++;
        }
        if (!($j < $n && !is_array($tokens[$j]) && $tokens[$j] === '(')) {
            continue;
        }
        $p = $i - 1;
        while ($p >= 0 && is_array($tokens[$p]) && $tokens[$p][0] === T_WHITESPACE) {
            $p--;
        }
        if ($p >= 0 && is_array($tokens[$p]) && in_array($tokens[$p][0], [T_FUNCTION, T_NEW, T_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
            continue;
        }
        $calls[$name] = true;
    }
    return array_keys($calls);
}

// ---------------------------------------------------------------------
// 1) php -l on changed files
// ---------------------------------------------------------------------
echo "=== 1. PHP syntax check (changed files) ===\n";
$changed = changedPhpFiles($lintAll, $baseRef);
if ($changed === []) {
    check('changed PHP files found', true, '0 files to lint');
} else {
    $lintFailures = [];
    foreach ($changed as $file) {
        $out = [];
        $code = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $out, $code);
        if ($code !== 0) {
            $lintFailures[$file] = trim(implode("\n", $out));
        }
    }
    check('php -l on changed PHP files', $lintFailures === [], count($changed) . ' file(s)');
    foreach ($lintFailures as $file => $message) {
        echo "      {$file}: {$message}\n";
    }
}

// ---------------------------------------------------------------------
// 2) IT SM helper loading
// ---------------------------------------------------------------------
echo "\n=== 2. IT SM helper loading ===\n";
$alwaysLoadedHelpers = ['helpers.php', 'sla_engine.php'];
$pageHelpers = ['module_helpers.php', 'ai_client.php', 'ai_service.php'];
$helperDir = 'itsm/includes/';

$helperFunctions = [];
$helperErrors = [];
foreach (array_merge($alwaysLoadedHelpers, $pageHelpers) as $helperFile) {
    $path = $helperDir . $helperFile;
    if (!is_file($path)) {
        $helperErrors[] = "missing helper file {$helperFile}";
        continue;
    }
    $helperFunctions[$helperFile] = definedFunctions($path);
}

$bootstrapSrc = (string)file_get_contents('itsm/config/bootstrap.php');
check(
    'bootstrap loads global IT SM helpers',
    (bool)preg_match('/require_once[^;]*helpers\.php/', $bootstrapSrc)
        && (bool)preg_match('/require_once[^;]*sla_engine\.php/', $bootstrapSrc),
    'helpers.php + sla_engine.php'
);

$authSrc = (string)file_get_contents($helperDir . 'auth.php');
$pageMap = []; // page => [helperFile => true]
$authErrors = [];
$entryCount = 0;
if (preg_match_all("/'([a-z0-9_]+\\.php)'\\s*=>\\s*\\[\\s*'probe'\\s*=>\\s*'([A-Za-z0-9_]+)'\\s*,\\s*'pages'\\s*=>\\s*\\[(.*?)\\]\\s*,?\\s*\\]/s", $authSrc, $maps, PREG_SET_ORDER)) {
    foreach ($maps as $map) {
        $entryCount++;
        $helperFile = $map[1];
        $probe = $map[2];
        $pages = [];
        if (preg_match_all("/'([a-z0-9_]+\\.php)'/", $map[3], $pm)) {
            $pages = $pm[1];
        }
        if (!in_array($helperFile, $pageHelpers, true)) {
            $authErrors[] = "unexpected helper entry {$helperFile}";
            continue;
        }
        if (!is_file($helperDir . $helperFile)) {
            $authErrors[] = "helper file missing: {$helperFile}";
            continue;
        }
        if (!in_array($probe, $helperFunctions[$helperFile] ?? [], true)) {
            $authErrors[] = "probe {$probe} not defined in {$helperFile}";
        }
        foreach ($pages as $page) {
            if (!is_file('itsm/' . $page)) {
                $authErrors[] = "page listed but missing: {$page}";
                continue;
            }
            $pageMap[$page][$helperFile] = true;
        }
    }
}
$helperErrors = array_merge($helperErrors, $authErrors);
if ($entryCount === 0) {
    $helperErrors[] = 'no page helper entries found in itsm/includes/auth.php';
}

// Map function name -> defining helper file(s)
$fnHelpers = [];
foreach ($helperFunctions as $helperFile => $fns) {
    foreach ($fns as $fn) {
        $fnHelpers[$fn][$helperFile] = true;
    }
}

$missingHelpers = [];
foreach (glob('itsm/*.php') ?: [] as $pagePath) {
    $page = basename($pagePath);
    $pageDefs = definedFunctions($pagePath);
    foreach (itsmCalls($pagePath) as $fn) {
        if (in_array($fn, $pageDefs, true) || !isset($fnHelpers[$fn])) {
            continue;
        }
        $providers = array_keys($fnHelpers[$fn]);
        $available = false;
        foreach ($providers as $provider) {
            if (in_array($provider, $alwaysLoadedHelpers, true) || isset($pageMap[$page][$provider])) {
                $available = true;
                break;
            }
        }
        if (!$available) {
            $missingHelpers[] = "{$page}: {$fn}() needs " . implode('/', $providers);
        }
    }
}

check('helper files and page lists are valid', $helperErrors === [], $helperErrors ? implode('; ', $helperErrors) : 'ok');
check('IT SM pages load the helpers they call', $missingHelpers === [], $missingHelpers ? implode('; ', array_slice($missingHelpers, 0, 3)) : 'ok');

// ---------------------------------------------------------------------
// 3) CSRF rejection
// ---------------------------------------------------------------------
echo "\n=== 3. CSRF rejection ===\n";
require_once $root . '/crm/includes/functions.php';

check('validateCSRFToken() is available', function_exists('validateCSRFToken'));

$_SESSION = [];
$_POST = [];
check('missing POST and session token is rejected', validateCSRFToken() === false);

$token = bin2hex(random_bytes(32));
$_SESSION = ['csrf_token' => $token];
$_POST = [];
check('missing POST token is rejected', validateCSRFToken() === false);
check('failed check keeps the session token', ($_SESSION['csrf_token'] ?? '') === $token);

$_POST = ['csrf_token' => 'wrong-token'];
check('wrong token is rejected', validateCSRFToken() === false);
check('failed check does not consume the token', ($_SESSION['csrf_token'] ?? '') === $token);

$_SESSION = [];
$_POST = ['csrf_token' => $token];
check('token without session value is rejected', validateCSRFToken() === false);

$_SESSION = ['csrf_token' => $token];
$_POST = ['csrf_token' => $token];
check('valid token with consume=false is accepted', validateCSRFToken(false) === true);
check('non-consuming check keeps the token', ($_SESSION['csrf_token'] ?? '') === $token);
check('valid token is accepted', validateCSRFToken() === true);
check('valid token is consumed after use', !isset($_SESSION['csrf_token']));
check('replayed token is rejected', validateCSRFToken() === false);

// ---------------------------------------------------------------------
// 4) Permission checks on critical POST actions
// ---------------------------------------------------------------------
echo "\n=== 4. Permission checks on critical POST actions ===\n";
require_once $root . '/crm/includes/permissions.php';

check('permission ranks are ordered', accessLevelRank('manage') > accessLevelRank('view') && accessLevelRank('view') > accessLevelRank('none'));
check('user role has no IT SM access by default', defaultModuleAccess('user', 'itsm.tickets') === 'none');
check('manager can manage IT SM tickets', defaultModuleAccess('manager', 'itsm.tickets') === 'manage');
check('admin can manage purchase module', defaultModuleAccess('admin', 'crm.purchase') === 'manage');

$authCheckSrc = (string)file_get_contents('crm/includes/auth_check.php');
$criticalPosts = [
    ['file' => 'crm/modules/purchase/invoice.php', 'via' => 'explicit', 'module' => 'crm.purchase', 'level' => 'manage'],
    ['file' => 'crm/modules/purchase/receive.php', 'via' => 'explicit', 'module' => 'crm.purchase', 'level' => 'manage'],
    ['file' => 'crm/modules/quotes/save.php', 'via' => 'auth_check', 'dir' => 'quotes', 'module' => 'crm.quotes', 'level' => 'view'],
    ['file' => 'crm/modules/quotes/delete.php', 'via' => 'auth_check', 'dir' => 'quotes', 'module' => 'crm.quotes', 'level' => 'view'],
    ['file' => 'crm/modules/quotes/status.php', 'via' => 'auth_check', 'dir' => 'quotes', 'module' => 'crm.quotes', 'level' => 'view'],
    ['file' => 'crm/modules/customers/save.php', 'via' => 'auth_check', 'dir' => 'customers', 'module' => 'crm.customers', 'level' => 'view'],
    ['file' => 'crm/modules/customers/delete.php', 'via' => 'auth_check', 'dir' => 'customers', 'module' => 'crm.customers', 'level' => 'view'],
    ['file' => 'crm/modules/orders/save.php', 'via' => 'auth_check', 'dir' => 'orders', 'module' => 'crm.orders', 'level' => 'view'],
    ['file' => 'crm/modules/orders/deliver.php', 'via' => 'auth_check', 'dir' => 'orders', 'module' => 'crm.orders', 'level' => 'view'],
    ['file' => 'crm/modules/purchase/save.php', 'via' => 'auth_check', 'dir' => 'purchase', 'module' => 'crm.purchase', 'level' => 'manage'],
    ['file' => 'crm/modules/products/delete_image.php', 'via' => 'explicit', 'module' => 'crm.products', 'level' => 'manage'],
    ['file' => 'itsm/ticket_new.php', 'via' => 'explicit', 'module' => 'itsm.tickets', 'level' => 'manage'],
    ['file' => 'itsm/device_form.php', 'via' => 'explicit', 'module' => 'itsm.devices', 'level' => 'manage'],
    ['file' => 'itsm/settings.php', 'via' => 'explicit', 'module' => 'itsm.settings', 'level' => 'manage'],
    ['file' => 'itsm/problem_form.php', 'via' => 'explicit', 'module' => 'itsm.problems', 'level' => 'manage'],
    ['file' => 'itsm/change_form.php', 'via' => 'explicit', 'module' => 'itsm.changes', 'level' => 'manage'],
    ['file' => 'itsm/mail_accounts.php', 'via' => 'explicit', 'module' => 'itsm.tickets', 'level' => 'manage'],
];

$postErrors = [];
foreach ($criticalPosts as $spec) {
    $file = $spec['file'];
    if (!is_file($file)) {
        $postErrors[] = "{$file}: missing file";
        continue;
    }
    $src = (string)file_get_contents($file);
    $label = basename(dirname($file)) . '/' . basename($file);
    if (!preg_match('/\bvalidateCSRFToken\s*\(/', $src) && !preg_match('/\brequirePostModuleAccess\s*\(/', $src) && !preg_match('/\bsaveRecord\s*\(/', $src)) {
        $postErrors[] = "{$label}: no validateCSRFToken()";
    }
    $module = preg_quote($spec['module'], '/');
    $level = preg_quote($spec['level'], '/');
    if ($spec['via'] === 'explicit') {
        if (!preg_match('/\brequireModuleAccess\s*\(\s*[\'"]' . $module . '[\'"]\s*,\s*[\'"]' . $level . '[\'"]\s*\)/', $src)) {
            $postErrors[] = "{$label}: no requireModuleAccess('{$spec['module']}', '{$spec['level']}')";
        }
    } else {
        if (!preg_match('/require(_once)?\s+INCLUDES_PATH\s*\.\s*[\'"]auth_check\.php[\'"]/', $src)) {
            $postErrors[] = "{$label}: does not include auth_check.php";
        }
        $dir = preg_quote($spec['dir'], '/');
        if (!preg_match('/\'' . $dir . '\'\s*=>\s*\[\s*[\'"]' . $module . '[\'"]\s*,\s*[\'"]' . $level . '[\'"]\s*\]/', $authCheckSrc)) {
            $postErrors[] = "{$label}: auth_check.php has no {$spec['dir']} => {$spec['module']}/{$spec['level']} rule";
        }
    }
}
check('critical POST actions require CSRF + module permission', $postErrors === [], $postErrors ? implode('; ', array_slice($postErrors, 0, 4)) : count($criticalPosts) . ' endpoint(s)');

// ---------------------------------------------------------------------
// 5) Static checks: duplicate API routes and unused helper files
// ---------------------------------------------------------------------
echo "\n=== 5. Static checks ===\n";

// 5a) Duplicate API route cases
$routeFile = 'api/routes.php';
$routeDupes = [];
if (is_file($routeFile)) {
    $routeSrc = (string)file_get_contents($routeFile);
    preg_match_all("/case\s+'([^']+)':/", $routeSrc, $routeMatches);
    $seenRoutes = [];
    foreach ($routeMatches[1] as $routeName) {
        if (isset($seenRoutes[$routeName])) {
            $routeDupes[] = $routeName;
        }
        $seenRoutes[$routeName] = true;
    }
}
check('no duplicate API route cases', $routeDupes === [], $routeDupes ? implode(', ', $routeDupes) : count($seenRoutes) . ' route(s)');

// 5b) Unused helper files in crm/includes/
$helperFiles = glob('crm/includes/*.php') ?: [];
// Collect contents of all other PHP files once.
$otherFiles = [];
$rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator('.', FilesystemIterator::SKIP_DOTS));
foreach ($rii as $file) {
    if (!$file->isFile() || !str_ends_with($file->getFilename(), '.php')) {
        continue;
    }
    $path = ltrim(str_replace('\\', '/', $file->getPathname()), './');
    $otherFiles[$path] = (string)file_get_contents($path);
}

$unusedHelpers = [];
foreach ($helperFiles as $helperPath) {
    $helperName = basename($helperPath);
    $helperReal = realpath($helperPath);
    $found = false;
    foreach ($otherFiles as $path => $content) {
        if (realpath($path) === $helperReal) {
            continue;
        }
        if (str_contains($content, $helperName)) {
            $found = true;
            break;
        }
    }
    if (!$found) {
        $unusedHelpers[] = $helperName;
    }
}
check('no unused helper files in crm/includes/', $unusedHelpers === [], $unusedHelpers ? implode(', ', $unusedHelpers) : count($helperFiles) . ' helper(s) checked');

// 5c) Unguarded ALTER TABLE ADD/DROP in migrate_*.sql files
// Scope to changed migrations so pre-existing unguarded ALTERs do not fail CI.
$changedMigrations = [];
[$gCode, $gOut] = runGit(['diff', '--name-only', '--diff-filter=ACMR', 'HEAD']);
if ($gCode === 0) {
    foreach ($gOut as $gf) {
        $gf = trim($gf);
        if (preg_match('#^crm/sql/migrate_.*\.sql$#', $gf) && is_file($gf)) { $changedMigrations[] = $gf; }
    }
}
[$gCode2, $gUntracked] = runGit(['ls-files', '--others', '--exclude-standard']);
if ($gCode2 === 0) {
    foreach ($gUntracked as $gf) {
        $gf = trim($gf);
        if (preg_match('#^crm/sql/migrate_.*\.sql$#', $gf) && is_file($gf)) { $changedMigrations[] = $gf; }
    }
}
$changedMigrations = array_values(array_unique($changedMigrations));
$migrationSqlFiles = $changedMigrations !== [] ? $changedMigrations : [];
$unguardedAlterStatements = [];
foreach ($migrationSqlFiles as $migrationSqlPath) {
    $migrationSqlRaw = (string)file_get_contents($migrationSqlPath);
    // Drop block comments /* ... */
    $migrationSqlStripped = (string)preg_replace('/\/\*.*?\*\//s', '', $migrationSqlRaw);
    $migrationSqlLines = preg_split('/\r?\n/', $migrationSqlStripped) ?: [];
    foreach ($migrationSqlLines as $migrationLineNo => $migrationLine) {
        if (preg_match('/^\s*--/', $migrationLine)) {
            continue;
        }
        $migrationCode = (string)preg_replace('/\s--.*$/', '', $migrationLine);
        $migrationTrimmed = trim($migrationCode);
        if ($migrationTrimmed === '') {
            continue;
        }
        if (!preg_match('/\b(?:ADD\s+(?:COLUMN|INDEX|KEY|CONSTRAINT|FOREIGN\s+KEY)|DROP\s+COLUMN)\b/i', $migrationTrimmed)) {
            continue;
        }
        // Inline guard: ADD ... IF NOT EXISTS / IF EXISTS ; DROP COLUMN ... IF EXISTS
        if (preg_match('/\bIF\s+(NOT\s+)?EXISTS\b/i', $migrationTrimmed)) {
            continue;
        }
        // Guarded via PREPARE string: the ALTER is inside quotes
        // (information_schema existence check wraps it).
        $guardedByQuotes = preg_match('/[\'"][^\'"]*(?:ADD|DROP\s+COLUMN)[^\'"]*[\'"]/i', $migrationTrimmed);
        if ($guardedByQuotes) {
            continue;
        }
        $unguardedAlterStatements[] = basename($migrationSqlPath) . ':' . ($migrationLineNo + 1);
    }
}
check('no unguarded ALTER TABLE ADD/DROP in migrations', $unguardedAlterStatements === [], $unguardedAlterStatements ? implode(', ', array_slice($unguardedAlterStatements, 0, 10)) : count($migrationSqlFiles) . ' migration(s) checked');

if ($runRegression) {
    echo "\n=== 6. Regression suite ===\n";
    $regressionCmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg('crm/tests/run_regression.php');
    $regressionOutput = [];
    $regressionExit = 0;
    // Use proc_open with timeout to avoid hanging the CI process.
    $regressionProc = proc_open($regressionCmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $regressionPipes);
    if (is_resource($regressionProc)) {
        fclose($regressionPipes[0]);
        $regressionStart = time();
        while (proc_get_status($regressionProc)['running'] && time() - $regressionStart < 300) {
            usleep(200000);
        }
                // Read output before closing (proc_close invalidates pipes).
        $stdout = stream_get_contents($regressionPipes[1]);
        $stderr = stream_get_contents($regressionPipes[2]);
        fclose($regressionPipes[1]);
        fclose($regressionPipes[2]);
        if (proc_get_status($regressionProc)['running']) {
            proc_terminate($regressionProc, 9);
            $regressionExit = 124;
        } else {
            $regressionExit = proc_close($regressionProc);
        }
        $regressionOutput = array_merge(
            array_filter(explode("\n", $stdout ?? '')),
            array_filter(explode("\n", $stderr ?? ''))
        );
    }
    // Print a short tail of the output for context.
    $tail = array_slice($regressionOutput, -8);
    foreach ($tail as $line) {
        echo $line . "\n";
    }
    $regressionOk = ($regressionExit === 0);
    check('regression suite (run_regression.php)', $regressionOk, $regressionOk ? 'all test files passed' : 'exit code ' . $regressionExit);
}

// ---------------------------------------------------------------------
// Summary
// ---------------------------------------------------------------------
echo "\n=== Summary ===\n";
echo "PASS: {$passed}, FAIL: {$failed}\n";
exit($failed === 0 ? 0 : 1);
