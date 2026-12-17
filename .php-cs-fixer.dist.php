<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

$windwalkerRules = __DIR__ . '/vendor/windwalker/core/.php-cs-fixer.rules.php';
$useWindwalkerRules = is_file($windwalkerRules);

$finder = Finder::create()
    ->in(__DIR__)
    ->exclude(['vendor', 'node_modules', 'tmp', 'cache'])
    ->notName(['*.blade.php', '*.edge.php']);

return (new Config())
    ->setRiskyAllowed($useWindwalkerRules)
    ->setRules($useWindwalkerRules ? require $windwalkerRules : ['@PER-CS' => true])
    ->setIndent('    ')
    ->setLineEnding("\n")
    ->setFinder($finder);
