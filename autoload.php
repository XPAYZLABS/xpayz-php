<?php
// For projects without Composer: require 'path/to/xpayz-php/autoload.php';
spl_autoload_register(static function (string $class): void {
    if (strpos($class, 'XpayZ\\') === 0) {
        $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, 6)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
