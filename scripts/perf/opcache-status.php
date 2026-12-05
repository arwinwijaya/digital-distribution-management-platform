<?php
// Read-only probe for the throw-away perf stack. Served through nginx (127.0.0.1 only) via the php-fpm SAPI so it reports the
// OPcache state of the process that actually serves requests (the CLI has opcache.enable_cli=0 and would say nothing useful).
header('Content-Type: application/json');
$loaded = extension_loaded('Zend OPcache');
$out = ['sapi' => PHP_SAPI, 'php' => PHP_VERSION, 'extension_loaded' => $loaded, 'pid' => getmypid()];
if ($loaded && function_exists('opcache_get_status')) {
    $s = @opcache_get_status(false);
    if (is_array($s)) {
        $out['opcache_enabled'] = $s['opcache_enabled'] ?? null;
        $out['cache_full'] = $s['cache_full'] ?? null;
        $out['num_cached_scripts'] = $s['opcache_statistics']['num_cached_scripts'] ?? null;
        $out['hits'] = $s['opcache_statistics']['hits'] ?? null;
        $out['misses'] = $s['opcache_statistics']['misses'] ?? null;
        $out['hit_rate'] = $s['opcache_statistics']['opcache_hit_rate'] ?? null;
        $out['used_memory_mb'] = isset($s['memory_usage']['used_memory']) ? round($s['memory_usage']['used_memory'] / 1048576, 1) : null;
        $out['jit_enabled'] = $s['jit']['enabled'] ?? null;
    }
}
foreach (['opcache.enable', 'opcache.validate_timestamps', 'opcache.memory_consumption', 'opcache.interned_strings_buffer', 'opcache.max_accelerated_files', 'opcache.jit', 'memory_limit', 'realpath_cache_size'] as $k) {
    $out['ini'][$k] = ini_get($k);
}
echo json_encode($out, JSON_PRETTY_PRINT);
