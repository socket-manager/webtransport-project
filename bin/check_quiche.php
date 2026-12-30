<?php
/**
 * quiche FFI ライブラリ環境動作確認スクリプト
 * 
 * 実行例: php bin/check_quiche.php
 */

$baseDir = dirname(__DIR__) . '/app/FfiLibrary/lib';
$headerPath = $baseDir . '/quiche_ffi_clean.h';

if (PHP_OS_FAMILY === 'Windows') {
    $libPath = $baseDir . '/quiche.dll';
} elseif (PHP_OS_FAMILY === 'Linux') {
    $libPath = $baseDir . '/libquiche.so';
} else {
    fwrite(STDERR, "Error: Unsupported OS (" . PHP_OS_FAMILY . ")\n");
    exit(1);
}

if (!extension_loaded('ffi')) {
    fwrite(STDERR, "Error: PHP FFI extension is not loaded.\n");
    exit(1);
}

if (!file_exists($headerPath) || !file_exists($libPath)) {
    fwrite(STDERR, "Error: Header or library file not found in {$baseDir}\n");
    exit(1);
}

try {
    $ffi = FFI::cdef(file_get_contents($headerPath), $libPath);
    echo "[OK] FFI Load Success!\n";
    echo "  OS       : " . PHP_OS_FAMILY . " (" . php_uname('m') . ")\n";
    echo "  Version  : " . $ffi->quiche_version() . "\n";
    echo "  Constant : QUICHE_ERR_DONE = " . $ffi->QUICHE_ERR_DONE . "\n";
    echo "  Struct   : sockaddr_storage = " . FFI::sizeof($ffi->type('struct sockaddr_storage')) . " bytes\n";
    echo "  Struct   : timespec = " . FFI::sizeof($ffi->type('struct timespec')) . " bytes\n";
} catch (\Throwable $e) {
    fwrite(STDERR, "[NG] FFI Load Error: " . $e->getMessage() . "\n");
    exit(1);
}
