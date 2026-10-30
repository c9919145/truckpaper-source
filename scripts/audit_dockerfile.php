<?php
/**
 * Static audit of the production Docker build.
 *
 * The image is only ever built on the host (Render), so a broken build is
 * discovered at the worst possible moment. Docker is not required to catch the
 * realistic failures, and this checks the ones that actually bite:
 *
 *   - a COPY source that .dockerignore excludes (seed.php then cannot run)
 *   - a COPY source that does not exist
 *   - a RUN step invoking a script that is not executable in the build context
 *   - files the application needs at runtime that never make it into the image
 *   - ENTRYPOINT/CMD/EXPOSE incoherence
 *
 * Usage:
 *   php scripts/audit_dockerfile.php
 *
 * Exits non-zero on any error.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$dockerfile = $root . '/Dockerfile';
$dockerignore = $root . '/.dockerignore';

$errors = [];
$warnings = [];
$notes = [];

function fail(string $m): void { global $errors; $errors[] = $m; }
function warn(string $m): void { global $warnings; $warnings[] = $m; }
function note(string $m): void { global $notes; $notes[] = $m; }

/* ------------------------------------------------------------------ parse */
if (!is_file($dockerfile)) {
    fwrite(STDERR, "No Dockerfile at {$dockerfile}\n");
    exit(1);
}

$raw = (string) file_get_contents($dockerfile);

/* Join line continuations, drop comments and blank lines. */
$joined = preg_replace('/\\\\\s*\n\s*/', ' ', $raw);
$lines = [];
foreach (preg_split('/\R/', (string) $joined) as $line) {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#')) {
        continue;
    }
    $lines[] = $line;
}

$instructions = [];
foreach ($lines as $line) {
    if (!preg_match('/^([A-Z]+)\s+(.*)$/', $line, $m)) {
        warn("Unrecognised Dockerfile line: {$line}");
        continue;
    }
    $instructions[] = ['verb' => strtoupper($m[1]), 'args' => $m[2]];
}

$verbs = array_count_values(array_column($instructions, 'verb'));
echo "\nDockerfile audit — {$root}\n" . str_repeat('=', 72) . "\n\n";
echo "Instructions: ";
echo implode(', ', array_map(static fn($k, $v) => "$v $k", array_keys($verbs), $verbs)) . "\n\n";

/* --------------------------------------------------------- .dockerignore */
/* Translate .dockerignore globs into matchers. Deliberately simple: the real
 * file only uses directory names and a couple of wildcards. */
$patterns = [];
if (is_file($dockerignore)) {
    foreach (preg_split('/\R/', (string) file_get_contents($dockerignore)) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $negate = str_starts_with($line, '!');
        $patterns[] = ['pat' => ltrim($line, '!'), 'negate' => $negate];
    }
}

/* Would this repo-relative path be excluded from the build context? */
$excluded = static function (string $rel) use ($patterns): bool {
    $excluded = false;
    foreach ($patterns as $p) {
        $pat = rtrim($p['pat'], '/');
        $hit = ($pat !== '' && ($rel === $pat || str_starts_with($rel, $pat . '/')))
            || fnmatch($pat, $rel);
        if ($hit) {
            $excluded = !$p['negate'];
        }
    }
    return $excluded;
};

/* ------------------------------------------------------------ COPY checks */
$copiedFromContext = false;
$copySources = [];

foreach ($instructions as $ins) {
    if ($ins['verb'] !== 'COPY' && $ins['verb'] !== 'ADD') {
        continue;
    }
    $parts = preg_split('/\s+/', trim($ins['args'])) ?: [];
    /* Strip leading flags such as --chown=user:group. */
    $parts = array_values(array_filter(
        $parts,
        static fn($t) => $t !== '' && !str_starts_with($t, '--')
    ));
    /* In `COPY src... dest` the destination is the LAST token. */
    array_pop($parts);

    foreach ($parts as $src) {
        if ($src === '.' || $src === './') {
            $copiedFromContext = true;
            continue;
        }
        $copySources[] = $src;
        $abs = $root . '/' . ltrim($src, './');

        if (!file_exists($abs)) {
            fail("COPY source does not exist: {$src}");
            continue;
        }
        if ($excluded(ltrim($src, './'))) {
            fail("COPY source is excluded by .dockerignore, so it will not be in the image: {$src}");
        }
    }
}

if (!$copiedFromContext) {
    warn('Dockerfile never copies the project root (no "COPY . /..."); the app may be missing');
}

/* ------------------------------------------------- executable RUN scripts */
foreach ($instructions as $ins) {
    if ($ins['verb'] !== 'RUN') {
        continue;
    }
    /* Find path-like tokens ending in .sh and check the mode bit. */
    preg_match_all('#([\w./-]+\.sh)\b#', $ins['args'], $m);
    foreach (array_unique($m[1]) as $script) {
        if (str_starts_with($script, '/usr') || str_starts_with($script, '/bin')) {
            continue;
        }
        $abs = $root . '/' . ltrim($script, './');
        if (!file_exists($abs)) {
            fail("RUN references a script that does not exist: {$script}");
            continue;
        }
        if (!is_executable($abs)) {
            fail("RUN executes {$script} but it is not executable (chmod +x it, and make sure git recorded the mode)");
        }
        if ($excluded(ltrim($script, './'))) {
            fail("RUN executes {$script} but .dockerignore excludes it from the build context");
        }
    }
}

