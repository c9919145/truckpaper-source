<?php
/**
 * Validate render.yaml against Render's published Blueprint schema.
 *
 * The Blueprint only ever runs on Render, so a mistake in it is invisible until
 * the deploy attempt — which is the worst time to find out. Render publishes a
 * JSON Schema at https://render.com/schema/render.yaml.json, and this checks the
 * local file against it.
 *
 * Two things worth knowing about that schema:
 *
 *   - It does not constrain `plan`, but Render only accepts CPU/RAM pair IDs
 *     like `free`, `1c-2g`, `2c-4g`. A legacy-looking value such as `starter`
 *     validates against the schema and then fails at Blueprint creation. That
 *     check is done here by hand.
 *   - It cannot know whether your repo, plan or region actually exists.
 *
 * Usage:
 *   php scripts/validate_render_yaml.php
 *   php scripts/validate_render_yaml.php --offline    skip the download
 *
 * Exits non-zero if the file is invalid.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
/* An explicit path lets the validator be pointed at a candidate file. argv[0] is
 * this script, so that has to be skipped or it validates itself as YAML. */
$file = $root . '/render.yaml';
foreach (array_slice($argv, 1) as $a) {
    if (!str_starts_with($a, '-') && (is_file($a) || str_ends_with($a, '.yaml'))) {
        $file = realpath($a) ?: $a;
    }
}
$schemaUrl = 'https://render.com/schema/render.yaml.json';
$cache = sys_get_temp_dir() . '/render-blueprint-schema.json';

/* Documented Render web-service plan IDs. From https://render.com/docs/blueprint-spec */
const PLANS = [
    'free', '0.5c-512mb',
    '1c-2g', '2c-4g', '2c-8g', '2c-16g',
    '4c-8g', '4c-16g', '4c-32g',
    '8c-16g', '8c-32g', '8c-64g',
    '12c-24g', '12c-48g', '12c-96g',
];
const REGIONS = ['oregon', 'ohio', 'virginia', 'frankfurt', 'singapore'];
const RUNTIMES = [
    'node', 'python', 'ruby', 'go', 'elixir', 'rust',
    'docker', 'image', 'static',
];

echo "\nRender Blueprint validation — {$file}\n" . str_repeat('=', 72) . "\n\n";

if (!is_file($file)) {
    fwrite(STDERR, "No render.yaml at {$file}\n");
    exit(1);
}
$yaml = (string) file_get_contents($file);

/* ------------------------------------------------------- structural checks */
$errors = [];
$warnings = [];

/* A YAML parser is not worth requiring for one file, so check the fields this
 * project actually relies on. */
if (preg_match('/^services:/m', $yaml) !== 1) {
    $errors[] = 'No `services:` list. A Blueprint needs one.';
}

/* Each entry starts with `- type: ...` at two-space indent, then its fields sit
 * at four. Walk the entries rather than testing for fields globally, or a
 * field on one service would be taken as proof that every service has it. */
/* [ \t] rather than \s: \s also matches newlines, so a list item could swallow
 * every line between it and the next dash, which truncated the service entry
 * before its own fields. */
$entries = preg_split('/^[ \t]+-[ \t]+/m', $yaml, -1, PREG_SPLIT_NO_EMPTY);
$foundService = false;
foreach ($entries as $entry) {
    if (preg_match('/^[ \t]*type:[ \t]*(\S+)/m', $entry, $m) !== 1) {
        continue; /* not a service entry */
    }
    $foundService = true;
    $svcName = preg_match('/^[ \t]*name:[ \t]*(\S+)/m', $entry, $n) ? $n[1] : '(unnamed)';
    foreach (['type', 'name', 'runtime'] as $field) {
        if (preg_match('/^[ \t]*' . $field . ':/m', $entry) !== 1) {
            $errors[] = "service `{$svcName}` is missing `{$field}:` (required by Render).";
        }
    }
    /* envVars for this service */
    if (preg_match('/^[ \t]*envVars:/m', $entry) !== 1) {
        $errors[] = "service `{$svcName}` has no envVars block.";
    }
}
if (!$foundService) {
    $errors[] = 'No services found. A Blueprint needs at least one entry with a `type:`.';
}

foreach (['dockerfilePath', 'dockerContext'] as $field) {
    if (preg_match("/^\s{4}{$field}:\s*(\S+)/m", $yaml, $m)) {
        $path = './' . ltrim($m[1], './');
        if (!file_exists($root . '/' . $path)) {
            $errors[] = "{$field} points at {$m[1]}, which does not exist.";
        }
    }
}

preg_match('/^\s{4}plan:\s*(\S+)/m', $yaml, $m);
if ($m) {
    if (!in_array($m[1], PLANS, true)) {
        $errors[] = "plan `{$m[1]}` is not a valid Render plan ID. Use one of: "
            . implode(', ', PLANS) . '. (The JSON Schema does not check this.)';
    }
}

