<?php

// Answers the requests of CacheTest. `app` is the directory of a small program.

$app = $_GET['app'];
require "$app/Extension.php";
require "$app/Runtime.php";

$twig = new Shopware\PHPExtension\Twig\Environment(new Shopware\PHPExtension\Twig\Loader\FilesystemLoader("$app/templates"));
$twig->addExtension(new App\Extension());
foreach ($extensions ?? [] as $extension) {
    $twig->addExtension($extension);
}
$twig->addRuntimeLoader(new Shopware\PHPExtension\Twig\RuntimeLoader\FactoryRuntimeLoader([App\Runtime::class => static fn () => new App\Runtime()]));
$twig->addGlobal('request', $_GET);

for ($i = 0; $i < ($_GET['times'] ?? 0); ++$i) {
    $twig->createTemplate('{% set n = '.random_int(0, PHP_INT_MAX)." %}{{ n }}\n".str_repeat('<p>{{ request.app }}</p>', 100))->render();
}

$start = hrtime(true);
try {
    $output = $twig->render($_GET['t'] ?? 'page.twig', ['items' => ['a' => '<1>', 'b' => new ArrayObject(['x' => 2])]]);
} catch (Throwable $e) {
    $output = $e::class.': '.$e->getMessage();
}
// Keeps strings of the template beyond the environment, until the request ends.
$GLOBALS['kept'] = [$twig->load('page.twig'), $output];
unset($twig);
gc_collect_cycles();

header('X-Time: '.(hrtime(true) - $start) / 1000);
header('X-Memory: '.(int) preg_replace('/\D/', '', preg_grep('/^VmRSS/', file('/proc/self/status') ?: [])[array_key_first(preg_grep('/^VmRSS/', file('/proc/self/status')))]));
if (isset($_GET['fatal'])) {
    $GLOBALS['kept'][] = $output;
    ini_set('display_errors', '0');
    require "$app/Extension.php";
}
echo $output;
