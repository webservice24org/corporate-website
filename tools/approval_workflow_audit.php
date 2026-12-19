<?php

declare(strict_types=1);

// Standalone source inventory: deliberately does not bootstrap Laravel or connect to a database.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$folders = ['app/Services', 'app/Http/Controllers', 'app/Policies', 'app/Models', 'routes', 'database/migrations', 'database/seeders', 'tests'];
$result = [
    'schema' => 'approval-source-inventory.v1',
    'scope' => 'static_source_observation_only',
    'database_access' => false,
    'limitations' => ['Text markers do not prove authorization, lock order, company isolation or runtime correctness.', 'No business records, credentials or source bodies are included.', 'Review the actual methods and routes before selecting a pilot.'],
    'files' => [],
    'warnings' => [],
];
foreach ($folders as $folder) {
    $directory = $root.'/'.$folder;
    if (! is_dir($directory)) {
        $result['warnings'][] = 'Missing source directory: '.$folder;

        continue;
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (! $file->isFile() || $file->isLink() || strtolower($file->getExtension()) !== 'php') {
            continue;
        }
        $real = $file->getRealPath();
        if ($real === false || ! str_starts_with($real, $root.DIRECTORY_SEPARATOR)) {
            continue;
        }
        $code = file_get_contents($real);
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($real, strlen($root) + 1));
        if ($code === false) {
            $result['warnings'][] = 'Unreadable file: '.$relative;

            continue;
        }
        if (! preg_match('/approv|reject|workflow|payroll|leave|cutover/i', $code)) {
            continue;
        }
        $methods = [];
        $tokens = token_get_all($code);
        $count = count($tokens);
        for ($index = 0; $index < $count; $index++) {
            $token = $tokens[$index];
            if (! is_array($token) || $token[0] !== T_FUNCTION) {
                continue;
            }
            for ($next = $index + 1; $next < $count; $next++) {
                $candidate = $tokens[$next];
                if ($candidate === '(') {
                    break; // Anonymous closure.
                }
                if (is_array($candidate) && $candidate[0] === T_STRING) {
                    $methods[] = ['name' => $candidate[1], 'line' => $candidate[2]];
                    break;
                }
            }
        }
        $markers = [];
        foreach (['transaction' => 'DB::transaction', 'row_lock' => 'lockForUpdate', 'revision' => 'revision', 'company_scope' => 'company_id', 'maker' => 'created_by', 'last_editor' => 'updated_by', 'authorization' => 'authorize', 'history' => 'audit'] as $label => $needle) {
            $markers[$label] = stripos($code, $needle) !== false;
        }
        $result['files'][] = ['path' => $relative, 'sha256' => hash('sha256', $code), 'methods' => $methods, 'text_markers_only' => $markers];
    }
}
usort($result['files'], static fn (array $left, array $right): int => strcmp($left['path'], $right['path']));
$result['file_count'] = count($result['files']);
try {
    fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL);
} catch (JsonException) {
    fwrite(STDERR, "Could not encode the source inventory.\n");
    exit(1);
}
exit($result['warnings'] === [] ? 0 : 2);