preg_match('/^\s{4}region:\s*(\S+)/m', $yaml, $m);
if ($m && !in_array($m[1], REGIONS, true)) {
    $errors[] = "region `{$m[1]}` is not valid. Use one of: " . implode(', ', REGIONS) . '.';
}

preg_match('/^\s{4}runtime:\s*(\S+)/m', $yaml, $m);
if ($m && !in_array($m[1], RUNTIMES, true)) {
    $errors[] = "runtime `{$m[1]}` is not valid. Use one of: " . implode(', ', RUNTIMES) . '.';
}

/* The app needs these at runtime; a Blueprint that omits them deploys a site
 * that cannot reach its database. */
foreach ([
    'TP_DB_HOST', 'TP_DB_USER', 'TP_DB_PASS', 'TP_DB_NAME',
    'TP_SITE_URL', 'TP_SECURE_COOKIES', 'TP_IMAGE_BASE',
] as $key) {
    if (preg_match('/^[ \t]*-?[ \t]*key:[ \t]*' . $key . '$/m', $yaml) !== 1) {
        $errors[] = "envVars is missing {$key}. Without it the site cannot reach its database "
            . 'or serve photos.';
    }
}

/* A secret written as `value:` lands in git. `sync: false` is the correct form. */
if (preg_match_all('/key:\s*(TP_DB_PASS|TP_DB_USER|R2_SECRET_KEY)\b.*\n\s*value:/', $yaml, $m)) {
    $errors[] = 'A credential is set with `value:` instead of `sync: false`, so it would be committed.';
}

echo "Structural checks\n";
foreach ($errors as $e) {
    echo "  \033[31mx\033[0m   {$e}\n";
}
foreach ($warnings as $w) {
    echo "  \033[33m!\033[0m   {$w}\n";
}
if (!$errors) {
    echo "  \033[32mok\033[0m  no structural problems found\n";
}

/* ------------------------------------------------- JSON Schema validation */
if (in_array('--offline', $argv, true)) {
    echo "\n  (--offline: skipped the JSON Schema check)\n";
} else {
    $schemaJson = is_file($cache) ? (string) file_get_contents($cache) : '';
    if ($schemaJson === '') {
        echo "\nFetching Render's Blueprint schema\n";
        $ctx = stream_context_create(['http' => ['timeout' => 20, 'header' => "User-Agent: truckpaper-audit\r\n"]]);
        $schemaJson = (string) @file_get_contents($schemaUrl, false, $ctx);
        if ($schemaJson !== '') {
            @file_put_contents($cache, $schemaJson);
        }
    }
    if ($schemaJson === '') {
        echo "\n  \033[33m!\033[0m   Could not fetch the schema, and none was cached at {$cache}.\n";
    } else {
        /* Validate with python3 + jsonschema when available; the schema itself
         * is the authority, so a real validator is worth the subprocess. */
        $tmpScript = $cache . '.check.py';
        file_put_contents($tmpScript, <<<'PY'
import json, sys, yaml
from jsonschema import Draft7Validator
schema = json.load(open(sys.argv[1]))
doc = yaml.safe_load(open(sys.argv[2]))
errs = sorted(Draft7Validator(schema).iter_errors(doc), key=lambda e: list(e.path))
if not errs:
    print("VALID")
else:
    for e in errs:
        print("\033[31mx\033[0m   " + ("/".join(str(p) for p in e.path) or "(root)") + ": " + e.message[:180])
PY);
        $yamlCopy = $cache . '.target.yaml';
        copy($file, $yamlCopy);
        $cmd = sprintf(
            'python3 %s %s %s 2>&1',
            escapeshellarg($tmpScript),
            escapeshellarg($cache),
            escapeshellarg($yamlCopy)
        );
        $out = (string) shell_exec($cmd);
        @unlink($tmpScript);
        @unlink($yamlCopy);
        $out = trim($out);
        echo "\nJSON Schema (render.com/schema/render.yaml.json)\n";
        if ($out === 'VALID') {
            echo "  \033[32mok\033[0m  render.yaml is valid against Render's published schema\n";
        } elseif ($out === '') {
            echo "  \033[33m!\033[0m   validator unavailable (needs python3 with pyyaml and jsonschema)\n";
        } else {
            echo $out . "\n";
            $errors[] = 'render.yaml does not match Render\'s published schema.';
        }
    }
}

echo "\n" . str_repeat('=', 72) . "\n";
if ($errors) {
    echo count($errors) . " error(s). Render would reject this Blueprint.\n\n";
    exit(1);
}
echo "Looks deployable. Render still has to accept the plan, region and repo.\n\n";
exit(0);