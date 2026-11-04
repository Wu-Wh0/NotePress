<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('NOTEPRESS_TEST_ONLY') !== '1') {
    throw new RuntimeException('TESTONLY CLI required');
}
define('ABSPATH', __DIR__ . '/');
require dirname(__DIR__) . '/notepress/render.php';
$state = NotePress\Render\availability();
foreach (['intl', 'dom', 'mbstring'] as $extension) {
    if ((!extension_loaded($extension)) !== in_array($extension, $state['missing'], true)) {
        throw new RuntimeException('TESTONLY discovery disagrees with actual extensions');
    }
}
if ($state['available']) {
    throw new RuntimeException('TESTONLY missing extensions were accepted');
}
echo json_encode(['TESTONLY' => true, 'status' => 'passed', 'missing' => $state['missing']]) . "\n";
