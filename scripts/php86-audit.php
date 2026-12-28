<?php

// Read-only source inventory; does not bootstrap the application or load secrets.
if (PHP_SAPI !== 'cli' || PHP_VERSION_ID < 80600 || PHP_VERSION_ID >= 80700) {
    echo "Run with PHP 8.6.x CLI.\n";
    exit(1);
}
$root = dirname(__DIR__);
$lint = in_array('--lint', $argv, true);
$roots = ['app','bootstrap','config','database','resources','routes','public','tests','scripts'];
if (! in_array('--app-only', $argv, true)) $roots[] = 'vendor';
$files = [];
foreach ($roots as $directory) {
    if (! is_dir($root.'/'.$directory)) continue;
    $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS),
        static fn (SplFileInfo $file) => ! $file->isLink()
            && ! ($directory === 'bootstrap' && $file->getFilename() === 'cache')
    ));
    foreach ($iterator as $file) {
        if ($file->isFile() && strtolower($file->getExtension()) === 'php') $files[] = $file->getPathname();
    }
}
foreach (glob($root.'/*.php') ?: [] as $path) $files[] = $path;
if (is_file($root.'/artisan')) $files[] = $root.'/artisan';
sort($files);
$files = array_unique($files);

$known = array_fill_keys([
    'spl_object_hash','spl_classes','mb_split','mb_ereg','mb_ereg_match','mb_ereg_replace',
    'mb_ereg_replace_callback','mb_ereg_search','mb_ereg_search_getpos','mb_ereg_search_getregs',
    'mb_ereg_search_init','mb_ereg_search_pos','mb_ereg_search_regs','mb_ereg_search_setpos',
    'mb_eregi','mb_eregi_replace','mb_regex_encoding','mb_regex_set_options',
    'metaphone','strcoll','is_double','is_long','is_integer','doubleval',
    'mysqli_get_charset','mysqli_stmt_init','mysqli_ping','mysqli_kill','mysqli_refresh','mysqli_execute',
    'curl_close','curl_share_close','finfo_close','imagedestroy','utf8_encode','utf8_decode',
    'strftime','gmstrftime','date_sunset','date_sunrise','assert_options','each','create_function',
    'get_magic_quotes_gpc','get_magic_quotes_runtime','set_magic_quotes_runtime',
], true);
// Include every deprecated internal function available in this PHP runtime.
foreach (get_defined_functions()['internal'] as $function) {
    if ((new ReflectionFunction($function))->isDeprecated()) $known[strtolower($function)] = true;
}
$constantNames = array_fill_keys(['E_STRICT','CURLOPT_BINARYTRANSFER','SORT_LOCALE_STRING','DATE_RFC7231',
    'FILTER_SANITIZE_STRING','FILTER_SANITIZE_STRIPPED','MB_ONIGURUMA_VERSION'], true);
$contextual = array_fill_keys(['define','is_a','is_subclass_of','array_walk','array_walk_recursive','http_build_query',
    'mb_convert_variables','session_set_save_handler','fputcsv','fgetcsv','str_getcsv','trigger_error','openssl_pkey_derive',
    'deflate_init','inflate_init'], true);
$totals = ['application_files'=>0,'vendor_files'=>0,'application_candidates'=>0,'vendor_candidates'=>0,'lint_issues'=>0];
foreach ($files as $path) {
    $relative = str_replace('\\', '/', substr($path, strlen($root)+1));
    $group = str_starts_with($relative, 'vendor/') ? 'vendor' : 'application';
    $totals[$group.'_files']++;
    $raw = file_get_contents($path);
    if ($raw === false) {
        echo "READ FAILED {$relative}\n";
        $totals['lint_issues']++;
        continue;
    }
    $hits = [];
    $tokens = array_values(array_filter(token_get_all($raw),
        static fn ($token) => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE,T_COMMENT,T_DOC_COMMENT], true)));
    foreach ($tokens as $i => $token) {
        if (! is_array($token)) {
            if ($token === chr(96)) $hits[] = ['review', 'backtick shell operator', $line ?? 1];
            continue;
        }
        [$type,$value,$line] = $token;
        if (in_array($type, [T_BOOL_CAST,T_INT_CAST,T_DOUBLE_CAST,T_STRING_CAST], true)
            && preg_match('/^\(\s*(boolean|integer|double|binary)\s*\)$/i', $value)) {
            $hits[] = ['deprecated cast', trim($value), $line];
        }
        if (! in_array($type,[T_STRING,T_NAME_FULLY_QUALIFIED],true)) continue;
        $name = strtolower(ltrim($value,'\\'));
        $previous = $tokens[$i-1] ?? null;
        $next = $tokens[$i+1] ?? null;
        $previousType = is_array($previous) ? $previous[0] : null;
        if (isset($constantNames[$value]) || (preg_match('/^(MYSQL|SQLITE|PGSQL|DBLIB|FB|ODBC)_ATTR_[A-Z_]+$/D',$value)
            && $previousType === T_DOUBLE_COLON)) {
            $hits[] = ['review constant', $value, $line];
        }
        if ($next !== '(' || in_array($previousType,[T_OBJECT_OPERATOR,T_NULLSAFE_OBJECT_OPERATOR,T_DOUBLE_COLON,T_FUNCTION,T_NEW],true)) continue;
        if (isset($known[$name])) $hits[] = ['deprecated/removed call candidate', $name, $line];
        elseif (isset($contextual[$name])) $hits[] = ['argument-dependent review', $name, $line];
    }
    if (str_ends_with($relative, '.blade.php')) {
        // Blade becomes PHP only when compiled; textual matches are candidates.
        $pattern = '/\b('.implode('|', array_map(fn ($name) => preg_quote($name, '/'), array_keys($known))).')\s*\(/i';
        if (preg_match_all($pattern, $raw, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[1] as [$name,$offset]) $hits[] = ['Blade candidate', $name, substr_count(substr($raw,0,$offset),"\n")+1];
        }
    }
    foreach ($hits as [$label,$symbol,$line]) {
        echo "{$relative}:{$line} [{$label}] {$symbol}\n";
        $totals[$group.'_candidates']++;
    }
    if ($lint && ! str_ends_with($relative, '.blade.php')) {
        $process = proc_open([PHP_BINARY,'-d','error_reporting='.(string) E_ALL,'-d','display_errors=stderr','-l',$path],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['redirect',1]],$pipes);
        if (! is_resource($process)) {
            echo "LINT FAILED {$relative}\n";
            $totals['lint_issues']++;
            continue;
        }
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        if ($exit !== 0 || preg_match('/Deprecated|Warning|Parse error|Fatal error/i', $output)) {
            echo "LINT ISSUE {$relative}\n{$output}\n";
            $totals['lint_issues']++;
        }
    }
}
echo json_encode($totals,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
echo "Review version guards, argument-dependent behavior, compiled Blade views and runtime paths. A candidate is not automatically an active deprecation.\n";
exit($totals['lint_issues'] > 0 ? 2 : 0);