/* -------------------------------------- files needed to serve the site */
/* Anything the container must have at runtime. Absence means a blank page or
 * a 500 in production, which is why this is checked rather than assumed. */
$required = [
    'index.html'                 => 'the SPA shell itself',
    '.htaccess'                  => 'SPA routing + HTTPS redirect + the security rules',
    'js/app.js'                  => 'all client behaviour',
    'js/router.js'               => 'client-side routing',
    'js/data.js'                 => 'the public listing dataset',
    'js/config.js'               => 'TP_IMAGE_BASE; regenerated at build, but must be writable',
    'js/auth.js'                 => 'customer sign-in',
    'css/styles.css'             => 'all styling, including the responsive work',
    'sw.js'                      => 'the service worker',
    'manifest.webmanifest'       => 'the PWA manifest',
    'api/auth.php'               => 'the customer auth endpoint',
    'admin/inc/bootstrap.php'    => 'PDO connection + public data regeneration',
    'admin/inc/config.php'       => 'env-driven configuration',
    'admin/inc/schema.sql'       => 'the database schema',
    'admin/inc/seed.php'         => 'listing + metadata seeding',
    'admin/inc/import_accounts.php' => 'account migration',
    'data/tp_data.json'          => 'the reseed source read by seed.php',
    'assets/logo.svg'            => 'the logo',
    'docker/php-production.ini'  => 'production PHP settings',
    'docker/render-config.sh'    => 'generates js/config.js',
    'docker/entrypoint.sh'       => 'moves Apache onto $PORT',
];

echo "Runtime files the image must contain\n";
foreach ($required as $file => $why) {
    $abs = $root . '/' . $file;
    if (!file_exists($abs)) {
        fail("MISSING from the project: {$file} ({$why})");
        continue;
    }
    if ($excluded($file)) {
        fail("excluded by .dockerignore: {$file} ({$why})");
        continue;
    }
    echo "  ok  {$file}\n";
}

/* Deliberately-excluded heavy things, stated so their absence is not a
 * surprise later. */
foreach (['assets/img' => 'the local photo pool, served from object storage via TP_IMAGE_BASE'] as $path => $why) {
    if ($excluded($path)) {
        note("{$path} is excluded from the image — {$why}. Correct.");
    } else {
        warn("{$path} is IN the image (2.03 GB). If photos come from TP_IMAGE_BASE this should be excluded");
    }
}

/* ------------------------------------------------------- build instructions */
$hasEntrypoint = false;
$cmd = null;
$envPort = null;
$expose = [];
$exposeArgs = '';
foreach ($instructions as $ins) {
    switch ($ins['verb']) {
        case 'ENTRYPOINT': $hasEntrypoint = true; break;
        case 'CMD':       $cmd = $ins['args']; break;
        case 'ENV':       if (preg_match('/^PORT=(\S+)/', $ins['args'], $m)) { $envPort = $m[1]; } break;
        case 'EXPOSE':    $expose = preg_split('/\s+/', trim($ins['args'])) ?: []; $exposeArgs = trim($ins['args']); break;
    }
}

echo "\nRuntime configuration\n";
if (!$hasEntrypoint) {
    fail('No ENTRYPOINT. Without it the $PORT rewrite cannot happen and the service will 502 on Render');
} else {
    echo "  ok  ENTRYPOINT present\n";
}
if ($cmd === null) {
    warn('No CMD');
} else {
    echo "  ok  CMD {$cmd}\n";
}
if ($envPort === null) {
    fail('No ENV PORT. Render injects PORT at runtime, but a default keeps EXPOSE and the healthcheck coherent');
} else {
    echo "  ok  ENV PORT={$envPort}\n";
}
if (!$expose) {
    warn('No EXPOSE');
} else {
    echo "  ok  EXPOSE {$exposeArgs}\n";
}

/* The entrypoint must not be excluded, or the $PORT fix silently disappears. */
if (file_exists($root . '/docker/entrypoint.sh')) {
    if ($excluded('docker/entrypoint.sh')) {
        fail('docker/entrypoint.sh is excluded by .dockerignore but is required for $PORT handling');
    } elseif (!is_executable($root . '/docker/entrypoint.sh')) {
        fail('docker/entrypoint.sh is not executable');
    } else {
        echo "  ok  docker/entrypoint.sh present and executable\n";
    }
}

/* ---------------------------------------------------------------- summary */
if ($notes) {
    echo "\nNotes\n";
    foreach ($notes as $n) { echo "  - {$n}\n"; }
}
if ($warnings) {
    echo "\nWarnings\n";
    foreach ($warnings as $w) { echo "  !  {$w}\n"; }
}
echo "\n" . str_repeat('=', 72) . "\n";
if ($errors) {
    echo count($errors) . " error(s):\n";
    foreach ($errors as $e) { echo "  x  {$e}\n"; }
    echo "\nThe build or the deployed site would be broken. Fix these first.\n\n";
    exit(1);
}
echo "No errors" . ($warnings ? ", " . count($warnings) . " warning(s)" : '') . ".\n\n";
exit(0);